<?php

namespace App\Domains\Tayars\Actions;

use App\Domains\Tayars\Enums\VehicleDocument;
use App\Domains\Tayars\Events\TayarApplicationSubmitted;
use App\Domains\Tayars\Models\TayarProfile;
use App\Domains\Tayars\Models\Vehicle;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class AddTayarVehicleAction
{
    public function __construct(private GoOfflineAction $goOffline) {}

    /**
     * Staff add a vehicle to a tayar who has none (one vehicle per tayar for now). The application waits for review
     * with it, once the files are stored: a failed upload keeps the previous decision.
     *
     * @param  array{vehicle_type_id: int, plate_number?: ?string, model?: ?string, color?: ?string, year?: ?int}  $attributes
     * @param  array{vehicle_license?: ?UploadedFile, vehicle_photos: list<UploadedFile>}  $documents
     *
     * @throws ValidationException when the tayar already has a vehicle, or another vehicle took the plate
     * @throws ModelNotFoundException when the vehicle was deleted during the upload; the files are removed
     * @throws Throwable when a document cannot be stored; the vehicle and the files already stored are removed
     */
    public function handle(TayarProfile $profile, array $attributes, array $documents): Vehicle
    {
        try {
            $vehicle = DB::transaction(function () use ($profile, $attributes): Vehicle {
                $profile = TayarProfile::query()->lockForUpdate()->findOrFail($profile->id);

                if ($profile->vehicles()->exists()) {
                    throw ValidationException::withMessages(['vehicle' => __('admin.tayar_has_vehicle')]);
                }

                return $profile->vehicles()->create($attributes);
            });
        } catch (UniqueConstraintViolationException) {
            // The request rule passed before another vehicle saved the same plate.
            throw ValidationException::withMessages([
                'plate_number' => __('validation.unique', ['attribute' => __('validation.attributes.plate_number')]),
            ]);
        }

        // Files are never written inside a DB transaction: a rollback can't remove them.
        $media = [];

        try {
            if (($documents['vehicle_license'] ?? null) !== null) {
                $media[] = $vehicle->addDocument($documents['vehicle_license'], VehicleDocument::VehicleLicense->value);
            }

            foreach ($documents['vehicle_photos'] as $photo) {
                $media[] = $vehicle->addDocument($photo, VehicleDocument::VehiclePhotos->value);
            }

            // Waits for a delete or a review running at the same moment.
            DB::transaction(function () use ($profile, $vehicle): void {
                $locked = TayarProfile::query()->lockForUpdate()->findOrFail($profile->id);
                Vehicle::query()->lockForUpdate()->findOrFail($vehicle->id);

                $returnedToPending = $locked->returnToPendingReview();
                $locked->save();

                if ($returnedToPending) {
                    $this->goOffline->handle($locked);
                }
            });
        } catch (Throwable $exception) {
            // One by one first: after a delete by staff the media rows are gone, but a late file may not be.
            collect($media)->each->delete();
            $vehicle->delete();

            throw $exception;
        }

        TayarApplicationSubmitted::dispatch($profile->refresh());

        return $vehicle;
    }
}
