<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Domains\Accounts\Enums\StaffRole;
use App\Domains\Accounts\Models\BusinessProfile;
use App\Domains\Orders\Models\Order;
use App\Domains\Tayars\Models\TayarProfile;
use App\Domains\Wallet\Enums\WalletType;
use App\Domains\Wallet\Models\Wallet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserCrudTest extends TestCase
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

    public function test_staff_create_an_account_that_can_log_in_at_once(): void
    {
        $this->postJson(route('api.v1.admin.users.store'), [
            'name' => 'Nile Pharmacy',
            'phone' => '01055555555',
            'email' => 'nile@example.com',
            'password' => 'secret-pass',
            'password_confirmation' => 'secret-pass',
            'register_as' => 'business',
        ])
            ->assertCreated()
            ->assertJsonPath('data.phone', '+201055555555')
            ->assertJsonPath('data.account_type', 'business')
            ->assertJsonPath('data.is_phone_verified', true);

        $this->postJson(route('api.v1.auth.token'), ['phone' => '01055555555', 'password' => 'secret-pass', 'device_name' => 'phone'])->assertOk();
    }

    public function test_a_taken_phone_or_email_is_refused(): void
    {
        $taken = User::factory()->create();
        $customer = User::factory()->create();

        $this->patchJson(route('api.v1.admin.users.update', $customer), ['phone' => $taken->phone, 'email' => $taken->email])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone', 'email']);
        $this->postJson(route('api.v1.admin.users.store'), ['phone' => $taken->phone])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'phone', 'password', 'register_as']);
    }

    public function test_only_the_fields_sent_change_and_a_new_phone_counts_as_verified(): void
    {
        $customer = User::factory()->unverifiedPhone()->create(['name' => 'Old']);

        $this->patchJson(route('api.v1.admin.users.update', $customer), ['name' => 'New', 'phone' => $customer->phone, 'account_type' => 'business'])
            ->assertOk()
            ->assertJsonPath('data.name', 'New')
            ->assertJsonPath('data.is_phone_verified', false)
            ->assertJsonPath('data.account_type', 'individual');

        $this->patchJson(route('api.v1.admin.users.update', $customer), ['phone' => '01055555555'])
            ->assertOk()
            ->assertJsonPath('data.phone', '+201055555555')
            ->assertJsonPath('data.is_phone_verified', true);
    }

    public function test_an_account_without_history_is_deleted_with_everything_it_owns(): void
    {
        $profile = BusinessProfile::factory()->approved()->create();
        $profile->addMedia(UploadedFile::fake()->image('front.jpg'))->toMediaCollection('national_id_front');
        $tayar = TayarProfile::factory()->approved()->create(['user_id' => $profile->user_id]);
        $customer = $profile->user;
        $customer->createToken('phone');
        Wallet::ensureFor($customer->id, WalletType::Business);

        $this->deleteJson(route('api.v1.admin.users.destroy', $customer))->assertNoContent();

        $this->assertModelMissing($customer);
        $this->assertModelMissing($profile);
        $this->assertModelMissing($tayar);
        $this->assertDatabaseCount('media', 0);
        $this->assertDatabaseCount('vehicles', 0);
        $this->assertDatabaseMissing('wallets', ['user_id' => $customer->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $customer->id]);
    }

    public function test_an_account_with_orders_or_wallet_transactions_is_kept(): void
    {
        $sender = Order::factory()->create()->sender;
        $deletedOrderSender = tap(Order::factory()->create())->delete()->sender;
        $receiver = User::factory()->create();
        Order::factory()->create(['receiver_user_id' => $receiver->id]);
        $wallet = Wallet::factory()->create();
        $this->postToWallet($wallet, '10.00');

        foreach ([$sender, $deletedOrderSender, $receiver, $wallet->user] as $customer) {
            $this->deleteJson(route('api.v1.admin.users.destroy', $customer))
                ->assertUnprocessable()
                ->assertJsonPath('errors.user.0', __('admin.user_has_history'));
            $this->assertModelExists($customer);
        }
    }

    public function test_staff_accounts_are_404_on_the_customer_routes(): void
    {
        $other = $this->createStaffUser(StaffRole::Support);

        $this->patchJson(route('api.v1.admin.users.update', $other), ['name' => 'x'])->assertNotFound();
        $this->deleteJson(route('api.v1.admin.users.destroy', $other))->assertNotFound();
    }

    public function test_staff_upload_a_national_id_for_a_customer(): void
    {
        $customer = User::factory()->create(['id_verified_at' => now(), 'id_reviewed_at' => now()]);

        $this->postJson(route('api.v1.admin.users.national-id.store', $customer), [
            'national_id_front' => UploadedFile::fake()->image('front.jpg'),
            'national_id_back' => UploadedFile::fake()->image('back.jpg'),
        ])->assertOk()->assertJsonPath('data.id', $customer->id)->assertJsonPath('data.national_id.status', 'pending');
    }

    public function test_a_super_admin_shows_edits_and_deletes_staff(): void
    {
        $superAdmin = $this->createStaffUser(StaffRole::SuperAdmin);
        Sanctum::actingAs($superAdmin);
        $member = $this->createStaffUser(StaffRole::Support);
        $reviewer = $this->createStaffUser(StaffRole::Ops);
        BusinessProfile::factory()->create(['reviewed_by' => $reviewer->id]);

        $this->getJson(route('api.v1.admin.staff.show', $member))->assertOk()->assertJsonPath('data.role', 'support');
        $this->patchJson(route('api.v1.admin.staff.update', $member), ['name' => 'Huda', 'phone' => '01055555555'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Huda')
            ->assertJsonPath('data.phone', '+201055555555');

        $this->deleteJson(route('api.v1.admin.staff.destroy', $member))->assertNoContent();
        $this->assertModelMissing($member);
        $this->deleteJson(route('api.v1.admin.staff.destroy', $reviewer))->assertUnprocessable()->assertJsonPath('errors.user.0', __('admin.user_has_history'));
        $this->deleteJson(route('api.v1.admin.staff.destroy', $superAdmin))->assertUnprocessable()->assertJsonPath('errors.user.0', __('admin.cannot_delete_self'));
    }
}
