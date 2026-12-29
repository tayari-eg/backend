<?php

namespace Tests\Feature\Api\V1\Tayar;

use App\Domains\Accounts\Models\BusinessProfile;
use App\Domains\Orders\Enums\OrderStatus;
use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderMessage;
use App\Domains\Orders\Models\OrderOffer;
use App\Domains\Tayars\Models\TayarProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderMessageTest extends TestCase
{
    use RefreshDatabase;

    private TayarProfile $tayar;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tayar = $this->onlineTayar(30.0450, 31.2360);
        $this->order = Order::factory()->onTheWayWith($this->tayar)->create();
        Sanctum::actingAs(User::query()->findOrFail($this->tayar->user_id));
    }

    /**
     * @return array{body: string, idempotency_key: string}
     */
    private function payload(): array
    {
        return ['body' => 'On my way', 'idempotency_key' => (string) Str::uuid()];
    }

    public function test_the_tayar_sends_lists_and_reads(): void
    {
        $fromBusiness = OrderMessage::factory()->forOrder($this->order)->create();

        $id = $this->postJson(route('api.v1.tayar.orders.messages.store', $this->order), $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.side', 'tayar')
            ->assertJsonPath('data.is_mine', true)
            ->json('data.id');

        $this->getJson(route('api.v1.tayar.orders.messages.index', [$this->order, 'after_id' => 0]))
            ->assertOk()
            ->assertJsonPath('data.*.id', [$fromBusiness->id, $id])
            ->assertJsonPath('data.*.is_mine', [false, true])
            ->assertJsonPath('meta', ['has_more' => false, 'can_send' => true, 'unread_count' => 1, 'last_read_message_id' => null]);

        $this->postJson(route('api.v1.tayar.orders.messages.read', $this->order), ['last_message_id' => $id])->assertOk()->assertJsonPath('data.unread_count', 0);
        $this->assertNotNull($fromBusiness->refresh()->read_at);
        $this->assertNull(OrderMessage::query()->findOrFail($id)->read_at);
    }

    public function test_the_chat_is_read_only_after_the_order_ends(): void
    {
        OrderMessage::factory()->forOrder($this->order)->create();

        foreach (OrderStatus::pastCases() as $status) {
            $this->order->forceFill(['status' => $status])->save();

            $this->postJson(route('api.v1.tayar.orders.messages.store', $this->order), $this->payload())
                ->assertUnprocessable()
                ->assertJsonPath('errors.status.0', __('orders.chat_closed'));
            $this->getJson(route('api.v1.tayar.orders.messages.index', $this->order))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.can_send', false);
            $this->getJson(route('api.v1.tayar.orders.show', $this->order))->assertOk()->assertJsonPath('data.can_chat', false);
        }
    }

    public function test_another_tayar_and_the_business_cannot_use_the_tayar_routes(): void
    {
        $message = OrderMessage::factory()->forOrder($this->order)->create();

        foreach ([$this->onlineTayar(30.0460, 31.2370)->user_id, $this->order->sender_id] as $userId) {
            Sanctum::actingAs(User::query()->findOrFail($userId));

            $this->getJson(route('api.v1.tayar.orders.messages.index', $this->order))->assertForbidden();
            $this->postJson(route('api.v1.tayar.orders.messages.store', $this->order), $this->payload())->assertForbidden();
            $this->postJson(route('api.v1.tayar.orders.messages.read', $this->order), ['last_message_id' => $message->id])->assertForbidden();
        }

        $this->assertNull($message->refresh()->read_at);
    }

    public function test_a_user_who_is_both_a_business_and_a_tayar_gets_the_side_of_the_route(): void
    {
        $user = User::query()->findOrFail($this->tayar->user_id);
        BusinessProfile::factory()->approved()->create(['user_id' => $user->id]);
        $sent = Order::factory()->forSender($user)->acceptedBy(TayarProfile::factory()->approved()->create())->create();

        $this->postJson(route('api.v1.tayar.orders.messages.store', $this->order), $this->payload())->assertCreated()->assertJsonPath('data.side', 'tayar');
        $this->postJson(route('api.v1.client.orders.messages.store', $sent), $this->payload())->assertCreated()->assertJsonPath('data.side', 'business');

        $this->postJson(route('api.v1.client.orders.messages.store', $this->order), $this->payload())->assertForbidden();
        $this->postJson(route('api.v1.tayar.orders.messages.store', $sent), $this->payload())->assertForbidden();
        $this->getJson(route('api.v1.client.orders.messages.index', $this->order))->assertForbidden();
        $this->getJson(route('api.v1.tayar.orders.messages.index', $sent))->assertForbidden();
    }

    public function test_orders_show_the_unread_count_of_my_side_without_a_query_per_order_and_offers_do_not(): void
    {
        OrderMessage::factory()->forOrder($this->order)->count(2)->create();
        OrderMessage::factory()->forOrder($this->order)->byTayar()->create();

        $this->getJson(route('api.v1.tayar.orders.show', $this->order))
            ->assertOk()
            ->assertJsonPath('data.unread_messages_count', 2)
            ->assertJsonPath('data.can_chat', true);

        $list = fn () => $this->getJson(route('api.v1.tayar.orders.index'))->assertOk();
        $list()->assertJsonPath('data.0.unread_messages_count', 2);
        $queriesForOne = $this->countQueries($list);

        Order::factory()->acceptedBy($this->tayar)->count(3)->create()->each(fn (Order $order) => OrderMessage::factory()->forOrder($order)->create());

        $this->assertSame($queriesForOne, $this->countQueries($list));
        $list()->assertJsonPath('data.*.unread_messages_count', [1, 1, 1, 2]);

        OrderOffer::factory()->forTayar($this->tayar)->create();
        $this->getJson(route('api.v1.tayar.offers.index'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.order.unread_messages_count')
            ->assertJsonMissingPath('data.0.order.can_chat');
    }
}
