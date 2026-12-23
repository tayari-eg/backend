<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Domains\Accounts\Enums\StaffRole;
use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderReason;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderReasonManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Accept-Language', 'en');

        $this->staff = $this->createStaffUser(StaffRole::Admin);
        Sanctum::actingAs($this->staff);
    }

    public function test_reasons_are_listed_by_type_and_filtered(): void
    {
        $notDelivered = OrderReason::factory()->create(['type' => 'not_delivered', 'name' => ['ar' => 'رفض', 'en' => 'Refused']]);
        $cancel = OrderReason::factory()->create(['type' => 'cancel', 'is_active' => false]);
        Order::factory()->cancelled()->create(['cancel_reason_id' => $cancel->id]);

        $this->getJson(route('api.v1.admin.order-reasons.index'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $cancel->id)
            ->assertJsonPath('data.0.orders_count', 1)
            ->assertJsonPath('data.1.orders_count', 0)
            ->assertJsonPath('meta.total', 2);

        foreach ([['type' => 'not_delivered'], ['is_active' => 'true'], ['search' => 'REFUS']] as $query) {
            $this->getJson(route('api.v1.admin.order-reasons.index', $query))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $notDelivered->id);
        }

        $this->getJson(route('api.v1.admin.order-reasons.show', $cancel))->assertOk()->assertJsonPath('data.type', 'cancel');
    }

    public function test_a_reason_is_created_at_the_end_of_its_type_with_a_name_unique_in_the_type(): void
    {
        OrderReason::factory()->create(['type' => 'cancel', 'sort_order' => 4, 'name' => ['ar' => 'آخر', 'en' => 'Other']]);

        $id = $this->postJson(route('api.v1.admin.order-reasons.store'), ['type' => 'not_delivered', 'name' => ['ar' => 'آخر', 'en' => 'Other']])
            ->assertCreated()
            ->assertJsonPath('data.sort_order', 1)
            ->assertJsonPath('data.is_active', true)
            ->json('data.id');

        $this->postJson(route('api.v1.admin.order-reasons.store'), ['type' => 'cancel', 'name' => ['ar' => 'جديد', 'en' => 'other']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name.en');
        $this->postJson(route('api.v1.admin.order-reasons.store'), ['type' => 'late', 'name' => ['ar' => 'جديد', 'en' => 'New']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('type');

        // Its own name, and the same name in the other type, are both fine.
        $this->patchJson(route('api.v1.admin.order-reasons.update', $id), ['name' => ['ar' => 'آخر', 'en' => 'Other'], 'sort_order' => 7, 'type' => 'cancel'])
            ->assertOk()
            ->assertJsonPath('data.sort_order', 7)
            ->assertJsonPath('data.type', 'not_delivered');
    }

    public function test_deactivate_hides_a_reason_from_the_apps_and_activate_shows_it(): void
    {
        $reason = OrderReason::factory()->create(['type' => 'cancel']);

        $this->postJson(route('api.v1.admin.order-reasons.deactivate', $reason))->assertOk()->assertJsonPath('data.is_active', false);
        $this->getJson(route('api.v1.public.order-reasons.index', ['type' => 'cancel']))->assertOk()->assertJsonCount(0, 'data');
        $this->postJson(route('api.v1.admin.order-reasons.activate', $reason))->assertOk()->assertJsonPath('data.is_active', true);
    }

    public function test_an_unused_reason_is_deleted_and_a_used_one_is_not_even_by_a_deleted_order(): void
    {
        $unused = OrderReason::factory()->create();
        $used = OrderReason::factory()->create();
        Order::factory()->cancelled()->create(['cancel_reason_id' => $used->id])->delete();

        $this->deleteJson(route('api.v1.admin.order-reasons.destroy', $unused))->assertNoContent();
        $this->deleteJson(route('api.v1.admin.order-reasons.destroy', $used))
            ->assertUnprocessable()
            ->assertJsonPath('errors.order_reason.0', __('admin.order_reason_in_use'));

        $this->assertModelMissing($unused);
        $this->assertModelExists($used);
    }

    public function test_a_reason_used_as_a_not_delivered_reason_is_kept(): void
    {
        $reason = OrderReason::factory()->notDelivered()->create();
        Order::factory()->create(['not_delivered_reason_id' => $reason->id]);

        $this->deleteJson(route('api.v1.admin.order-reasons.destroy', $reason))
            ->assertUnprocessable()
            ->assertJsonPath('errors.order_reason.0', __('admin.order_reason_in_use'));

        $this->assertModelExists($reason);
    }
}
