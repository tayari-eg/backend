<?php

namespace Tests\Feature\Domains\Orders;

use App\Contracts\PushSender;
use App\Domains\Accounts\Enums\UserStatus;
use App\Domains\Accounts\Models\UserDevice;
use App\Domains\Orders\Actions\SendOrderMessageAction;
use App\Domains\Orders\Enums\OrderMessageSide;
use App\Domains\Orders\Events\OrderMessageSent;
use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderMessage;
use App\Domains\Tayars\Models\TayarProfile;
use App\Exceptions\InvalidPushTokenException;
use App\Models\User;
use App\Services\Push\FcmPushSender;
use Closure;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class OrderMessagePushesTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;

    private TestHandler $logs;

    protected function setUp(): void
    {
        parent::setUp();

        // A real queue connection, so a queued push would leave a row in the jobs table.
        config(['queue.default' => 'database']);
        $this->logs = new TestHandler;
        Log::swap(new Logger('test', [$this->logs]));

        $this->order = Order::factory()->acceptedBy(TayarProfile::factory()->approved()->create())->create();
        UserDevice::factory()->for($this->order->sender)->create();
        UserDevice::factory()->for($this->order->tayar)->create();
    }

    /**
     * @param  ?Closure(UserDevice): void  $onSend  runs on each send, and may throw
     */
    private function fakePushSender(bool $failing = false, ?Closure $onSend = null): PushSender
    {
        $sender = new class($failing, $onSend) implements PushSender
        {
            /** @var list<array{int, string, string, array<string, string>}> */
            public array $sent = [];

            /** @var list<int> */
            public array $deviceIds = [];

            public function __construct(private bool $failing, private ?Closure $onSend) {}

            public function send(UserDevice $device, string $title, string $body, array $data): void
            {
                $this->sent[] = [$device->user_id, $title, $body, $data];
                $this->deviceIds[] = $device->id;
                ($this->onSend ?? fn () => null)($device);

                if ($this->failing) {
                    throw new RuntimeException("FCM is down: {$body}");
                }
            }
        };

        $this->app->instance(PushSender::class, $sender);

        return $sender;
    }

    private function send(string $side, User $user, string $body): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->postJson(route("api.v1.{$side}.orders.messages.store", $this->order), ['body' => $body, 'idempotency_key' => (string) Str::uuid()]);
    }

    private function assertNotLogged(string $text): void
    {
        $this->assertStringNotContainsString($text, (string) json_encode(array_map(fn ($record): array => $record->toArray(), $this->logs->getRecords()), JSON_UNESCAPED_UNICODE));
    }

    public function test_a_message_from_the_business_is_pushed_only_to_the_tayar_without_the_queue_or_the_inbox(): void
    {
        $sender = $this->fakePushSender();
        $body = str_repeat('م', 99).':code tail';

        $id = $this->send('client', $this->order->sender, $body)->assertCreated()->json('data.id');

        $this->assertSame([[
            $this->order->tayar_id,
            "{$this->order->sender->businessProfile->business_name} · {$this->order->code}",
            str_repeat('م', 99).':',
            ['type' => 'order_message', 'order_id' => (string) $this->order->id, 'message_id' => (string) $id, 'recipient_side' => 'tayar'],
        ]], $sender->sent);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('user_notifications', 0);
    }

    public function test_a_message_from_the_tayar_is_pushed_only_to_the_business(): void
    {
        $sender = $this->fakePushSender();

        $id = $this->send('tayar', $this->order->tayar, 'At the door')->assertCreated()->json('data.id');

        $this->assertSame([[
            $this->order->sender_id,
            "{$this->order->tayar->name} · {$this->order->code}",
            'At the door',
            ['type' => 'order_message', 'order_id' => (string) $this->order->id, 'message_id' => (string) $id, 'recipient_side' => 'client'],
        ]], $sender->sent);
    }

    public function test_a_blocked_user_gets_no_push(): void
    {
        $sender = $this->fakePushSender();
        $this->order->tayar->forceFill(['status' => UserStatus::Blocked])->save();

        $this->send('client', $this->order->sender, 'Hello')->assertCreated();

        $this->assertSame([], $sender->sent);
    }

    public function test_a_failed_push_still_sends_the_message_and_logs_no_text(): void
    {
        $sender = $this->fakePushSender(failing: true);

        $this->send('client', $this->order->sender, 'Private words')->assertCreated();

        $this->assertCount(1, $sender->sent);
        $this->assertDatabaseCount('order_messages', 1);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertTrue($this->logs->hasWarning('Order message push not sent'));
        $this->assertNotLogged('Private words');
    }

    public function test_a_failure_while_preparing_the_push_does_not_fail_the_request(): void
    {
        $this->fakePushSender();
        Event::listen('eloquent.retrieved: '.UserDevice::class, fn () => throw new RuntimeException('Private words'));

        $this->send('client', $this->order->sender, 'Private words')->assertCreated();

        $this->assertTrue($this->logs->hasWarning('Order message push not sent'));
        $this->assertNotLogged('Private words');
    }

    public function test_the_log_only_sender_logs_no_message_text(): void
    {
        config(['services.firebase.credentials' => null]);

        $this->send('client', $this->order->sender, 'Private words')->assertCreated();

        $this->assertTrue($this->logs->hasWarningThatContains('Push not sent'));
        $this->assertNotLogged('Private words');
    }

    /**
     * The tayar's devices, the one seen last first, in place of the one from setUp().
     *
     * @return list<int>
     */
    private function tayarDevices(int $count): array
    {
        $this->order->tayar->devices()->delete();

        return collect(range(1, $count))
            ->map(fn (int $minutesAgo): int => UserDevice::factory()->for($this->order->tayar)->create(['last_seen_at' => now()->subMinutes($minutesAgo)])->id)
            ->all();
    }

    private function saveMessage(string $body = 'Hello'): OrderMessage
    {
        return app(SendOrderMessageAction::class)->handle($this->order, $this->order->sender, OrderMessageSide::Business, $body, (string) Str::uuid());
    }

    public function test_the_push_waits_until_the_app_terminates(): void
    {
        $sender = $this->fakePushSender();

        $this->saveMessage();
        $this->assertSame([], $sender->sent);

        $this->app->terminate();
        $this->assertCount(1, $sender->sent);
    }

    public function test_a_rolled_back_message_is_never_pushed(): void
    {
        $sender = $this->fakePushSender();
        $message = OrderMessage::factory()->forOrder($this->order)->create();

        try {
            DB::transaction(function () use ($message): void {
                OrderMessageSent::dispatch($message);

                throw new RuntimeException('Rolled back');
            });
        } catch (RuntimeException) {
            // Expected.
        }

        $this->app->terminate();
        $this->assertSame([], $sender->sent);
    }

    public function test_only_the_devices_seen_last_get_the_push(): void
    {
        $sender = $this->fakePushSender();
        $deviceIds = $this->tayarDevices(6);
        $neverSeen = UserDevice::factory()->for($this->order->tayar)->create(['last_seen_at' => null]);

        $this->send('client', $this->order->sender, 'Hello')->assertCreated();

        $this->assertSame(array_slice($deviceIds, 0, 5), $sender->deviceIds);
        $this->assertNotContains($neverSeen->id, $sender->deviceIds);
    }

    public function test_an_error_of_one_device_does_not_stop_the_others(): void
    {
        $deviceIds = $this->tayarDevices(4);
        $sender = $this->fakePushSender(onSend: fn (UserDevice $device) => match ($device->id) {
            $deviceIds[0] => throw new InvalidPushTokenException('UNREGISTERED'),
            $deviceIds[1] => throw new RequestException(new Response(new PsrResponse(400, [], '{"error":{"message":"Bad request"}}'))),
            $deviceIds[2] => throw new RequestException(new Response(new PsrResponse(503))),
            default => null,
        });

        $this->send('client', $this->order->sender, 'Private words')->assertCreated();

        $this->assertSame($deviceIds, $sender->deviceIds);
        $this->assertSame(array_slice($deviceIds, 1), $this->order->tayar->devices()->orderBy('id')->pluck('id')->all());
        $this->assertNotLogged('Private words');
    }

    public function test_no_new_send_starts_after_the_time_limit(): void
    {
        $deviceIds = $this->tayarDevices(4);
        $this->freezeSecond();
        $sender = $this->fakePushSender(onSend: fn () => $this->travel(5)->seconds());

        $this->send('client', $this->order->sender, 'Hello')->assertCreated();

        $this->assertSame(array_slice($deviceIds, 0, 2), $sender->deviceIds);
        $this->assertTrue($this->logs->hasWarning('Order message push stopped: out of time'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unreachableHosts(): array
    {
        return [
            'the access token request' => ['oauth2.googleapis.com'],
            'the FCM request' => ['fcm.googleapis.com'],
        ];
    }

    #[DataProvider('unreachableHosts')]
    public function test_a_connection_error_stops_the_other_sends(string $unreachableHost): void
    {
        $this->tayarDevices(3);
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $privateKey);
        $this->app->instance(PushSender::class, new FcmPushSender([
            'type' => 'service_account',
            'project_id' => 'tayari-test',
            'client_email' => 'push@tayari-test.iam.gserviceaccount.com',
            'private_key' => $privateKey,
        ]));
        $attempts = 0;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($unreachableHost, &$attempts) {
            if (parse_url($request->url(), PHP_URL_HOST) === $unreachableHost) {
                $attempts++;

                return Http::failedConnection()($request);
            }

            return Http::response(['access_token' => 'ya29.test-access-token', 'expires_in' => 3599, 'token_type' => 'Bearer']);
        });

        $this->send('client', $this->order->sender, 'Private words')->assertCreated();

        $this->assertSame(1, $attempts);
        $this->assertTrue($this->logs->hasWarning('Order message push not sent'));
        $this->assertNotLogged('Private words');
    }

    public function test_the_preview_never_splits_an_arabic_letter_or_a_joined_emoji(): void
    {
        $sender = $this->fakePushSender();
        $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";
        $vocalised = "\u{0645}\u{064E}";

        $this->saveMessage(str_repeat($vocalised, 99).$family.' tail');
        $this->saveMessage(str_repeat('a', 100).$family);
        $this->app->terminate();

        $this->assertSame(str_repeat($vocalised, 99).$family, $sender->sent[0][2]);
        $this->assertSame(str_repeat('a', 100), $sender->sent[1][2]);
    }
}
