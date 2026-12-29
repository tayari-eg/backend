<?php

namespace Tests\Feature\Domains\Accounts;

use App\Domains\Accounts\Actions\DeleteUserAction;
use App\Domains\Accounts\Models\BusinessProfile;
use App\Domains\Accounts\Models\StaffNotification;
use App\Domains\Accounts\Models\UserNotification;
use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderOffer;
use App\Domains\Orders\Models\OrderRating;
use App\Domains\Orders\Models\OrderStatusHistory;
use App\Domains\Tayars\Models\TayarProfile;
use App\Domains\Tayars\Models\TayarReview;
use App\Domains\Tayars\Models\Vehicle;
use App\Domains\Wallet\Models\Wallet;
use App\Models\User;
use Closure;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Tests\TestCase;

class DeleteUserActionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    /**
     * An account with a national ID, a business profile, a tayar profile and a vehicle, each with a file on the disk.
     */
    private function accountWithFiles(): User
    {
        $business = BusinessProfile::factory()->approved()->create();
        $tayar = TayarProfile::factory()->has(Vehicle::factory())->create(['user_id' => $business->user_id]);
        $file = fn (string $name): UploadedFile => UploadedFile::fake()->image($name);

        $business->user->addMedia($file('front.jpg'))->toMediaCollection('national_id_front');
        $business->addMedia($file('tax.jpg'))->toMediaCollection('tax_card');
        $tayar->addMedia($file('me.jpg'))->toMediaCollection('personal_photo');
        $tayar->vehicle->addMedia($file('bike.jpg'))->toMediaCollection('vehicle_photos');

        $this->assertCount(4, Storage::disk('local')->allFiles());

        return User::query()->findOrFail($business->user_id);
    }

    private function deleteUser(User $user): void
    {
        app(DeleteUserAction::class)->handle($user, User::factory()->create());
    }

    public function test_the_files_leave_the_disk_only_once_the_outermost_transaction_commits(): void
    {
        $user = $this->accountWithFiles();

        DB::transaction(function () use ($user): void {
            $this->deleteUser($user);

            $this->assertModelMissing($user);
            $this->assertDatabaseCount('media', 0);
            $this->assertCount(4, Storage::disk('local')->allFiles());
        });

        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_rolled_back_delete_keeps_every_file_and_row(): void
    {
        $user = $this->accountWithFiles();
        $files = Storage::disk('local')->allFiles();

        DB::beginTransaction();
        $this->deleteUser($user);
        DB::rollBack();

        $this->assertModelExists($user);
        $this->assertDatabaseCount('media', 4);
        $this->assertSame($files, Storage::disk('local')->allFiles());
    }

    public function test_an_order_that_lands_during_the_delete_gives_the_history_error_and_keeps_every_file(): void
    {
        $user = $this->accountWithFiles();
        $files = Storage::disk('local')->allFiles();
        // Runs after the history check, just before the user row is deleted.
        User::deleting(function (User $deleting) use ($user): void {
            if ($deleting->is($user)) {
                Order::factory()->create(['sender_id' => $user->id]);
            }
        });

        try {
            $this->deleteUser($user);
            $this->fail('The delete was expected to be refused.');
        } catch (ValidationException $exception) {
            $this->assertSame(['user' => [__('admin.user_has_history')]], $exception->errors());
        }

        $this->assertModelExists($user);
        $this->assertDatabaseCount('media', 4);
        $this->assertSame($files, Storage::disk('local')->allFiles());
    }

    public function test_a_file_that_cannot_be_removed_is_reported_and_does_not_fail_the_delete(): void
    {
        Exceptions::fake();
        $user = $this->accountWithFiles();
        $attempts = 0;
        $this->mock(Filesystem::class)->shouldReceive('removeAllFiles')->times(4)->andReturnUsing(function () use (&$attempts): void {
            // The first removal throws; the others fail silently, as a disk without "throw" does.
            throw_if(++$attempts === 1, new RuntimeException('Disk error'));
        });

        $this->deleteUser($user);

        $this->assertModelMissing($user);
        Exceptions::assertReportedCount(4);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Disk error');
        Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), 'could not be removed'));
    }

    public function test_the_tayar_profile_and_the_user_are_locked_in_that_order_before_any_plain_read(): void
    {
        $user = $this->accountWithFiles();
        $actor = User::factory()->create();
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        app(DeleteUserAction::class)->handle($user, $actor);

        $selects = array_values(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select')));
        $this->assertMatchesRegularExpression('/tayar_profiles.* for update$/', $selects[0]);
        $this->assertMatchesRegularExpression('/users.* for update$/', $selects[1]);
    }

    /**
     * @return array<string, array{Closure(self, User): mixed}>
     */
    public static function history(): array
    {
        return [
            'sent an order' => [fn (self $test, User $user) => Order::factory()->create(['sender_id' => $user->id])],
            'receives an order' => [fn (self $test, User $user) => Order::factory()->create(['receiver_user_id' => $user->id])],
            'took an order' => [fn (self $test, User $user) => Order::factory()->create(['tayar_id' => $user->id])],
            'cancelled an order' => [fn (self $test, User $user) => Order::factory()->create(['cancelled_by' => $user->id])],
            'is owed a cancel fee' => [fn (self $test, User $user) => Order::factory()->create(['cancel_fee_owed_to_tayar_id' => $user->id])],
            'sent a deleted order' => [fn (self $test, User $user) => Order::factory()->create(['sender_id' => $user->id])->delete()],
            'was offered an order' => [fn (self $test, User $user) => OrderOffer::factory()->create(['tayar_id' => $user->id])],
            'changed an order' => [fn (self $test, User $user) => OrderStatusHistory::factory()->create(['changed_by' => $user->id])],
            'rated' => [fn (self $test, User $user) => OrderRating::factory()->create(['rater_id' => $user->id])],
            'was rated' => [fn (self $test, User $user) => OrderRating::factory()->create(['rated_user_id' => $user->id])],
            'hid a rating comment' => [fn (self $test, User $user) => OrderRating::factory()->withHiddenComment($user->id)->create()],
            'has a wallet transaction' => [fn (self $test, User $user) => $test->postToWallet(Wallet::factory()->create(['user_id' => $user->id]), '10.00')],
            'posted to a wallet' => [fn (self $test, User $user) => DB::table('wallet_postings')->where('id', $test->postToWallet(Wallet::factory()->create(), '10.00')->id)->update(['created_by' => $user->id])],
            'reviewed a business' => [fn (self $test, User $user) => BusinessProfile::factory()->create(['reviewed_by' => $user->id])],
            'reviewed a tayar' => [fn (self $test, User $user) => TayarProfile::factory()->create(['reviewed_by' => $user->id])],
            'is in a tayar review' => [fn (self $test, User $user) => TayarReview::factory()->create(['reviewed_by' => $user->id])],
            'reviewed a national ID' => [fn (self $test, User $user) => User::factory()->create(['id_reviewed_by' => $user->id])],
        ];
    }

    /**
     * @param  Closure(self, User): mixed  $createHistory
     */
    #[DataProvider('history')]
    public function test_an_account_with_any_history_is_kept(Closure $createHistory): void
    {
        $user = User::factory()->create();
        $createHistory($this, $user);

        try {
            $this->deleteUser($user);
            $this->fail('The delete was expected to be refused.');
        } catch (ValidationException $exception) {
            $this->assertSame(['user' => [__('admin.user_has_history')]], $exception->errors());
        }

        $this->assertModelExists($user);
    }

    public function test_staff_who_sent_a_notification_are_kept(): void
    {
        $notification = StaffNotification::factory()->create();

        try {
            $this->deleteUser($notification->creator);
            $this->fail('The delete was expected to be refused.');
        } catch (ValidationException $exception) {
            $this->assertSame(['user' => [__('admin.user_has_history')]], $exception->errors());
        }

        $this->assertModelExists($notification->creator);
    }

    public function test_a_recipient_is_deleted_with_the_inbox_and_the_sent_notification_stays(): void
    {
        $user = User::factory()->create();
        $sent = StaffNotification::factory()->toUser($user)->sent()->create();
        UserNotification::factory()->for($user)->create();
        UserNotification::factory()->for($user)->fromStaff($sent)->create();
        $other = UserNotification::factory()->create();

        $this->deleteUser($user);

        $this->assertModelMissing($user);
        $this->assertSame([$other->id], UserNotification::query()->pluck('id')->all());
        $this->assertNull($sent->refresh()->user_id);
    }
}
