<?php

namespace Tests\Feature\Domains\Accounts;

use App\Domains\Accounts\Actions\SubmitNationalIdAction;
use App\Domains\Accounts\Events\NationalIdSubmitted;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileDoesNotExist;
use Tests\TestCase;

class SubmitNationalIdActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_failed_back_side_removes_the_new_front_and_keeps_the_review(): void
    {
        Storage::fake('local');
        Event::fake([NationalIdSubmitted::class]);
        $reviewer = User::factory()->create();
        $user = User::factory()->create(['id_rejection_reason' => 'Blurry photo', 'id_reviewed_by' => $reviewer->id, 'id_reviewed_at' => now()]);
        $brokenBack = UploadedFile::fake()->create('back.pdf', 10, 'application/pdf');
        unlink($brokenBack->getPathname());

        try {
            app(SubmitNationalIdAction::class)->handle($user, UploadedFile::fake()->create('front.pdf', 10, 'application/pdf'), $brokenBack);
            $this->fail('Storing the back side was expected to fail.');
        } catch (FileDoesNotExist) {
            // Expected: the back file is missing.
        }

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('media', 0);
        $this->assertSame('Blurry photo', $user->refresh()->id_rejection_reason);
        Event::assertNotDispatched(NationalIdSubmitted::class);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function reviews(): array
    {
        return [
            'approved' => [['id_verified_at' => '2026-01-01 10:00:00', 'id_reviewed_at' => '2026-01-01 10:00:00']],
            'rejected' => [['id_rejection_reason' => 'Blurry photo', 'id_reviewed_at' => '2026-01-01 10:00:00']],
        ];
    }

    /**
     * @param  array<string, mixed>  $review
     */
    #[DataProvider('reviews')]
    public function test_a_review_that_landed_after_the_user_was_loaded_never_covers_the_new_images(array $review): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        User::query()->whereKey($user->id)->update([...$review, 'id_reviewed_by' => User::factory()->create()->id]);

        $returned = app(SubmitNationalIdAction::class)->handle($user, UploadedFile::fake()->image('front.jpg'), UploadedFile::fake()->image('back.jpg'));

        foreach ([$returned, User::query()->findOrFail($user->id)] as $copy) {
            $this->assertNull($copy->id_verified_at);
            $this->assertNull($copy->id_rejection_reason);
            $this->assertNull($copy->id_reviewed_by);
            $this->assertNull($copy->id_reviewed_at);
        }
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }
}
