<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Domains\Accounts\Enums\StaffRole;
use App\Domains\Accounts\Enums\VerificationStatus;
use App\Domains\Accounts\Models\BusinessProfile;
use App\Domains\Accounts\Models\BusinessType;
use App\Domains\Orders\Models\Order;
use App\Domains\Wallet\Models\Wallet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BusinessProfileCrudTest extends TestCase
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
    private function payload(): array
    {
        return [
            'business_type_id' => BusinessType::factory()->create()->id,
            'business_name' => 'Nile Pharmacy',
            'national_id_front' => UploadedFile::fake()->image('front.jpg'),
            'national_id_back' => UploadedFile::fake()->image('back.jpg'),
        ];
    }

    public function test_staff_create_the_profile_of_a_business_account_once(): void
    {
        $customer = User::factory()->business()->create();

        $this->postJson(route('api.v1.admin.users.business-profile.store', $customer), $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.user.id', $customer->id)
            ->assertJsonPath('data.verification_status', 'pending');

        $this->postJson(route('api.v1.admin.users.business-profile.store', $customer), $this->payload())
            ->assertUnprocessable()
            ->assertJsonPath('errors.customer.0', __('admin.customer_has_business_profile'));
        $this->postJson(route('api.v1.admin.users.business-profile.store', User::factory()->create()), $this->payload())
            ->assertUnprocessable()
            ->assertJsonPath('errors.customer.0', __('admin.customer_not_business'));
    }

    public function test_a_staff_edit_keeps_an_approved_profile_approved_and_sends_a_rejected_one_to_review(): void
    {
        $approved = BusinessProfile::factory()->approved()->create();
        $rejected = BusinessProfile::factory()->create(['verification_status' => VerificationStatus::Rejected]);

        $this->patchJson(route('api.v1.admin.business-profiles.update', $approved), ['business_name' => 'New name'])
            ->assertOk()
            ->assertJsonPath('data.business_name', 'New name')
            ->assertJsonPath('data.verification_status', 'approved');
        $this->postJson(route('api.v1.admin.business-profiles.documents.store', [$approved, 'tax_card']), ['file' => UploadedFile::fake()->image('card.jpg')])
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'approved');
        $this->assertTrue($approved->refresh()->hasMedia('tax_card'));

        $this->patchJson(route('api.v1.admin.business-profiles.update', $rejected), ['business_name' => 'New name'])
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'pending');
    }

    public function test_a_profile_without_orders_is_deleted_and_the_account_stays(): void
    {
        $profile = BusinessProfile::factory()->approved()->create();
        $used = BusinessProfile::factory()->approved()->create();
        Order::factory()->forSender($used->user)->create();

        $this->deleteJson(route('api.v1.admin.business-profiles.destroy', $profile))->assertNoContent();
        $this->deleteJson(route('api.v1.admin.business-profiles.destroy', $used))
            ->assertUnprocessable()
            ->assertJsonPath('errors.business_profile.0', __('admin.business_profile_has_history'));

        $this->assertModelMissing($profile);
        $this->assertDatabaseHas('users', ['id' => $profile->user_id]);
        $this->assertModelExists($used);
    }

    public function test_a_profile_is_kept_when_the_business_wallet_has_transactions(): void
    {
        $profile = BusinessProfile::factory()->approved()->create();
        $profile->addMedia(UploadedFile::fake()->image('card.jpg'))->toMediaCollection('tax_card');
        $this->postToWallet(Wallet::factory()->business()->create(['user_id' => $profile->user_id]), '10.00');

        $this->deleteJson(route('api.v1.admin.business-profiles.destroy', $profile))
            ->assertUnprocessable()
            ->assertJsonPath('errors.business_profile.0', __('admin.business_profile_has_history'));

        $this->assertModelExists($profile);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_deleting_a_profile_removes_its_files_from_the_disk(): void
    {
        $profile = BusinessProfile::factory()->create();
        $profile->addMedia(UploadedFile::fake()->image('card.jpg'))->toMediaCollection('tax_card');

        $this->deleteJson(route('api.v1.admin.business-profiles.destroy', $profile))->assertNoContent();

        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
