<?php

namespace Tests\Feature\Api\V1\Client;

use App\Domains\Accounts\Models\BusinessProfile;
use App\Domains\Accounts\Models\StaffNotification;
use App\Domains\Accounts\Models\UserNotification;
use App\Domains\Tayars\Models\TayarProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Accept-Language', 'en');
        $this->user = BusinessProfile::factory()->approved()->create()->user;
        Sanctum::actingAs($this->user);
    }

    /**
     * @return list<array{string, string}> the method and URL of every inbox endpoint
     */
    private function endpoints(UserNotification $notification): array
    {
        return [
            ['GET', route('api.v1.client.notifications.index')],
            ['GET', route('api.v1.client.notifications.unread-count')],
            ['POST', route('api.v1.client.notifications.read-all')],
            ['GET', route('api.v1.client.notifications.show', $notification)],
            ['POST', route('api.v1.client.notifications.read', $notification)],
            ['POST', route('api.v1.client.notifications.unread', $notification)],
            ['DELETE', route('api.v1.client.notifications.destroy', $notification)],
        ];
    }

    public function test_i_list_only_my_notifications_newest_first_with_cursor_pages(): void
    {
        $older = UserNotification::factory()->for($this->user)->read()->create();
        $newer = UserNotification::factory()->for($this->user)->fromStaff()->create();
        UserNotification::factory()->create();

        $first = $this->getJson(route('api.v1.client.notifications.index', ['per_page' => 1]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $newer->id);
        $this->getJson(route('api.v1.client.notifications.index', ['per_page' => 1, 'cursor' => $first->json('meta.next_cursor')]))
            ->assertJsonPath('data.0.id', $older->id)
            ->assertJsonPath('meta.next_cursor', null);

        $this->getJson(route('api.v1.client.notifications.index', ['unread' => 'true']))->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $newer->id);
        $this->getJson(route('api.v1.client.notifications.index', ['unread' => 'false']))->assertJsonCount(2, 'data');
        $this->getJson(route('api.v1.client.notifications.index', ['unread' => 'maybe']))->assertUnprocessable()->assertJsonValidationErrors('unread');
    }

    public function test_the_text_follows_the_request_language_for_automatic_and_staff_notifications(): void
    {
        $automatic = UserNotification::factory()->for($this->user)->create();
        $staff = UserNotification::factory()->for($this->user)->fromStaff()->create();

        foreach (['en' => ['A tayar accepted your order', 'Message title', 'Message body'], 'ar' => ['طيار قبل طلبك', 'عنوان الرسالة', 'نص الرسالة']] as $locale => [$automaticTitle, $staffTitle, $staffBody]) {
            $this->withHeader('Accept-Language', $locale)
                ->getJson(route('api.v1.client.notifications.index'))
                ->assertOk()
                ->assertJsonPath('data.0.title', $staffTitle)
                ->assertJsonPath('data.0.body', $staffBody)
                ->assertJsonPath('data.0.type', 'staff_message')
                ->assertJsonPath('data.1.title', $automaticTitle);
            $this->getJson(route('api.v1.client.notifications.show', $staff))->assertJsonPath('data.title', $staffTitle);
        }

        $response = $this->getJson(route('api.v1.client.notifications.show', $automatic))
            ->assertJsonPath('data.data', ['order_id' => '15'])
            ->assertJsonPath('data.created_at', $automatic->created_at->toIso8601ZuluString());
        $this->assertSame(['id', 'type', 'title', 'body', 'data', 'read_at', 'created_at'], array_keys($response->json('data')));
        $this->assertStringContainsString('"data":{}', $this->getJson(route('api.v1.client.notifications.show', $staff))->getContent());
    }

    public function test_the_list_runs_the_same_queries_for_any_number_of_staff_notifications(): void
    {
        UserNotification::factory()->for($this->user)->fromStaff()->create();
        // The first request also loads the user's roles.
        $this->getJson(route('api.v1.client.notifications.index'))->assertOk();
        $one = $this->countQueries(fn () => $this->getJson(route('api.v1.client.notifications.index'))->assertJsonCount(1, 'data'));
        UserNotification::factory()->count(4)->for($this->user)->fromStaff()->create();
        $five = $this->countQueries(fn () => $this->getJson(route('api.v1.client.notifications.index'))->assertJsonCount(5, 'data'));

        $this->assertSame($one, $five);
    }

    public function test_opening_does_not_mark_as_read_and_reading_twice_keeps_the_first_time(): void
    {
        $this->freezeSecond();
        $notification = UserNotification::factory()->for($this->user)->create();

        $this->getJson(route('api.v1.client.notifications.show', $notification))->assertOk()->assertJsonPath('data.read_at', null);
        $this->getJson(route('api.v1.client.notifications.unread-count'))->assertOk()->assertExactJson(['data' => ['unread_count' => 1]]);

        $readAt = now()->toIso8601ZuluString();
        $this->postJson(route('api.v1.client.notifications.read', $notification))->assertOk()->assertJsonPath('data.read_at', $readAt);
        $this->travel(5)->minutes();
        $this->postJson(route('api.v1.client.notifications.read', $notification))->assertOk()->assertJsonPath('data.read_at', $readAt);
        $this->getJson(route('api.v1.client.notifications.unread-count'))->assertJsonPath('data.unread_count', 0);

        foreach (range(1, 2) as $ignored) {
            $this->postJson(route('api.v1.client.notifications.unread', $notification))->assertOk()->assertJsonPath('data.read_at', null);
        }
        $this->getJson(route('api.v1.client.notifications.unread-count'))->assertJsonPath('data.unread_count', 1);
    }

    public function test_read_all_touches_only_my_unread_notifications(): void
    {
        $this->freezeSecond();
        $read = UserNotification::factory()->for($this->user)->create(['read_at' => now()->subDay()]);
        $unread = UserNotification::factory()->count(2)->for($this->user)->create();
        $theirs = UserNotification::factory()->create();

        $this->postJson(route('api.v1.client.notifications.read-all'))->assertOk()->assertExactJson(['data' => ['unread_count' => 0]]);

        $this->assertTrue($read->refresh()->read_at->equalTo(now()->subDay()));
        $unread->each(fn (UserNotification $notification) => $this->assertTrue($notification->refresh()->read_at->equalTo(now())));
        $this->assertNull($theirs->refresh()->read_at);
    }

    public function test_deleting_removes_only_my_row(): void
    {
        $staffNotification = StaffNotification::factory()->create();
        $mine = UserNotification::factory()->for($this->user)->fromStaff($staffNotification)->create();
        $theirs = UserNotification::factory()->fromStaff($staffNotification)->create();

        $this->deleteJson(route('api.v1.client.notifications.destroy', $mine))->assertNoContent();

        $this->assertModelMissing($mine);
        $this->assertModelExists($theirs);
        $this->assertModelExists($staffNotification);
        $this->getJson(route('api.v1.client.notifications.show', $mine))->assertNotFound();
    }

    public function test_someone_elses_notification_is_forbidden_and_unchanged(): void
    {
        $theirs = UserNotification::factory()->create();

        foreach (array_slice($this->endpoints($theirs), 3) as [$method, $url]) {
            $this->json($method, $url)->assertForbidden();
        }

        $this->assertModelExists($theirs);
        $this->assertNull($theirs->refresh()->read_at);
    }

    public function test_guests_blocked_users_and_staff_have_no_inbox(): void
    {
        $blocked = User::factory()->blocked()->create();
        $staff = $this->createStaffUser();

        foreach ([$blocked, $staff] as $user) {
            Sanctum::actingAs($user);
            foreach ($this->endpoints(UserNotification::factory()->for($user)->create()) as [$method, $url]) {
                $this->json($method, $url)->assertForbidden();
            }
        }

        $this->app['auth']->forgetGuards();
        foreach ($this->endpoints(UserNotification::factory()->create()) as [$method, $url]) {
            $this->json($method, $url)->assertUnauthorized();
        }
    }

    public function test_a_user_who_is_only_a_tayar_uses_the_same_inbox(): void
    {
        foreach ([TayarProfile::factory()->approved(), TayarProfile::factory()] as $profile) {
            $tayar = $profile->create()->user;
            Sanctum::actingAs($tayar);
            $notification = UserNotification::factory()->for($tayar)->create(['type' => 'rank_changed']);

            $this->getJson(route('api.v1.client.notifications.index'))->assertOk()->assertJsonPath('data.0.id', $notification->id);
            $this->postJson(route('api.v1.client.notifications.read', $notification))->assertOk();
        }
    }
}
