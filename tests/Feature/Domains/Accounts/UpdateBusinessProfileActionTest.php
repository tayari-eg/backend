<?php

namespace Tests\Feature\Domains\Accounts;

use App\Domains\Accounts\Actions\UpdateBusinessProfileAction;
use App\Domains\Accounts\Enums\StaffRole;
use App\Domains\Accounts\Enums\VerificationStatus;
use App\Domains\Accounts\Models\BusinessProfile;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UpdateBusinessProfileActionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{VerificationStatus, VerificationStatus, bool, VerificationStatus}>
     */
    public static function reviews(): array
    {
        return [
            'approved, then the business edits' => [VerificationStatus::Pending, VerificationStatus::Approved, false, VerificationStatus::Pending],
            'rejected, then the business edits' => [VerificationStatus::Pending, VerificationStatus::Rejected, false, VerificationStatus::Pending],
            'approved, then staff edit' => [VerificationStatus::Rejected, VerificationStatus::Approved, true, VerificationStatus::Approved],
            'rejected, then staff edit' => [VerificationStatus::Approved, VerificationStatus::Rejected, true, VerificationStatus::Pending],
        ];
    }

    #[DataProvider('reviews')]
    public function test_the_status_is_decided_from_a_review_that_landed_after_the_profile_was_loaded(VerificationStatus $loaded, VerificationStatus $review, bool $byStaff, VerificationStatus $expected): void
    {
        $profile = BusinessProfile::factory()->create(['verification_status' => $loaded]);
        BusinessProfile::query()->whereKey($profile->id)->update(['verification_status' => $review]);

        $returned = app(UpdateBusinessProfileAction::class)->handle($profile, ['business_name' => 'New Name'], null, $byStaff);

        $this->assertSame($expected, $returned->verification_status);
        $fresh = BusinessProfile::query()->findOrFail($profile->id);
        $this->assertSame($expected, $fresh->verification_status);
        $this->assertSame('New Name', $fresh->business_name);
    }

    public function test_a_profile_deleted_at_the_same_moment_is_not_found(): void
    {
        Sanctum::actingAs($this->createStaffUser(StaffRole::Admin));
        $profile = BusinessProfile::factory()->create();
        Event::listen(TransactionBeginning::class, fn () => DB::table('business_profiles')->where('id', $profile->id)->delete());

        $this->patchJson(route('api.v1.admin.business-profiles.update', $profile), [
            'business_name' => 'New Name',
            'links' => [['type' => 'website', 'url' => 'https://example.com']],
        ])->assertNotFound()->assertJsonPath('message', __('api.not_found'));

        $this->assertDatabaseCount('business_links', 0);
    }
}
