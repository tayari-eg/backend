<?php

namespace App\Domains\Tayars\Actions;

use App\Domains\Tayars\Enums\VehicleDocument;
use App\Domains\Tayars\Events\TayarApplicationSubmitted;
use App\Domains\Tayars\Models\TayarProfile;
use App\Domains\Tayars\Models\Vehicle;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class SubmitTayarApplicationAction
{
    /**
     * @param  array{vehicle_type_id: int, plate_number?: ?string, model?: ?string, color?: ?string, year?: ?int}  $vehicleAttributes
     * @param  array<string, UploadedFile>  $documents  keyed by TayarDocument value
     * @param  array{vehicle_license?: ?UploadedFile, vehicle_photos: list<UploadedFile>}  $vehicleDocuments
     *
     * @throws AuthorizationException when the user already applied (also for a double submit)
     * @throws ValidationException when a parallel application took the national ID number or the plate number
     * @throws ModelNotFoundException when the application or its vehicle was deleted during the upload; the application and the files are removed
     * @throws Throwable when a document cannot be stored; the application and the files already stored are removed
     */
    public function handle(User $user, string $nationalIdNumber, array $vehicleAttributes, array $documents, array $vehicleDocuments): TayarProfile
    {
        try {
            [$profile, $vehicle] = DB::transaction(function () use ($user, $nationalIdNumber, $vehicleAttributes): array {
                $profile = $user->tayarProfile()->create(['national_id_number' => $nationalIdNumber]);

                return [$profile, $profile->vehicles()->create($vehicleAttributes)];
            });
        } catch (UniqueConstraintViolationException) {
            if ($user->tayarProfile()->exists()) {
                throw new AuthorizationException(__('tayars.application_exists'));
            }

            $plateNumber = $vehicleAttributes['plate_number'] ?? null;

            if ($plateNumber !== null && Vehicle::query()->where('plate_number', $plateNumber)->exists()) {
                throw ValidationException::withMessages([
                    'plate_number' => __('validation.unique', ['attribute' => __('validation.attributes.plate_number')]),
                ]);
            }

            throw ValidationException::withMessages(['national_id_number' => __('tayars.national_id_number_taken')]);
        }

        // Files are never written inside a DB transaction: a rollback can't remove them.
        $media = [];

        try {
            foreach ($documents as $collection => $file) {
                $media[] = $profile->addDocument($file, $collection);
            }

            if (($vehicleDocuments['vehicle_license'] ?? null) !== null) {
                $media[] = $vehicle->addDocument($vehicleDocuments['vehicle_license'], VehicleDocument::VehicleLicense->value);
            }

            foreach ($vehicleDocuments['vehicle_photos'] as $photo) {
                $media[] = $vehicle->addDocument($photo, VehicleDocument::VehiclePhotos->value);
            }

            // Waits for a delete running at the same moment.
            DB::transaction(function () use ($profile, $vehicle): void {
                TayarProfile::query()->lockForUpdate()->findOrFail($profile->id);
                Vehicle::query()->lockForUpdate()->findOrFail($vehicle->id);
            });
        } catch (Throwable $exception) {
            // One by one first: after a delete by staff the media rows are gone, but a late file may not be.
            collect($media)->each->delete();
            $vehicle->delete();
            $profile->delete();

            throw $exception;
        }

        TayarApplicationSubmitted::dispatch($profile);

        return $profile;
    }
}
