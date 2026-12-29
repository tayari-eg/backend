<?php

namespace Tests\Feature\Domains\Accounts;

use App\Domains\Accounts\Actions\CreateStaffNotificationAction;
use App\Domains\Accounts\Actions\QueuePushToDevicesAction;
use App\Domains\Accounts\Enums\Locale;
use App\Domains\Accounts\Enums\NotificationAudience;
use App\Domains\Accounts\Enums\StaffRole;
use App\Domains\Accounts\Models\BusinessProfile;
use App\Domains\Accounts\Models\StaffNotification;
use App\Domains\Accounts\Models\UserDevice;
use App\Domains\Accounts\Models\UserNotification;
use App\Domains\Tayars\Models\TayarProfile;
use App\Jobs\SendPushToDevice;
use App\Jobs\SendStaffNotificationChunk;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class SendStaffNotificationChunkTest extends TestCase
{
    use RefreshDatabase;

    private const string KEY = '11111111-1111-4111-8111-111111111111';

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tayari.notifications.chunk_size' => 2]);
        $this->staff = $this->createStaffUser();
        Queue::fake();
    }

    private function create(NotificationAudience $audience = NotificationAudience::All, ?int $userId = null, ?string $key = null): StaffNotification
    {
        return app(CreateStaffNotificationAction::class)->handle($this->staff, $key ?? (string) Str::uuid(), $audience, $userId, ['ar' => 'عرض', 'en' => 'Offer'], ['ar' => 'خصم اليوم', 'en' => 'A discount today']);
    }

    /**
     * @return Collection<int, User>
     */
    private function usersWithDevices(int $count): Collection
    {
        return User::factory()->count($count)->has(UserDevice::factory(), 'devices')->create();
    }

    private function runJob(SendStaffNotificationChunk $job): void
    {
        $this->app->call([$job, 'handle']);
    }

    /**
     * Runs the queued chunk jobs, each queueing the next, until none is left.
     *
     * @return int how many ran
     */
    private function runAllChunks(): int
    {
        for ($ran = 0; $ran < Queue::pushed(SendStaffNotificationChunk::class)->count(); $ran++) {
            $this->runJob(Queue::pushed(SendStaffNotificationChunk::class)->values()->get($ran));
        }

        return $ran;
    }

    /**
     * @return list<int>
     */
    private function pushedUserIds(): array
    {
        return Queue::pushed(SendPushToDevice::class)->map(fn (SendPushToDevice $job): int => $job->userId)->values()->all();
    }

    public function test_the_send_goes_through_the_users_in_chunks_on_the_notifications_queue(): void
    {
        $users = $this->usersWithDevices(5);
        $users[1]->update(['locale' => Locale::En]);

        $notification = $this->create();

        $this->assertNull($notification->refresh()->sent_at);
        $this->assertSame(3, $this->runAllChunks());

        $notification->refresh();
        $this->assertSame(5, $notification->recipients_count);
        $this->assertNotNull($notification->sent_at);
        $this->assertSame($users->modelKeys(), UserNotification::query()->orderBy('user_id')->pluck('user_id')->all());
        $this->assertSame($users->modelKeys(), $this->pushedUserIds());
        Queue::assertPushed(SendStaffNotificationChunk::class, fn (SendStaffNotificationChunk $job): bool => $job->queue === 'notifications');

        foreach (Queue::pushed(SendPushToDevice::class) as $job) {
            $row = UserNotification::query()->where('user_id', $job->userId)->sole();
            $this->assertSame('notifications', $job->queue);
            $this->assertSame(['type' => 'staff_message', 'notification_id' => (string) $row->id], $job->data);
            $this->assertSame($job->userId === $users[1]->id ? ['Offer', 'A discount today'] : ['عرض', 'خصم اليوم'], [$job->title, $job->body]);
            $this->assertNull($row->getRawOriginal('title'));
            $this->assertNull($row->getRawOriginal('body'));
        }
    }

    public function test_an_exact_number_of_full_chunks_and_an_empty_audience_both_finish(): void
    {
        $this->usersWithDevices(2);

        $full = $this->create();
        $empty = $this->create(NotificationAudience::Tayars);
        $this->runAllChunks();

        $this->assertSame([2, true], [$full->refresh()->recipients_count, $full->sent_at !== null]);
        $this->assertSame([0, true], [$empty->refresh()->recipients_count, $empty->sent_at !== null]);
    }

    public function test_each_audience_reaches_only_its_active_non_staff_users(): void
    {
        $business = BusinessProfile::factory()->approved()->create()->user_id;
        $tayar = TayarProfile::factory()->approved()->create()->user_id;
        $both = BusinessProfile::factory()->approved()->create()->user_id;
        TayarProfile::factory()->approved()->create(['user_id' => $both]);
        $pendingBusiness = BusinessProfile::factory()->create()->user_id;
        $pendingTayar = TayarProfile::factory()->create()->user_id;
        $plain = User::factory()->create()->id;
        // Never reached: blocked users and staff, even with an approved profile.
        BusinessProfile::factory()->approved()->create(['user_id' => User::factory()->blocked()]);
        TayarProfile::factory()->approved()->create(['user_id' => User::factory()->blocked()]);
        BusinessProfile::factory()->approved()->create(['user_id' => $this->createStaffUser(StaffRole::Support)->id]);

        // The factories' reviewers are ordinary accounts too.
        $customers = User::query()->customers()->where('status', 'active')->orderBy('id')->pluck('id')->all();
        $this->assertEmpty(array_diff([$business, $tayar, $both, $pendingBusiness, $pendingTayar, $plain], $customers));

        foreach ([
            [NotificationAudience::Businesses, null, [$business, $both]],
            [NotificationAudience::Tayars, null, [$tayar, $both]],
            [NotificationAudience::All, null, $customers],
            [NotificationAudience::User, $plain, [$plain]],
        ] as [$audience, $userId, $expected]) {
            $notification = $this->create($audience, $userId);
            $this->runAllChunks();

            $this->assertSame($expected, UserNotification::query()->where('staff_notification_id', $notification->id)->orderBy('user_id')->pluck('user_id')->all(), $audience->value);
        }
    }

    public function test_a_chunk_job_that_runs_again_goes_on_and_nobody_gets_it_twice(): void
    {
        $users = $this->usersWithDevices(5);
        $notification = $this->create();
        $first = Queue::pushed(SendStaffNotificationChunk::class)->sole();

        $this->runJob($first);
        $this->runJob($first);
        $this->runAllChunks();

        $this->assertSame($users->modelKeys(), UserNotification::query()->orderBy('user_id')->pluck('user_id')->all());
        $this->assertSame($users->modelKeys(), $this->pushedUserIds());
        $this->assertSame(5, $notification->refresh()->recipients_count);
    }

    public function test_a_crash_after_the_rows_were_saved_loses_those_pushes_but_never_repeats_them(): void
    {
        $users = $this->usersWithDevices(3);
        $this->create();
        $first = Queue::pushed(SendStaffNotificationChunk::class)->sole();
        $this->mock(QueuePushToDevicesAction::class)->shouldReceive('handle')->andThrow(new RuntimeException('The worker died.'));

        try {
            $this->runJob($first);
            $this->fail('The crash was expected.');
        } catch (RuntimeException) {
        }

        $this->app->forgetInstance(QueuePushToDevicesAction::class);
        $this->runJob($first);
        $this->runAllChunks();

        $this->assertSame(3, UserNotification::query()->count());
        $this->assertSame([$users[2]->id], $this->pushedUserIds());
    }

    public function test_a_failure_while_saving_a_chunk_saves_nothing_so_the_retry_does_it_all(): void
    {
        $users = $this->usersWithDevices(2);
        $notification = $this->create();
        $job = Queue::pushed(SendStaffNotificationChunk::class)->sole();
        $shouldFail = true;
        StaffNotification::updating(function () use (&$shouldFail): void {
            if ($shouldFail) {
                throw new RuntimeException('The save failed.');
            }
        });

        try {
            $this->runJob($job);
            $this->fail('The failure was expected.');
        } catch (RuntimeException) {
        }

        $this->assertDatabaseCount('user_notifications', 0);
        Queue::assertNotPushed(SendPushToDevice::class);

        $shouldFail = false;
        $this->runJob($job);

        $this->assertSame($users->modelKeys(), $this->pushedUserIds());
        $this->assertSame(2, $notification->refresh()->recipients_count);
    }

    public function test_a_row_the_user_deleted_does_not_come_back_on_a_retry(): void
    {
        $users = $this->usersWithDevices(3);
        $this->create();
        $first = Queue::pushed(SendStaffNotificationChunk::class)->sole();
        $this->runJob($first);
        UserNotification::query()->where('user_id', $users[0]->id)->sole()->delete();

        $this->runJob($first);
        $this->runAllChunks();
        $this->runJob($first);

        $this->assertSame([$users[1]->id, $users[2]->id], UserNotification::query()->orderBy('user_id')->pluck('user_id')->all());
        $this->assertSame($users->modelKeys(), $this->pushedUserIds());
    }

    public function test_a_user_who_joined_after_the_notification_was_created_does_not_get_it(): void
    {
        $users = $this->usersWithDevices(3);
        $this->create();
        $this->runJob(Queue::pushed(SendStaffNotificationChunk::class)->sole());
        $late = User::factory()->create();

        $this->runAllChunks();

        $this->assertSame($users->modelKeys(), UserNotification::query()->orderBy('user_id')->pluck('user_id')->all());
        $this->assertSame(0, $late->inboxNotifications()->count());
    }

    public function test_repeating_the_key_recovers_a_lost_first_job_without_users_who_joined_later(): void
    {
        $users = $this->usersWithDevices(3);
        $notification = $this->create(key: self::KEY);
        // The job is lost with the old fake.
        Queue::fake();
        $this->travel(1)->minutes();
        $late = $this->usersWithDevices(1)->sole();

        $repeated = $this->create(key: self::KEY);
        $this->runAllChunks();

        $this->assertTrue($repeated->is($notification));
        $this->assertFalse($repeated->wasRecentlyCreated);
        $this->assertTrue(Queue::pushed(SendStaffNotificationChunk::class)->first()->afterCommit);
        $this->assertSame($users->modelKeys(), UserNotification::query()->orderBy('user_id')->pluck('user_id')->all());
        $this->assertSame($users->modelKeys(), $this->pushedUserIds());
        $this->assertSame(0, $late->inboxNotifications()->count());
        $this->assertNotNull($notification->refresh()->sent_at);
    }

    public function test_repeating_the_key_resumes_a_send_that_stopped_halfway(): void
    {
        $users = $this->usersWithDevices(5);
        $notification = $this->create(key: self::KEY);
        $this->runJob(Queue::pushed(SendStaffNotificationChunk::class)->sole());
        $this->assertSame([$users[0]->id, $users[1]->id], $this->pushedUserIds());
        // The next chunk job is lost with the old fake.
        Queue::fake();

        $this->create(key: self::KEY);
        $this->runAllChunks();

        $this->assertSame($users->modelKeys(), UserNotification::query()->orderBy('user_id')->pluck('user_id')->all());
        $this->assertSame([$users[2]->id, $users[3]->id, $users[4]->id], $this->pushedUserIds());
        $this->assertSame(5, $notification->refresh()->recipients_count);
    }

    public function test_a_double_click_queues_two_sends_but_nobody_gets_it_twice(): void
    {
        $users = $this->usersWithDevices(5);

        $this->create(key: self::KEY);
        $this->create(key: self::KEY);
        Queue::assertPushedTimes(SendStaffNotificationChunk::class, 2);
        $this->runAllChunks();

        $this->assertDatabaseCount('staff_notifications', 1);
        $this->assertSame($users->modelKeys(), UserNotification::query()->orderBy('user_id')->pluck('user_id')->all());
        $this->assertSame($users->modelKeys(), collect($this->pushedUserIds())->sort()->values()->all());
    }

    public function test_two_clicks_racing_each_other_return_one_notification_and_resume_it(): void
    {
        $this->usersWithDevices(1);
        $first = $this->create(key: self::KEY);
        Queue::fake();
        // The second click looked before the first one was saved, so only the unique index stops it.
        $racing = new class extends CreateStaffNotificationAction
        {
            private bool $hasLooked = false;

            protected function existing(User $staff, string $idempotencyKey): ?StaffNotification
            {
                if (! $this->hasLooked) {
                    $this->hasLooked = true;

                    return null;
                }

                return parent::existing($staff, $idempotencyKey);
            }
        };

        $second = $racing->handle($this->staff, self::KEY, NotificationAudience::All, null, ['ar' => 'عرض', 'en' => 'Offer'], ['ar' => 'خصم', 'en' => 'Discount']);

        $this->assertTrue($second->is($first));
        $this->assertDatabaseCount('staff_notifications', 1);
        Queue::assertPushedTimes(SendStaffNotificationChunk::class, 1);
    }

    public function test_repeating_the_key_of_a_finished_send_queues_nothing(): void
    {
        $this->usersWithDevices(1);
        $this->create(key: self::KEY);
        $this->runAllChunks();
        Queue::fake();

        $this->create(key: self::KEY);

        Queue::assertNothingPushed();
    }

    public function test_waiting_chunk_jobs_stop_quietly_when_the_notification_is_deleted(): void
    {
        $this->usersWithDevices(3);
        $notification = $this->create();
        $this->runJob(Queue::pushed(SendStaffNotificationChunk::class)->sole());
        $pushes = count($this->pushedUserIds());

        $notification->delete();
        $this->runAllChunks();

        $this->assertDatabaseCount('user_notifications', 0);
        $this->assertCount($pushes, $this->pushedUserIds());
        Queue::assertPushedTimes(SendStaffNotificationChunk::class, 2);
    }

    public function test_the_first_chunk_is_queued_only_after_the_commit(): void
    {
        $this->create();

        // The fake queue ignores transactions, so the flag is what can be checked.
        $this->assertTrue(Queue::pushed(SendStaffNotificationChunk::class)->sole()->afterCommit);
    }

    public function test_the_scheduled_worker_takes_the_default_queue_first(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'queue:work'));

        $this->assertStringContainsString('queue:work --queue=default,notifications --stop-when-empty --max-time=50 --tries=3', $event->command);
    }
}
