<?php

namespace Tests\Feature\Domains\Tayars;

use App\Domains\Orders\Models\OrderOffer;
use App\Domains\Tayars\Actions\DeleteTayarProfileAction;
use App\Domains\Tayars\Actions\DeleteTayarVehicleAction;
use App\Domains\Tayars\Models\TayarProfile;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DeleteTayarActionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    private function onlineTayarWithFiles(): TayarProfile
    {
        $tayar = $this->onlineTayar(30.0, 31.2);
        $tayar->addMedia(UploadedFile::fake()->image('me.jpg'))->toMediaCollection('personal_photo');
        $tayar->vehicle->addMedia(UploadedFile::fake()->image('bike.jpg'))->toMediaCollection('vehicle_photos');

        return $tayar;
    }

    /**
     * An offer saved once the history check has passed, while the profile is being changed.
     */
    private function offerDuringDelete(TayarProfile $tayar): void
    {
        $sessionId = $tayar->current_work_session_id;
        TayarProfile::saving(function (TayarProfile $saving) use ($tayar, $sessionId): void {
            if ($saving->is($tayar) && OrderOffer::query()->doesntExist()) {
                OrderOffer::factory()->create(['tayar_id' => $tayar->user_id, 'work_session_id' => $sessionId]);
            }
        });
    }

    private function assertRefused(Closure $delete, string $key, string $message): void
    {
        $files = Storage::disk('local')->allFiles();

        try {
            $delete();
            $this->fail('The delete was expected to be refused.');
        } catch (ValidationException $exception) {
            $this->assertSame([$key => [__($message)]], $exception->errors());
        }

        $this->assertDatabaseCount('media', 2);
        $this->assertSame($files, Storage::disk('local')->allFiles());
    }

    public function test_an_offer_that_lands_while_the_profile_is_deleted_gives_the_history_error_and_keeps_the_files(): void
    {
        $tayar = $this->onlineTayarWithFiles();
        $this->offerDuringDelete($tayar);

        $this->assertRefused(fn () => app(DeleteTayarProfileAction::class)->handle($tayar), 'tayar_profile', 'admin.tayar_has_history');
        $this->assertTrue($tayar->refresh()->is_online);
    }

    public function test_an_offer_that_lands_while_the_vehicle_is_deleted_gives_the_history_error_and_keeps_the_files(): void
    {
        $tayar = $this->onlineTayarWithFiles();
        $this->offerDuringDelete($tayar);

        $this->assertRefused(fn () => app(DeleteTayarVehicleAction::class)->handle($tayar->vehicle), 'vehicle', 'admin.vehicle_has_history');
        $this->assertTrue($tayar->refresh()->is_online);
    }

    public function test_deleting_the_vehicle_removes_only_its_files_after_the_commit(): void
    {
        $tayar = $this->onlineTayarWithFiles();
        $profileFile = $tayar->getFirstMedia('personal_photo')->getPathRelativeToRoot();

        DB::transaction(function () use ($tayar): void {
            app(DeleteTayarVehicleAction::class)->handle($tayar->vehicle);
            $this->assertCount(2, Storage::disk('local')->allFiles());
        });

        $this->assertSame([$profileFile], Storage::disk('local')->allFiles());

        app(DeleteTayarProfileAction::class)->handle($tayar);

        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
