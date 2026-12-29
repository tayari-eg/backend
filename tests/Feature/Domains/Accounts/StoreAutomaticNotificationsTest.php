<?php

namespace Tests\Feature\Domains\Accounts;

use App\Domains\Accounts\Actions\SendPushNotificationAction;
use App\Domains\Accounts\Enums\Locale;
use App\Domains\Accounts\Models\UserDevice;
use App\Domains\Accounts\Models\UserNotification;
use App\Domains\Orders\Actions\AcceptOfferAction;
use App\Domains\Orders\Actions\DispatchOrderOffersAction;
use App\Domains\Orders\Enums\OrderStatus;
use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderOffer;
use App\Domains\Wallet\Actions\AdjustWalletAction;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletAdjustmentReason;
use App\Jobs\SendPushToDevice;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class StoreAutomaticNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    private function send(User $user): void
    {
        app(SendPushNotificationAction::class)->handle($user, 'order_delivered', 'push.order_delivered.title', 'push.order_delivered.body', ['code' => 'TY-ABC234'], ['order_id' => 15]);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function deviceCounts(): array
    {
        return ['no device' => [0], 'one device' => [1], 'three devices' => [3]];
    }

    #[DataProvider('deviceCounts')]
    public function test_one_row_is_saved_however_many_devices_and_each_push_carries_its_id(int $devices): void
    {
        $user = User::factory()->create(['locale' => Locale::En]);
        UserDevice::factory()->count($devices)->for($user)->create();

        $this->send($user);

        $row = UserNotification::query()->sole();
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame('order_delivered', $row->type);
        $this->assertSame(['ar' => 'تم تسليم الطلب', 'en' => 'Order delivered'], $row->getTranslations('title'));
        $this->assertSame(['ar' => 'تم تسليم الطلب TY-ABC234.', 'en' => 'Order TY-ABC234 was delivered.'], $row->getTranslations('body'));
        $this->assertSame(['order_id' => '15'], $row->data);
        $this->assertNull($row->read_at);

        Queue::assertPushedTimes(SendPushToDevice::class, $devices);
        Queue::pushed(SendPushToDevice::class)->each(function (SendPushToDevice $job) use ($row): void {
            $this->assertSame(['type' => 'order_delivered', 'order_id' => '15', 'notification_id' => (string) $row->id], $job->data);
            $this->assertSame('Order TY-ABC234 was delivered.', $job->body);
            $this->assertNull($job->queue);
        });
    }

    public function test_an_order_offer_is_not_saved_and_its_push_has_no_notification_id(): void
    {
        $tayar = $this->onlineTayar(30.0450, 31.2360);
        UserDevice::factory()->create(['user_id' => $tayar->user_id]);

        [$offer] = app(DispatchOrderOffersAction::class)->handle(Order::factory()->create());

        $this->assertDatabaseCount('user_notifications', 0);

        $jobs = app(SendPushNotificationAction::class)->handle($offer->tayar, 'order_offer', 'push.order_offer.title', 'push.order_offer.body', queue: false, store: false);
        $this->assertSame(['type' => 'order_offer'], $jobs->sole()->data);
    }

    public function test_a_failed_save_is_reported_and_the_order_the_wallet_and_the_push_go_on(): void
    {
        Exceptions::fake();
        UserNotification::creating(fn () => throw new RuntimeException('The insert failed.'));
        $tayar = $this->onlineTayar(30.0450, 31.2360);
        $order = Order::factory()->create();
        UserDevice::factory()->create(['user_id' => $order->sender_id]);
        $wallet = Wallet::factory()->create();
        UserDevice::factory()->for($wallet->user)->create();

        app(AcceptOfferAction::class)->handle(OrderOffer::factory()->forTayar($tayar)->create(['order_id' => $order->id]), User::query()->findOrFail($tayar->user_id));
        app(AdjustWalletAction::class)->handle($wallet, BigDecimal::of('5.00'), WalletAdjustmentReason::factory()->create(), 'Gift', (string) Str::uuid(), User::factory()->create());

        $this->assertSame(OrderStatus::Pending, $order->refresh()->status);
        $this->assertSame('5.00', $wallet->refresh()->balance);
        $this->assertDatabaseCount('user_notifications', 0);
        $this->assertSame(['order_accepted', 'wallet_adjusted'], Queue::pushed(SendPushToDevice::class)->map(fn (SendPushToDevice $job): string => $job->data['type'])->all());
        Queue::pushed(SendPushToDevice::class)->each(fn (SendPushToDevice $job) => $this->assertArrayNotHasKey('notification_id', $job->data));
        Exceptions::assertReportedCount(2);
    }

    public function test_a_failed_insert_leaves_the_callers_open_transaction_usable(): void
    {
        Exceptions::fake();
        $user = User::factory()->create();
        $deleted = User::factory()->create();
        User::query()->whereKey($deleted->id)->delete();

        DB::transaction(function () use ($user, $deleted): void {
            $level = DB::transactionLevel();
            $user->update(['name' => 'Before']);
            // A real database error: the foreign key has no user.
            $this->send($deleted);
            $this->assertSame($level, DB::transactionLevel());
            $user->update(['email' => 'after@example.com']);
        });

        $this->assertDatabaseHas('users', ['id' => $user->id, 'name' => 'Before', 'email' => 'after@example.com']);
        $this->assertDatabaseCount('user_notifications', 0);
        Exceptions::assertReportedCount(1);
    }

    public function test_a_blocked_user_gets_the_row_but_no_push(): void
    {
        $user = User::factory()->blocked()->create();
        UserDevice::factory()->for($user)->create();

        $this->send($user);

        $this->assertDatabaseCount('user_notifications', 1);
        Queue::assertNothingPushed();
    }
}
