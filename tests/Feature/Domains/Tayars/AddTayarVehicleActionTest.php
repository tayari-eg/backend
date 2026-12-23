<?php

namespace Tests\Feature\Domains\Tayars;

use App\Domains\Tayars\Actions\AddTayarVehicleAction;
use App\Domains\Tayars\Enums\TayarStatus;
use App\Domains\Tayars\Events\TayarApplicationSubmitted;
use App\Domains\Tayars\Models\TayarProfile;
use App\Domains\Tayars\Models\VehicleType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileDoesNotExist;
use Tests\TestCase;

class AddTayarVehicleActionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Event::fake([TayarApplicationSubmitted::class]);
    }

    private function rejectedProfile(): TayarProfile
    {
        $this->freezeSecond();

        return TayarProfile::factory()->rejected()->create(['rejection_reason' => 'Blurry record', 'can_reapply_at' => now()->addDays(3)]);
    }

    public function test_a_failed_upload_keeps_the_rejection_and_leaves_no_vehicle_or_file(): void
    {
        $profile = $this->rejectedProfile();
        $brokenPhoto = UploadedFile::fake()->image('two.jpg');
        unlink($brokenPhoto->getPathname());

        try {
            app(AddTayarVehicleAction::class)->handle($profile, ['vehicle_type_id' => VehicleType::factory()->create()->id], [
                'vehicle_photos' => [UploadedFile::fake()->image('one.jpg'), $brokenPhoto],
            ]);
            $this->fail('Storing the second photo was expected to fail.');
        } catch (FileDoesNotExist) {
            // Expected: the second photo is missing.
        }

        $profile->refresh();
        $this->assertSame(TayarStatus::Rejected, $profile->status);
        $this->assertSame('Blurry record', $profile->rejection_reason);
        $this->assertTrue(now()->addDays(3)->equalTo($profile->can_reapply_at));
        $this->assertDatabaseCount('vehicles', 0);
        $this->assertDatabaseCount('media', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        Event::assertNotDispatched(TayarApplicationSubmitted::class);
    }

    public function test_a_stored_vehicle_sends_a_rejected_application_back_to_review(): void
    {
        $profile = $this->rejectedProfile();

        app(AddTayarVehicleAction::class)->handle($profile, ['vehicle_type_id' => VehicleType::factory()->create()->id], [
            'vehicle_photos' => [UploadedFile::fake()->image('one.jpg')],
        ]);

        $fresh = TayarProfile::query()->findOrFail($profile->id);
        $this->assertSame(TayarStatus::Pending, $fresh->status);
        $this->assertNull($fresh->rejection_reason);
        $this->assertNull($fresh->can_reapply_at);
        $this->assertCount(1, Storage::disk('local')->allFiles());
        Event::assertDispatched(TayarApplicationSubmitted::class);
    }
}
