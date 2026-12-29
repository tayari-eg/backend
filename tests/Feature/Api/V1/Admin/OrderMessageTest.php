<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Domains\Accounts\Enums\StaffRole;
use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderMessage;
use App\Domains\Tayars\Models\TayarProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderMessageTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->order = Order::factory()->acceptedBy(TayarProfile::factory()->approved()->create())->create();
    }

    public function test_every_staff_role_reads_a_chat_with_the_senders_names_and_changes_nothing(): void
    {
        $fromBusiness = OrderMessage::factory()->forOrder($this->order)->create();
        $fromTayar = OrderMessage::factory()->forOrder($this->order)->byTayar()->create();

        foreach (StaffRole::cases() as $role) {
            Sanctum::actingAs($this->createStaffUser($role));

            $response = $this->getJson(route('api.v1.admin.orders.messages.index', $this->order))
                ->assertOk()
                ->assertJsonPath('data.*.id', [$fromTayar->id, $fromBusiness->id])
                ->assertJsonPath('data.*.sender_name', [$this->order->tayar->name, $this->order->sender->businessProfile->business_name])
                ->assertJsonMissingPath('meta.can_send')
                ->assertJsonMissingPath('meta.unread_count')
                ->assertJsonMissingPath('meta.last_read_message_id');

            $this->assertSame(['id', 'side', 'sender_name', 'body', 'read_at', 'created_at'], array_keys($response->json('data.0')));
        }

        $this->getJson(route('api.v1.admin.orders.messages.index', [$this->order, 'after_id' => $fromBusiness->id]))
            ->assertOk()
            ->assertJsonPath('data.*.id', [$fromTayar->id])
            ->assertJsonPath('meta', ['has_more' => false]);

        $this->assertSame(0, OrderMessage::query()->whereNotNull('read_at')->count());
    }

    public function test_the_list_runs_the_same_queries_for_any_number_of_messages(): void
    {
        Sanctum::actingAs($this->createStaffUser());
        OrderMessage::factory()->forOrder($this->order)->create();
        OrderMessage::factory()->forOrder($this->order)->byTayar()->create();
        $list = fn () => $this->getJson(route('api.v1.admin.orders.messages.index', $this->order))->assertOk();
        $list();
        $queries = $this->countQueries($list);

        OrderMessage::factory()->forOrder($this->order)->count(5)->create();

        $this->assertSame($queries, $this->countQueries($list));
    }

    public function test_staff_cannot_write_and_customers_cannot_use_the_staff_route(): void
    {
        Sanctum::actingAs($this->createStaffUser(StaffRole::SuperAdmin));
        $this->postJson(route('api.v1.admin.orders.messages.index', $this->order), ['body' => 'Hi'])->assertMethodNotAllowed();
        $this->postJson(route('api.v1.client.orders.messages.store', $this->order), ['body' => 'Hi'])->assertForbidden();

        Sanctum::actingAs(User::query()->findOrFail($this->order->sender_id));
        $this->getJson(route('api.v1.admin.orders.messages.index', $this->order))->assertForbidden();
    }
}
