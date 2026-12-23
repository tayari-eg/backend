<?php

namespace Tests\Feature\Domains\Accounts;

use App\Domains\Accounts\Actions\ReplaceBusinessDocumentAction;
use App\Domains\Accounts\Enums\DocumentCollection;
use App\Domains\Accounts\Enums\VerificationStatus;
use App\Domains\Accounts\Models\BusinessProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileDoesNotExist;
use Tests\TestCase;

class ReplaceBusinessDocumentActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_failed_upload_leaves_the_status_and_the_existing_file_unchanged(): void
    {
        Storage::fake('local');
        $profile = BusinessProfile::factory()->approved()->create();
        $existing = $profile->addMedia(UploadedFile::fake()->create('tax-card.pdf', 10, 'application/pdf'))->toMediaCollection('tax_card');
        $brokenFile = UploadedFile::fake()->create('new-tax-card.pdf', 10, 'application/pdf');
        unlink($brokenFile->getPathname());

        try {
            app(ReplaceBusinessDocumentAction::class)->handle($profile, DocumentCollection::TaxCard, $brokenFile);
            $this->fail('Storing the document was expected to fail.');
        } catch (FileDoesNotExist) {
            // Expected: the file is missing.
        }

        $this->assertSame(VerificationStatus::Approved, $profile->refresh()->verification_status);
        $this->assertSame([$existing->getPathRelativeToRoot()], Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('media', 1);
    }

    /**
     * @return array<string, array{VerificationStatus, bool, VerificationStatus}>
     */
    public static function reviews(): array
    {
        return [
            'approved, then the business uploads' => [VerificationStatus::Approved, false, VerificationStatus::Pending],
            'rejected, then the business uploads' => [VerificationStatus::Rejected, false, VerificationStatus::Pending],
            'approved, then staff upload' => [VerificationStatus::Approved, true, VerificationStatus::Approved],
            'rejected, then staff upload' => [VerificationStatus::Rejected, true, VerificationStatus::Pending],
        ];
    }

    #[DataProvider('reviews')]
    public function test_the_status_is_decided_from_a_review_that_landed_after_the_profile_was_loaded(VerificationStatus $review, bool $byStaff, VerificationStatus $expected): void
    {
        Storage::fake('local');
        // The caller's copy says the opposite of the review for staff, and pending for the business.
        $loaded = $byStaff && $review === VerificationStatus::Rejected ? VerificationStatus::Approved : VerificationStatus::Pending;
        $profile = BusinessProfile::factory()->create(['verification_status' => $loaded]);
        BusinessProfile::query()->whereKey($profile->id)->update(['verification_status' => $review]);

        $returned = app(ReplaceBusinessDocumentAction::class)->handle($profile, DocumentCollection::TaxCard, UploadedFile::fake()->image('card.jpg'), $byStaff);

        $this->assertSame($expected, $returned->verification_status);
        $this->assertSame($expected, BusinessProfile::query()->findOrFail($profile->id)->verification_status);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }
}
