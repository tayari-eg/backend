<?php

namespace Tests\Feature\Api\V1\Client;

use App\Domains\Accounts\Models\BusinessProfile;
use App\Domains\Orders\Enums\OrderMessageSide;
use App\Domains\Orders\Enums\OrderStatus;
use App\Domains\Orders\Events\OrderMessageSent;
use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderMessage;
use App\Domains\Tayars\Models\TayarProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderMessageTest extends TestCase
{
    use RefreshDatabase;

    private TayarProfile $tayar;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tayar = TayarProfile::factory()->approved()->create();
        $this->order = Order::factory()->acceptedBy($this->tayar)->create();
        Sanctum::actingAs($this->order->sender);
    }

    /**
     * @return array{body: string, idempotency_key: string}
     */
    private function payload(string $body = 'Hello', ?string $key = null): array
    {
        return ['body' => $body, 'idempotency_key' => $key ?? (string) Str::uuid()];
    }

    public function test_the_business_sends_a_message_and_lists_the_chat_newest_first(): void
    {
        $fromTayar = OrderMessage::factory()->forOrder($this->order)->byTayar()->create(['body' => 'I am at the door']);

        $id = $this->postJson(route('api.v1.client.orders.messages.store', $this->order), $this->payload("  Coming\ndown  "))
            ->assertCreated()
            ->assertJsonPath('data.side', 'business')
            ->assertJsonPath('data.is_mine', true)
            ->assertJsonPath('data.body', "Coming\ndown")
            ->assertJsonPath('data.read_at', null)
            ->json('data.id');

        $this->assertDatabaseHas('order_messages', ['id' => $id, 'order_id' => $this->order->id, 'sender_id' => $this->order->sender_id, 'sender_side' => 'business']);

        $response = $this->getJson(route('api.v1.client.orders.messages.index', $this->order))
            ->assertOk()
            ->assertJsonPath('data.*.id', [$id, $fromTayar->id])
            ->assertJsonPath('data.1.side', 'tayar')
            ->assertJsonPath('data.1.is_mine', false)
            ->assertJsonPath('meta.can_send', true)
            ->assertJsonPath('meta.unread_count', 1)
            ->assertJsonPath('meta.last_read_message_id', null)
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.next_cursor', null)
            ->assertJsonMissingPath('meta.has_more');

        $this->assertSame(['id', 'side', 'is_mine', 'body', 'read_at', 'created_at'], array_keys($response->json('data.0')));
        $this->assertNull($fromTayar->refresh()->read_at);
    }

    public function test_the_side_never_comes_from_the_request_body(): void
    {
        $this->postJson(route('api.v1.client.orders.messages.store', $this->order), [...$this->payload(), 'side' => 'tayar', 'sender_side' => 'tayar', 'sender_id' => $this->tayar->user_id])
            ->assertCreated()
            ->assertJsonPath('data.side', 'business');

        $this->assertSame($this->order->sender_id, OrderMessage::query()->sole()->sender_id);
    }

    public function test_the_default_list_pages_by_cursor(): void
    {
        $ids = OrderMessage::factory()->forOrder($this->order)->count(3)->create()->modelKeys();

        $first = $this->getJson(route('api.v1.client.orders.messages.index', [$this->order, 'per_page' => 2]))
            ->assertOk()
            ->assertJsonPath('data.*.id', [$ids[2], $ids[1]]);

        $this->getJson(route('api.v1.client.orders.messages.index', [$this->order, 'per_page' => 2, 'cursor' => $first->json('meta.next_cursor')]))
            ->assertOk()
            ->assertJsonPath('data.*.id', [$ids[0]])
            ->assertJsonPath('meta.next_cursor', null);
    }

    public function test_after_id_returns_only_newer_messages_oldest_first_with_has_more(): void
    {
        config(['tayari.pagination.max_per_page' => 2]);
        $ids = OrderMessage::factory()->forOrder($this->order)->count(4)->create()->modelKeys();
        OrderMessage::factory()->create();
        $poll = fn (int $afterId) => $this->getJson(route('api.v1.client.orders.messages.index', [$this->order, 'after_id' => $afterId]))->assertOk();

        $poll(0)->assertJsonPath('data.*.id', [$ids[0], $ids[1]])->assertJsonPath('meta.has_more', true)->assertJsonPath('meta.can_send', true);
        $poll($ids[0])->assertJsonPath('data.*.id', [$ids[1], $ids[2]])->assertJsonPath('meta.has_more', true);
        $poll($ids[1])->assertJsonPath('data.*.id', [$ids[2], $ids[3]])->assertJsonPath('meta.has_more', false);
        $poll($ids[3])->assertJsonPath('data', [])->assertJsonPath('meta.has_more', false);
    }

    public function test_polling_from_the_last_received_id_returns_the_message_the_other_side_wrote_just_before_mine(): void
    {
        $received = OrderMessage::factory()->forOrder($this->order)->byTayar()->create();
        $theirs = OrderMessage::factory()->forOrder($this->order)->byTayar()->create();
        $mineId = $this->postJson(route('api.v1.client.orders.messages.store', $this->order), $this->payload())->assertCreated()->json('data.id');

        $this->getJson(route('api.v1.client.orders.messages.index', [$this->order, 'after_id' => $received->id]))
            ->assertOk()
            ->assertJsonPath('data.*.id', [$theirs->id, $mineId])
            ->assertJsonPath('data.*.is_mine', [false, true]);
    }

    public function test_a_chat_that_was_empty_when_opened_is_polled_from_zero(): void
    {
        $poll = fn () => $this->getJson(route('api.v1.client.orders.messages.index', [$this->order, 'after_id' => 0]))->assertOk();

        $this->getJson(route('api.v1.client.orders.messages.index', $this->order))->assertOk()->assertJsonPath('data', []);
        $poll()->assertJsonPath('data', [])->assertJsonPath('meta.has_more', false);

        $first = OrderMessage::factory()->forOrder($this->order)->byTayar()->create();
        $poll()->assertJsonPath('data.*.id', [$first->id])->assertJsonPath('meta.unread_count', 1);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function brokenCursors(): array
    {
        $encode = fn (mixed $value): string => rtrim(strtr(base64_encode((string) json_encode($value)), '+/', '-_'), '=');

        return [
            'not a cursor' => ['abc'],
            'without an id' => [$encode(['created_at' => '2026-12-30', '_pointsToNextItems' => true])],
            'a text id' => [$encode(['id' => 'abc', '_pointsToNextItems' => true])],
            'a list as id' => [$encode(['id' => [1], '_pointsToNextItems' => true])],
            'an empty id' => [$encode(['id' => null, '_pointsToNextItems' => true])],
            'without a direction' => [$encode(['id' => 5])],
        ];
    }

    #[DataProvider('brokenCursors')]
    public function test_a_broken_cursor_is_a_422_on_every_chat_list(string $cursor): void
    {
        OrderMessage::factory()->forOrder($this->order)->create();
        $users = ['client' => $this->order->sender, 'tayar' => User::query()->findOrFail($this->tayar->user_id), 'admin' => $this->createStaffUser()];

        foreach ($users as $side => $user) {
            Sanctum::actingAs($user);

            $this->getJson(route("api.v1.{$side}.orders.messages.index", [$this->order, 'cursor' => $cursor]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors('cursor');
        }
    }

    public function test_the_list_input_is_validated(): void
    {
        $list = fn (array $query) => $this->getJson(route('api.v1.client.orders.messages.index', [$this->order, ...$query]));

        $list(['after_id' => 1, 'cursor' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors('after_id');
        $list(['after_id' => -1])->assertUnprocessable()->assertJsonValidationErrors('after_id');
        $list(['per_page' => 101])->assertUnprocessable()->assertJsonValidationErrors('per_page');
    }

    public function test_reading_marks_only_the_other_sides_messages_up_to_that_id(): void
    {
        [$first, $second, $third] = OrderMessage::factory()->forOrder($this->order)->byTayar()->count(3)->create();
        $mine = OrderMessage::factory()->forOrder($this->order)->create();
        $read = fn (int $id) => $this->postJson(route('api.v1.client.orders.messages.read', $this->order), ['last_message_id' => $id]);

        $this->freezeSecond();
        $readAt = now();
        $read($second->id)->assertOk()->assertExactJson(['data' => ['unread_count' => 1]]);
        $this->travel(1)->minutes();
        $read($second->id)->assertOk()->assertJsonPath('data.unread_count', 1);

        $this->assertTrue($first->refresh()->read_at->equalTo($readAt));
        $this->assertTrue($second->refresh()->read_at->equalTo($readAt));
        $this->assertNull($third->refresh()->read_at);

        $this->order->forceFill(['status' => OrderStatus::Delivered])->save();
        $read($mine->id)->assertOk()->assertJsonPath('data.unread_count', 0);
        $this->assertNull($mine->refresh()->read_at);
    }

    public function test_marking_as_read_locks_the_order_first_like_sending_does(): void
    {
        $message = OrderMessage::factory()->forOrder($this->order)->byTayar()->create();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->postJson(route('api.v1.client.orders.messages.read', $this->order), ['last_message_id' => $message->id])->assertOk();

        $lock = array_find_key($queries, fn (string $sql): bool => str_contains($sql, 'from `orders`') && str_contains($sql, 'for update'));
        $update = array_find_key($queries, fn (string $sql): bool => str_starts_with($sql, 'update `order_messages`'));
        $this->assertNotNull($lock);
        $this->assertGreaterThan($lock, $update);
    }

    public function test_the_last_read_message_must_belong_to_this_order(): void
    {
        $elsewhere = OrderMessage::factory()->create();

        $this->postJson(route('api.v1.client.orders.messages.read', $this->order), ['last_message_id' => $elsewhere->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('last_message_id');
        $this->postJson(route('api.v1.client.orders.messages.read', $this->order), [])->assertUnprocessable()->assertJsonValidationErrors('last_message_id');
        $this->assertNull($elsewhere->refresh()->read_at);
    }

    public function test_last_read_message_id_is_my_newest_message_the_other_side_read(): void
    {
        $messages = OrderMessage::factory()->forOrder($this->order)->count(3)->create();
        OrderMessage::factory()->forOrder($this->order)->byTayar()->read()->create();
        OrderMessage::query()->whereKey([$messages[0]->id, $messages[1]->id])->update(['read_at' => now()]);

        foreach ([[], ['after_id' => $messages[2]->id]] as $query) {
            $this->getJson(route('api.v1.client.orders.messages.index', [$this->order, ...$query]))
                ->assertOk()
                ->assertJsonPath('meta.last_read_message_id', $messages[1]->id);
        }
    }

    /**
     * @return array<string, array{OrderStatus, bool, ?string}>
     */
    public static function statuses(): array
    {
        return [
            'looking for a tayar' => [OrderStatus::LookingForTayar, false, 'orders.chat_not_open'],
            'accepted' => [OrderStatus::Pending, true, null],
            'picked up' => [OrderStatus::PickedUp, true, null],
            'on the way' => [OrderStatus::Ongoing, true, null],
            'delivered' => [OrderStatus::Delivered, true, 'orders.chat_closed'],
            'not delivered' => [OrderStatus::NotDelivered, true, 'orders.chat_closed'],
            'cancelled before a tayar accepted' => [OrderStatus::Cancelled, false, 'orders.chat_closed'],
            'cancelled after a tayar accepted' => [OrderStatus::Cancelled, true, 'orders.chat_closed'],
        ];
    }

    #[DataProvider('statuses')]
    public function test_writing_follows_the_order_status_and_reading_always_works(OrderStatus $status, bool $hasTayar, ?string $problem): void
    {
        $this->order->forceFill(['status' => $status, 'tayar_id' => $hasTayar ? $this->tayar->user_id : null])->save();
        $isOpen = $problem === null;

        $response = $this->postJson(route('api.v1.client.orders.messages.store', $this->order), $this->payload());

        if ($isOpen) {
            $response->assertCreated();
        } else {
            $response->assertUnprocessable()->assertJsonPath('errors.status.0', __($problem));
        }

        $this->assertDatabaseCount('order_messages', $isOpen ? 1 : 0);
        $this->getJson(route('api.v1.client.orders.messages.index', $this->order))->assertOk()->assertJsonPath('meta.can_send', $isOpen);
        $this->getJson(route('api.v1.client.orders.show', $this->order))->assertOk()->assertJsonPath('data.can_chat', $isOpen);
    }

    public function test_the_message_is_validated(): void
    {
        $send = fn (array $payload) => $this->postJson(route('api.v1.client.orders.messages.store', $this->order), $payload);

        $send([])->assertUnprocessable()->assertJsonValidationErrors(['body', 'idempotency_key']);
        $send($this->payload("  \n "))->assertUnprocessable()->assertJsonValidationErrors('body');
        $send($this->payload(str_repeat('ا', 1001)))->assertUnprocessable()->assertJsonValidationErrors('body');
        $send([...$this->payload(), 'body' => ['a']])->assertUnprocessable()->assertJsonValidationErrors('body');
        $send($this->payload(key: 'not-a-uuid'))->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->assertDatabaseCount('order_messages', 0);

        $send($this->payload(' '.str_repeat('ا', 1000).' '))->assertCreated();
    }

    public function test_a_retry_returns_the_original_message_even_after_the_chat_closed_and_notifies_once(): void
    {
        Event::fake([OrderMessageSent::class]);
        $payload = $this->payload('First');
        $id = $this->postJson(route('api.v1.client.orders.messages.store', $this->order), $payload)->assertCreated()->json('data.id');

        $this->postJson(route('api.v1.client.orders.messages.store', $this->order), ['body' => 'Changed', 'idempotency_key' => strtoupper($payload['idempotency_key'])])
            ->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.body', 'First');

        $this->order->forceFill(['status' => OrderStatus::Delivered])->save();
        $this->postJson(route('api.v1.client.orders.messages.store', $this->order), $payload)->assertOk()->assertJsonPath('data.id', $id);

        $this->assertDatabaseCount('order_messages', 1);
        Event::assertDispatchedTimes(OrderMessageSent::class, 1);
    }

    public function test_the_key_is_saved_in_lowercase_so_a_retry_matches_on_any_database(): void
    {
        $key = 'ABCDEF00-0000-4000-8000-00000000ABCD';

        $this->postJson(route('api.v1.client.orders.messages.store', $this->order), $this->payload(key: $key))->assertCreated();

        $this->assertSame(strtolower($key), OrderMessage::query()->sole()->idempotency_key);
    }

    public function test_the_same_key_on_another_order_is_refused(): void
    {
        $payload = $this->payload();
        $other = Order::factory()->forSender($this->order->sender)->acceptedBy($this->tayar)->create();
        $this->postJson(route('api.v1.client.orders.messages.store', $this->order), $payload)->assertCreated();

        $this->postJson(route('api.v1.client.orders.messages.store', $other), $payload)
            ->assertUnprocessable()
            ->assertJsonPath('errors.idempotency_key.0', __('orders.message_key_used'));
        $this->assertDatabaseCount('order_messages', 1);
    }

    public function test_sending_is_limited_per_user_and_polling_does_not_count(): void
    {
        config(['tayari.chat.messages_per_minute' => 2]);

        foreach (range(1, 4) as $ignored) {
            $this->getJson(route('api.v1.client.orders.messages.index', [$this->order, 'after_id' => 0]))->assertOk();
        }

        $this->postJson(route('api.v1.client.orders.messages.store', $this->order), $this->payload())->assertCreated();
        $this->postJson(route('api.v1.client.orders.messages.store', $this->order), $this->payload())->assertCreated();
        $this->postJson(route('api.v1.client.orders.messages.store', $this->order), $this->payload())->assertTooManyRequests();
        $this->getJson(route('api.v1.client.orders.messages.index', [$this->order, 'after_id' => 0]))->assertOk()->assertJsonCount(2, 'data');

        Sanctum::actingAs(User::query()->findOrFail($this->tayar->user_id));
        $this->postJson(route('api.v1.tayar.orders.messages.store', $this->order), $this->payload())->assertCreated();
    }

    public function test_another_business_and_the_orders_own_tayar_cannot_use_the_client_routes(): void
    {
        $message = OrderMessage::factory()->forOrder($this->order)->create();

        foreach ([BusinessProfile::factory()->approved()->create()->user_id, $this->tayar->user_id] as $userId) {
            Sanctum::actingAs(User::query()->findOrFail($userId));

            $this->getJson(route('api.v1.client.orders.messages.index', $this->order))->assertForbidden();
            $this->postJson(route('api.v1.client.orders.messages.store', $this->order), $this->payload())->assertForbidden();
            $this->postJson(route('api.v1.client.orders.messages.read', $this->order), ['last_message_id' => $message->id])->assertForbidden();
        }

        $this->assertDatabaseCount('order_messages', 1);
    }

    public function test_guests_and_staff_cannot_use_the_client_routes(): void
    {
        Sanctum::actingAs($this->createStaffUser());
        $this->getJson(route('api.v1.client.orders.messages.index', $this->order))->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->getJson(route('api.v1.client.orders.messages.index', $this->order))->assertUnauthorized();
    }

    public function test_orders_show_the_unread_count_of_my_side_without_a_query_per_order(): void
    {
        OrderMessage::factory()->forOrder($this->order)->byTayar()->count(2)->create();
        OrderMessage::factory()->forOrder($this->order)->byTayar()->read()->create();
        OrderMessage::factory()->forOrder($this->order)->create();

        $this->getJson(route('api.v1.client.orders.show', $this->order))->assertOk()->assertJsonPath('data.unread_messages_count', 2);

        $list = fn () => $this->getJson(route('api.v1.client.orders.index'))->assertOk();
        $list()->assertJsonPath('data.0.unread_messages_count', 2)->assertJsonPath('data.0.can_chat', true);
        $queriesForOne = $this->countQueries($list);

        Order::factory()->forSender($this->order->sender)->acceptedBy($this->tayar)->count(3)->create()
            ->each(fn (Order $order) => OrderMessage::factory()->forOrder($order)->byTayar()->create());

        $this->assertSame($queriesForOne, $this->countQueries($list));
        $list()->assertJsonPath('data.*.unread_messages_count', [1, 1, 1, 2]);
    }

    public function test_the_side_enum_points_at_the_other_party(): void
    {
        $this->assertSame(OrderMessageSide::Tayar, OrderMessageSide::Business->other());
        $this->assertSame(OrderMessageSide::Business, OrderMessageSide::Tayar->other());
    }
}
