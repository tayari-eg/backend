<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Domains\Accounts\Enums\StaffRole;
use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderOffer;
use App\Domains\Tayars\Models\TayarProfile;
use App\Domains\Tayars\Models\Vehicle;
use App\Domains\Tayars\Models\VehicleType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TayarCrudTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Accept-Language', 'en');

        Storage::fake('local');
        $this->staff = $this->createStaffUser(StaffRole::Admin);
        Sanctum::actingAs($this->staff);
    }

    /**
     * @return array<string, mixed>
     */
    private function vehiclePayload(): array
    {
        return [
            'vehicle_type_id' => VehicleType::factory()->create(['requires_license' => false])->id,
            'model' => 'City bike',
            'vehicle_photos' => [UploadedFile::fake()->image('bike.jpg')],
        ];
    }

    public function test_staff_create_an_application_for_an_account_once(): void
    {
        $customer = User::factory()->create();
        $payload = fn (): array => [
            ...$this->vehiclePayload(),
            'national_id_number' => '29001011234567',
            'national_id_front' => UploadedFile::fake()->image('front.jpg'),
            'national_id_back' => UploadedFile::fake()->image('back.jpg'),
            'criminal_record' => UploadedFile::fake()->image('record.jpg'),
            'personal_photo' => UploadedFile::fake()->image('me.jpg'),
        ];

        $this->postJson(route('api.v1.admin.users.tayar-profile.store', $customer), $payload())
            ->assertCreated()
            ->assertJsonPath('data.user.id', $customer->id)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.vehicle.model', 'City bike');

        $this->postJson(route('api.v1.admin.users.tayar-profile.store', $customer), [...$payload(), 'national_id_number' => '29001011234568'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.customer.0', __('admin.customer_has_tayar_profile'));
    }

    public function test_staff_edits_keep_an_online_tayar_approved_and_online(): void
    {
        $tayar = $this->onlineTayar(30.0, 31.2);

        $this->patchJson(route('api.v1.admin.tayar-applications.update', $tayar), ['national_id_number' => '29001011234567'])
            ->assertOk()
            ->assertJsonPath('data.national_id_number', '29001011234567');
        $this->patchJson(route('api.v1.admin.tayar-applications.vehicle.update', $tayar), ['plate_number' => 'ABC 123'])
            ->assertOk()
            ->assertJsonPath('data.vehicle.plate_number', 'ABC 123')
            ->assertJsonPath('data.vehicle.status', 'approved');
        $this->postJson(route('api.v1.admin.tayar-applications.documents.store', [$tayar, 'personal_photo']), ['file' => UploadedFile::fake()->image('me.jpg')])->assertOk();
        $this->postJson(route('api.v1.admin.tayar-applications.vehicle.documents.store', [$tayar, 'vehicle_photos']), ['files' => [UploadedFile::fake()->image('bike.jpg')]])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.is_online', true);
    }

    public function test_a_staff_edit_sends_a_rejected_application_to_review_without_waiting(): void
    {
        $rejected = TayarProfile::factory()->rejected()->create();

        $this->patchJson(route('api.v1.admin.tayar-applications.update', $rejected), ['national_id_number' => '29001011234567'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending');
    }

    public function test_a_vehicle_is_deleted_and_another_added_then_approved(): void
    {
        $tayar = $this->onlineTayar(30.0, 31.2);

        $this->postJson(route('api.v1.admin.tayar-applications.vehicle.store', $tayar), $this->vehiclePayload())
            ->assertUnprocessable()
            ->assertJsonPath('errors.vehicle.0', __('admin.tayar_has_vehicle'));

        $this->deleteJson(route('api.v1.admin.tayar-applications.vehicle.destroy', $tayar))->assertNoContent();
        $this->assertDatabaseCount('vehicles', 0);
        $this->assertSame('pending', $tayar->refresh()->status->value);
        $this->assertFalse($tayar->is_online);

        $this->deleteJson(route('api.v1.admin.tayar-applications.vehicle.destroy', $tayar))->assertNotFound();
        $this->patchJson(route('api.v1.admin.tayar-applications.vehicle.update', $tayar), ['model' => 'x'])->assertNotFound();

        $this->postJson(route('api.v1.admin.tayar-applications.vehicle.store', $tayar), $this->vehiclePayload())
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.vehicle.model', 'City bike');
        $this->postJson(route('api.v1.admin.tayar-applications.approve', $tayar))
            ->assertOk()
            ->assertJsonPath('data.vehicle.is_active', true);
    }

    public function test_a_vehicle_that_needs_a_licence_needs_the_tayars_driving_licence(): void
    {
        $tayar = TayarProfile::factory()->create();
        $type = VehicleType::factory()->create(['requires_license' => true]);

        $this->postJson(route('api.v1.admin.tayar-applications.vehicle.store', $tayar), [...$this->vehiclePayload(), 'vehicle_type_id' => $type->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['plate_number', 'vehicle_license', 'driving_license']);
    }

    public function test_a_tayar_with_offers_orders_or_wallet_transactions_is_kept(): void
    {
        $offered = $this->onlineTayar(30.0, 31.2);
        OrderOffer::factory()->create(['tayar_id' => $offered->user_id, 'work_session_id' => $offered->current_work_session_id]);
        $busy = $this->onlineTayar(30.0, 31.2);
        Order::factory()->acceptedBy($busy)->create();
        $approvedWithBonus = TayarProfile::factory()->has(Vehicle::factory())->create();
        $this->postJson(route('api.v1.admin.tayar-applications.approve', $approvedWithBonus))->assertOk();

        foreach ([$offered, $busy, $approvedWithBonus] as $tayar) {
            $this->deleteJson(route('api.v1.admin.tayar-applications.destroy', $tayar))
                ->assertUnprocessable()
                ->assertJsonPath('errors.tayar_profile.0', __('admin.tayar_has_history'));
        }

        foreach ([$offered, $busy] as $tayar) {
            $this->deleteJson(route('api.v1.admin.tayar-applications.vehicle.destroy', $tayar))
                ->assertUnprocessable()
                ->assertJsonPath('errors.vehicle.0', __('admin.vehicle_has_history'));
            $this->assertTrue($tayar->refresh()->is_online);
        }
    }

    public function test_a_tayar_without_history_is_deleted_with_vehicle_and_sessions_and_the_account_stays(): void
    {
        $tayar = $this->onlineTayar(30.0, 31.2);

        $this->deleteJson(route('api.v1.admin.tayar-applications.destroy', $tayar))->assertNoContent();

        $this->assertModelMissing($tayar);
        $this->assertDatabaseCount('vehicles', 0);
        $this->assertDatabaseCount('tayar_work_sessions', 0);
        $this->assertDatabaseHas('users', ['id' => $tayar->user_id]);
    }
}
