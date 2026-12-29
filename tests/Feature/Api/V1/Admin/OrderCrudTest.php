<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Domains\Accounts\Enums\Locale;
use App\Domains\Accounts\Enums\StaffRole;
use App\Domains\Accounts\Models\BusinessProfile;
use App\Domains\Accounts\Models\UserDevice;
use App\Domains\Catalog\Models\Category;
use App\Domains\Orders\Enums\OfferStatus;
use App\Domains\Orders\Enums\OrderStatus;
use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderOffer;
use App\Domains\Pricing\Models\PricingRule;
use App\Jobs\SendPushToDevice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderCrudTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Accept-Language', 'en');

        config(['tayari.orders.road_distance_multiplier' => '1.00']);
        PricingRule::factory()->create(['mode_id' => $this->zoneMode()->id]);
        $this->category = Category::factory()->childOf(Category::factory()->create())->create();
        $this->staff = $this->createStaffUser(StaffRole::Admin);
        Sanctum::actingAs($this->staff);
    }

    /**
     * A 4 km zone trip priced at 40.00, for an approved business.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'sender_id' => fn (): int => BusinessProfile::factory()->approved()->create()->user_id,
            'idempotency_key' => (string) Str::uuid(),
            'category_id' => $this->category->id,
            'pickup_address' => '10 Example St',
            'pickup_lat' => 30.0,
            'pickup_lng' => 31.2,
            'dropoff_address' => '20 Example St',
            'dropoff_lat' => 30.0359729,
            'dropoff_lng' => 31.2,
            'receiver_name' => 'Mona',
            'receiver_phone' => '01012345678',
            'goods_value' => 250,
            'shipping_paid_by' => 'receiver',
            'shipping_fee' => '40.00',
            ...$overrides,
        ];
    }

    private function createdOrder(): Order
    {
        $payload = $this->payload();
        $payload['sender_id'] = $payload['sender_id']();

        return Order::query()->findOrFail($this->postJson(route('api.v1.admin.orders.store'), $payload)->assertCreated()->json('data.id'));
    }

    public function test_staff_estimate_a_price_without_saving(): void
    {
        $this->postJson(route('api.v1.admin.orders.estimate'), $this->payload(['sender_id' => null]))
            ->assertOk()
            ->assertJsonPath('data.shipping_fee', '40.00');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_staff_create_an_order_for_a_business_and_the_nearest_tayar_gets_an_offer(): void
    {
        $tayar = $this->onlineTayar(30.0, 31.2);
        $sender = BusinessProfile::factory()->approved()->create()->user;
        $payload = $this->payload(['sender_id' => $sender->id]);

        $id = $this->postJson(route('api.v1.admin.orders.store'), $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'looking_for_tayar')
            ->assertJsonPath('data.sender.id', $sender->id)
            ->assertJsonPath('data.status_history.0.changed_by.id', $this->staff->id)
            ->json('data.id');

        $this->assertDatabaseHas('order_offers', ['order_id' => $id, 'tayar_id' => $tayar->user_id, 'status' => 'offered']);

        $this->postJson(route('api.v1.admin.orders.store'), $payload)->assertOk()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_the_sender_must_be_an_active_approved_business(): void
    {
        $approved = BusinessProfile::factory()->approved()->create()->user;
        $approved->forceFill(['status' => 'blocked'])->save();
        $senders = [
            [User::factory()->create()->id, 'admin.sender_not_found'],
            [$this->staff->id, 'admin.sender_not_found'],
            [$approved->id, 'admin.sender_not_found'],
            [BusinessProfile::factory()->create()->user_id, 'admin.sender_not_approved'],
        ];

        foreach ($senders as [$senderId, $message]) {
            $this->postJson(route('api.v1.admin.orders.store'), $this->payload(['sender_id' => $senderId]))
                ->assertUnprocessable()
                ->assertJsonPath('errors.sender_id.0', __($message));
        }

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_an_edit_withdraws_the_open_offers_and_starts_the_search_again(): void
    {
        $this->onlineTayar(30.0, 31.2);
        $order = $this->createdOrder();
        $firstOffer = OrderOffer::query()->sole();
        $this->travel(5)->minutes();
        // Back online with a fresh offer window: only the open offer matters here.
        $firstOffer->forceFill(['expires_at' => now()->addMinute()])->save();

        $this->patchJson(route('api.v1.admin.orders.update', $order), ['receiver_name' => 'Sara', 'goods_value' => '300.50'])
            ->assertOk()
            ->assertJsonPath('data.receiver.name', 'Sara')
            ->assertJsonPath('data.amount_to_collect', '340.50')
            ->assertJsonPath('data.status_history.1.note', 'Edited: receiver_name, goods_value')
            ->assertJsonPath('data.status_history.1.changed_by.id', $this->staff->id);

        $this->assertSame(OfferStatus::Withdrawn, $firstOffer->refresh()->status);
        $this->assertDatabaseHas('order_offers', ['order_id' => $order->id, 'round' => 2, 'status' => 'offered']);
        $this->assertTrue($order->refresh()->price_accepted_at->isSameSecond(now()));
    }

    public function test_a_new_route_needs_the_new_price(): void
    {
        $order = $this->createdOrder();
        // 8 km instead of 4.
        $route = ['dropoff_lat' => 30.0719458, 'dropoff_lng' => 31.2];

        $this->patchJson(route('api.v1.admin.orders.update', $order), ['dropoff_lat' => 30.0719458])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['dropoff_lng', 'shipping_fee']);
        $this->patchJson(route('api.v1.admin.orders.update', $order), [...$route, 'shipping_fee' => '40.00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('shipping_fee');
        $this->assertSame('30.0359729', $order->refresh()->dropoff_lat);

        $this->patchJson(route('api.v1.admin.orders.update', $order), [...$route, 'shipping_fee' => '60.00'])
            ->assertOk()
            ->assertJsonPath('data.fee.distance_km', '8.00')
            ->assertJsonPath('data.amount_to_collect', '310.00');
    }

    public function test_sending_the_same_values_changes_nothing(): void
    {
        $this->onlineTayar(30.0, 31.2);
        $order = $this->createdOrder();

        $this->patchJson(route('api.v1.admin.orders.update', $order), ['receiver_name' => 'Mona', 'pickup_lat' => 30.0, 'pickup_lng' => 31.2, 'shipping_fee' => '40.00'])->assertOk();

        $this->assertSame(OfferStatus::Offered, OrderOffer::query()->sole()->status);
        $this->assertDatabaseCount('order_status_histories', 1);
    }

    public function test_an_accepted_or_ended_order_is_not_edited(): void
    {
        $accepted = Order::factory()->acceptedBy($this->onlineTayar(30.0, 31.2))->create();
        $cancelled = Order::factory()->cancelled()->create();

        foreach ([$accepted, $cancelled] as $order) {
            $this->patchJson(route('api.v1.admin.orders.update', $order), ['receiver_name' => 'Sara'])
                ->assertUnprocessable()
                ->assertJsonPath('errors.status.0', __('orders.cannot_edit'));
            $this->assertNotSame('Sara', $order->refresh()->receiver_name);
        }
    }

    public function test_an_order_no_tayar_accepted_is_deleted_and_an_accepted_one_is_not(): void
    {
        $this->onlineTayar(30.0, 31.2);
        $searching = $this->createdOrder();
        $cancelled = Order::factory()->cancelled()->create();
        $accepted = Order::factory()->acceptedBy($this->onlineTayar(30.0, 31.2))->create();

        $this->deleteJson(route('api.v1.admin.orders.destroy', $searching))->assertNoContent();
        $this->deleteJson(route('api.v1.admin.orders.destroy', $cancelled))->assertNoContent();
        $this->deleteJson(route('api.v1.admin.orders.destroy', $accepted))
            ->assertUnprocessable()
            ->assertJsonPath('errors.order.0', __('orders.cannot_delete'));

        $this->assertSoftDeleted($searching);
        $this->assertSoftDeleted($cancelled);
        $this->assertNotSoftDeleted($accepted);
        $this->assertSame(OrderStatus::Pending, $accepted->refresh()->status);
        $this->assertDatabaseMissing('order_offers', ['order_id' => $searching->id, 'status' => 'offered']);
        $this->assertDatabaseHas('order_status_histories', ['order_id' => $searching->id, 'changed_by' => $this->staff->id, 'note' => 'Deleted']);
        $this->getJson(route('api.v1.admin.orders.show', $searching))->assertNotFound();
    }

    public function test_the_business_hears_the_old_and_new_price_in_its_language_only_when_the_price_changed(): void
    {
        Queue::fake([SendPushToDevice::class]);
        $order = $this->createdOrder();

        foreach (['en' => Locale::En, 'ar' => Locale::Ar] as $language => $locale) {
            $order->sender->update(['locale' => $locale]);
            UserDevice::query()->delete();
            UserDevice::factory()->for($order->sender)->create();
            [$old, $new, $lat] = $language === 'en' ? ['40.00', '60.00', 30.0719458] : ['60.00', '40.00', 30.0359729];

            $this->patchJson(route('api.v1.admin.orders.update', $order), ['receiver_name' => "Sara {$language}", 'goods_value' => $language === 'en' ? 300 : 310])->assertOk();
            Queue::assertPushedTimes(SendPushToDevice::class, $language === 'en' ? 0 : 1);

            $this->patchJson(route('api.v1.admin.orders.update', $order), ['dropoff_lat' => $lat, 'dropoff_lng' => 31.2, 'shipping_fee' => $new])->assertOk();
            Queue::assertPushedTimes(SendPushToDevice::class, $language === 'en' ? 1 : 2);
            Queue::assertPushed(SendPushToDevice::class, fn (SendPushToDevice $job): bool => $job->userId === $order->sender_id
                && $this->pushDataWithoutNotificationId($job) === ['type' => 'order_price_changed', 'order_id' => (string) $order->id]
                && $job->title === __('push.order_price_changed.title', [], $language)
                && $job->body === __('push.order_price_changed.body', ['code' => $order->code, 'old' => $old, 'new' => $new], $language));
        }
    }

    public function test_an_offer_can_not_be_accepted_after_staff_edit_or_delete_its_order(): void
    {
        $changes = [
            fn (Order $order) => $this->patchJson(route('api.v1.admin.orders.update', $order), ['receiver_name' => 'Sara'])->assertOk(),
            fn (Order $order) => $this->deleteJson(route('api.v1.admin.orders.destroy', $order))->assertNoContent(),
        ];

        foreach ($changes as $change) {
            $tayar = $this->onlineTayar(30.0, 31.2);
            $order = $this->createdOrder();
            $offer = OrderOffer::query()->where('order_id', $order->id)->where('tayar_id', $tayar->user_id)->sole();
            $change($order);

            Sanctum::actingAs(User::query()->findOrFail($tayar->user_id));
            $this->postJson(route('api.v1.tayar.offers.accept', $offer))
                ->assertUnprocessable()
                ->assertJsonPath('errors.offer.0', __('orders.offer_unavailable'));

            $this->assertNull(Order::withTrashed()->findOrFail($order->id)->tayar_id);
            Sanctum::actingAs($this->staff);
        }
    }
}
