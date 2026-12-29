<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Domains\Accounts\Enums\StaffPermission;
use App\Domains\Accounts\Enums\StaffRole;
use App\Domains\Accounts\Models\BusinessProfile;
use App\Domains\Accounts\Models\StaffNotification;
use App\Domains\Accounts\Models\UserNotification;
use App\Jobs\SendStaffNotificationChunk;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Accept-Language', 'en');
        $this->staff = $this->createStaffUser(StaffRole::Admin);
        Sanctum::actingAs($this->staff);
        Queue::fake();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'idempotency_key' => (string) Str::uuid(),
            'audience' => 'all',
            'title' => ['ar' => 'عرض', 'en' => 'Offer'],
            'body' => ['ar' => 'خصم اليوم', 'en' => 'A discount today'],
            ...$overrides,
        ];
    }

    public function test_staff_send_to_a_group_and_the_send_is_queued(): void
    {
        $lastUserId = User::query()->max('id');

        $id = $this->postJson(route('api.v1.admin.notifications.store'), $this->payload(['audience' => 'businesses']))
            ->assertCreated()
            ->assertJsonPath('data.audience', 'businesses')
            ->assertJsonPath('data.user', null)
            ->assertJsonPath('data.title', ['ar' => 'عرض', 'en' => 'Offer'])
            ->assertJsonPath('data.body', ['ar' => 'خصم اليوم', 'en' => 'A discount today'])
            ->assertJsonPath('data.recipients_count', 0)
            ->assertJsonPath('data.sent_at', null)
            ->assertJsonPath('data.created_by', ['id' => $this->staff->id, 'name' => $this->staff->name])
            ->json('data.id');

        $job = Queue::pushed(SendStaffNotificationChunk::class)->sole();
        $this->assertSame([$id, $lastUserId], [$job->staffNotificationId, $job->maxUserId]);
    }

    public function test_staff_send_to_one_user(): void
    {
        $user = User::factory()->create();

        $this->postJson(route('api.v1.admin.notifications.store'), $this->payload(['audience' => 'user', 'user_id' => $user->id]))
            ->assertCreated()
            ->assertJsonPath('data.user', ['id' => $user->id, 'name' => $user->name]);
    }

    public function test_a_repeated_key_returns_the_first_notification_and_queues_nothing_once_it_is_sent(): void
    {
        $payload = $this->payload();

        $id = $this->postJson(route('api.v1.admin.notifications.store'), $payload)->assertCreated()->json('data.id');
        StaffNotification::query()->sole()->forceFill(['sent_at' => now()])->save();
        $this->postJson(route('api.v1.admin.notifications.store'), $payload)->assertOk()->assertJsonPath('data.id', $id);

        $this->assertDatabaseCount('staff_notifications', 1);
        Queue::assertPushedTimes(SendStaffNotificationChunk::class, 1);
    }

    public function test_the_create_form_is_validated(): void
    {
        $blocked = User::factory()->blocked()->create();
        $customer = User::factory()->create();

        foreach ([
            [['idempotency_key' => 'x'], 'idempotency_key'],
            [['audience' => 'staff'], 'audience'],
            [['title' => ['en' => 'Offer']], 'title.ar'],
            [['title' => ['ar' => 'عرض']], 'title.en'],
            [['body' => ['ar' => 'خصم', 'en' => '']], 'body.en'],
            [['title' => null], 'title'],
            [['title' => ['ar' => 'عرض', 'en' => str_repeat('a', 101)]], 'title.en'],
            [['body' => ['ar' => str_repeat('ا', 501), 'en' => 'Discount']], 'body.ar'],
            [['audience' => 'user'], 'user_id'],
            [['audience' => 'user', 'user_id' => 999999], 'user_id'],
            [['audience' => 'user', 'user_id' => $blocked->id], 'user_id'],
            [['audience' => 'user', 'user_id' => $this->staff->id], 'user_id'],
            [['audience' => 'all', 'user_id' => $customer->id], 'user_id'],
        ] as [$overrides, $field]) {
            $this->postJson(route('api.v1.admin.notifications.store'), $this->payload($overrides))->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        $this->assertDatabaseCount('staff_notifications', 0);
        Queue::assertNothingPushed();
    }

    public function test_any_permitted_staff_list_filter_and_show_everything_sent(): void
    {
        $older = StaffNotification::factory()->sent(3)->create();
        $newer = StaffNotification::factory()->toUser(User::factory()->create())->create();

        $this->getJson(route('api.v1.admin.notifications.index'))
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $newer->id)
            ->assertJsonPath('data.1.recipients_count', 3)
            ->assertJsonPath('data.1.created_by.id', $older->created_by);
        $this->getJson(route('api.v1.admin.notifications.index', ['audience' => 'user']))->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $newer->id);
        $this->getJson(route('api.v1.admin.notifications.index', ['audience' => 'nobody']))->assertUnprocessable();
        $this->getJson(route('api.v1.admin.notifications.show', $older))->assertOk()->assertJsonPath('data.sent_at', $older->sent_at->toIso8601ZuluString());
        $this->getJson(route('api.v1.admin.notifications.show', 999999))->assertNotFound();
    }

    public function test_an_edit_changes_the_text_in_the_inbox_without_a_new_push_and_keeps_it_read(): void
    {
        $notification = StaffNotification::factory()->sent()->create();
        $row = UserNotification::factory()->for(BusinessProfile::factory()->approved()->create()->user)->fromStaff($notification)->read()->create();

        $this->patchJson(route('api.v1.admin.notifications.update', $notification), ['title' => ['ar' => 'تصحيح', 'en' => 'Correction'], 'audience' => 'tayars', 'user_id' => $row->user_id])
            ->assertOk()
            ->assertJsonPath('data.title.en', 'Correction')
            ->assertJsonPath('data.body.en', 'Message body')
            ->assertJsonPath('data.audience', 'all')
            ->assertJsonPath('data.user', null);
        $this->patchJson(route('api.v1.admin.notifications.update', $notification), ['body' => ['en' => 'Only English']])->assertUnprocessable()->assertJsonValidationErrors('body.ar');

        Queue::assertNothingPushed();
        Sanctum::actingAs($row->user);
        $this->getJson(route('api.v1.client.notifications.show', $row))
            ->assertJsonPath('data.title', 'Correction')
            ->assertJsonPath('data.read_at', $row->read_at->toIso8601ZuluString());
    }

    public function test_a_delete_removes_it_from_every_inbox(): void
    {
        $notification = StaffNotification::factory()->sent(2)->create();
        UserNotification::factory()->count(2)->fromStaff($notification)->create();
        $other = UserNotification::factory()->create();

        $this->deleteJson(route('api.v1.admin.notifications.destroy', $notification))->assertNoContent();

        $this->assertModelMissing($notification);
        $this->assertSame([$other->id], UserNotification::query()->pluck('id')->all());
    }

    public function test_only_admins_and_super_admins_have_the_permissions(): void
    {
        foreach ([StaffPermission::NotificationsView, StaffPermission::NotificationsManage] as $permission) {
            $this->assertTrue($this->createStaffUser(StaffRole::Admin)->can($permission->value));
            $this->assertTrue($this->createStaffUser(StaffRole::SuperAdmin)->can($permission->value));
            $this->assertFalse($this->createStaffUser(StaffRole::Ops)->can($permission->value));
            $this->assertFalse($this->createStaffUser(StaffRole::Support)->can($permission->value));
        }
    }
}
