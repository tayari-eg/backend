<?php

namespace App\Domains\Accounts\Actions;

use App\Domains\Accounts\Enums\DocumentCollection;
use App\Domains\Accounts\Events\BusinessProfileSubmitted;
use App\Domains\Accounts\Models\BusinessProfile;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class ReplaceBusinessDocumentAction
{
    /**
     * Any document change sends an approved or rejected profile back to pending. The file is stored first, outside
     * any DB transaction, so a failed upload leaves the status unchanged; the status is then decided from the locked
     * row, so a review that lands at the same moment is never overwritten. With $byStaff, an approved profile stays
     * approved: staff made the change.
     *
     * @throws ModelNotFoundException when the profile was deleted during the upload; the new file is removed
     */
    public function handle(BusinessProfile $profile, DocumentCollection $collection, UploadedFile $file, bool $byStaff = false): BusinessProfile
    {
        $media = $profile->addDocument($file, $collection->value);

        try {
            $returnedToPending = DB::transaction(function () use ($profile, $byStaff): bool {
                $locked = BusinessProfile::query()->lockForUpdate()->findOrFail($profile->id);

                $returnedToPending = ! ($byStaff && $locked->isApproved()) && $locked->returnToPendingReview();
                $locked->save();

                return $returnedToPending;
            });
        } catch (ModelNotFoundException $exception) {
            // Staff deleted the profile during the upload, so nothing owns the new file.
            $media->delete();

            throw $exception;
        }

        $profile->refresh();

        if ($returnedToPending) {
            BusinessProfileSubmitted::dispatch($profile);
        }

        return $profile;
    }
}
