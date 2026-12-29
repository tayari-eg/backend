<?php

namespace Tests\Feature\Domains\Orders;

use App\Domains\Orders\Actions\SendOrderMessageAction;
use App\Domains\Orders\Enums\OrderMessageSide;
use App\Domains\Orders\Enums\OrderStatus;
use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderMessage;
use App\Domains\Tayars\Models\TayarProfile;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;
use SensitiveParameter;
use Tests\TestCase;

class SendOrderMessageActionTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->order = Order::factory()->acceptedBy(TayarProfile::factory()->approved()->create())->create();
    }

    private function send(string $key, #[SensitiveParameter] string $body = 'Hello'): OrderMessage
    {
        return app(SendOrderMessageAction::class)->handle($this->order, $this->order->sender, OrderMessageSide::Business, $body, $key);
    }

    public function test_the_order_is_locked_before_the_insert(): void
    {
        $this->order->load('sender');
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->send((string) Str::uuid());

        $lock = array_find_key($queries, fn (string $sql): bool => str_contains($sql, 'orders') && str_contains($sql, 'for update'));
        $insert = array_find_key($queries, fn (string $sql): bool => str_starts_with($sql, 'insert into `order_messages`'));
        $this->assertSame(0, $lock);
        $this->assertGreaterThan($lock, $insert);
    }

    public function test_the_status_and_the_tayar_are_checked_on_the_locked_row_not_the_callers_copy(): void
    {
        $this->order->sender;
        Order::query()->whereKey($this->order->id)->update(['status' => OrderStatus::Cancelled]);
        $this->assertSame(OrderStatus::Pending, $this->order->status);

        try {
            $this->send((string) Str::uuid());
            $this->fail('A closed chat accepted a message.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }

        $tayar = $this->order->tayar;
        Order::query()->whereKey($this->order->id)->update(['status' => OrderStatus::Pending, 'tayar_id' => TayarProfile::factory()->approved()->create()->user_id]);

        $this->expectException(AuthorizationException::class);
        app(SendOrderMessageAction::class)->handle($this->order, $tayar, OrderMessageSide::Tayar, 'Hello', (string) Str::uuid());
    }

    /**
     * Saves a rival message with this key after the key check and before the insert, and keeps it when the send rolls
     * back, as a message committed by another request would be.
     */
    private function raceWith(Order $order, string $key): void
    {
        $insertRival = fn () => DB::table('order_messages')->insert([
            'order_id' => $order->id, 'sender_id' => $order->sender_id, 'sender_side' => 'business', 'body' => 'Rival', 'idempotency_key' => $key,
        ]);

        OrderMessage::creating($insertRival);
        Event::listen(TransactionRolledBack::class, $insertRival);
    }

    public function test_the_same_key_racing_on_another_order_is_refused(): void
    {
        $key = (string) Str::uuid();
        $this->raceWith(Order::factory()->forSender($this->order->sender)->acceptedBy(TayarProfile::factory()->approved()->create())->create(), $key);

        try {
            $this->send($key);
            $this->fail('The key was accepted on two orders.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('idempotency_key', $exception->errors());
        }

        $this->assertDatabaseCount('order_messages', 1);
    }

    public function test_the_same_key_racing_on_the_same_order_returns_the_rivals_message(): void
    {
        $key = (string) Str::uuid();
        $this->raceWith($this->order, $key);

        $message = $this->send($key);

        $this->assertSame('Rival', $message->body);
        $this->assertFalse($message->wasRecentlyCreated);
        $this->assertDatabaseCount('order_messages', 1);
    }

    private function assertTextFreeError(string $expectedCodes): void
    {
        try {
            $this->send((string) Str::uuid(), 'Private words');
            $this->fail('The insert did not fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame("The order message could not be saved ({$expectedCodes}).", $exception->getMessage());
            $this->assertStringNotContainsString('Private words', (string) $exception);
            $this->assertNull($exception->getPrevious());
        }
    }

    public function test_a_failed_insert_carries_the_codes_but_no_message_text(): void
    {
        OrderMessage::creating(fn (OrderMessage $message) => $message->forceFill(['idempotency_key' => str_repeat('x', 50)]));

        $this->assertTextFreeError('SQLSTATE 22001, driver code 1406');
    }

    public function test_a_deadlock_carries_the_codes_but_no_message_text(): void
    {
        // The test's own transaction is the outer one, so Laravel wraps the error in a DeadlockException.
        OrderMessage::creating(function (OrderMessage $message): void {
            $driverException = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
            $driverException->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];

            throw new QueryException('mysql', 'insert into `order_messages` (`body`) values (?)', [$message->body], $driverException);
        });

        $this->assertTextFreeError('SQLSTATE 40001, driver code 1213');
    }

    public function test_a_plain_pdo_error_carries_no_message_text(): void
    {
        OrderMessage::creating(fn (OrderMessage $message) => throw new PDOException("Server has gone away: {$message->body}"));

        $this->assertTextFreeError('SQLSTATE 0, driver code none');
    }
}
