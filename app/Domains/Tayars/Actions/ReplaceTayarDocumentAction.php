<?php

namespace App\Domains\Tayars\Actions;

use App\Domains\Tayars\Enums\TayarDocument;
use App\Domains\Tayars\Events\TayarApplicationSubmitted;
use App\Domains\Tayars\Models\TayarProfile;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReplaceTayarDocumentAction
{
    public function __construct(private GoOfflineAction $goOffline) {}

    /**
     * Any document change sends an approved or rejected application back to pending (the tayar goes offline). The file
     * is stored first, outside any DB transaction, so a failed upload leaves the status unchanged; the status is then
     * decided from the locked row, so a review that lands at the same moment is never overwritten. With $byStaff,
     * an approved application stays approved and a rejected one doesn't have to wait: staff made the change.
     *
     * @throws ValidationException while a rejected applicant still has to wait
     * @throws ModelNotFoundException when the application was deleted during the upload; the new file is removed
     */
    public function handle(TayarProfile $profile, TayarDocument $document, UploadedFile $file, bool $byStaff = false): TayarProfile
    {
        // A fresh read, not the caller's copy, so a rejection that just landed stops the upload.
        if (! $byStaff) {
            TayarProfile::query()->findOrFail($profile->id)->ensureCanChangeApplication();
        }

        $media = $profile->addDocument($file, $document->value);

        try {
            $returnedToPending = DB::transaction(function () use ($profile, $byStaff): bool {
                $locked = TayarProfile::query()->lockForUpdate()->findOrFail($profile->id);

                if (! $byStaff) {
                    $locked->ensureCanChangeApplication();
                }

                $returnedToPending = ! ($byStaff && $locked->isApproved()) && $locked->returnToPendingReview();
                $locked->save();

                if ($returnedToPending) {
                    $this->goOffline->handle($locked);
                }

                return $returnedToPending;
            });
        } catch (ModelNotFoundException $exception) {
            // Staff deleted the application during the upload, so nothing owns the new file.
            $media->delete();

            throw $exception;
        }

        $profile->refresh();

        if ($returnedToPending) {
            TayarApplicationSubmitted::dispatch($profile);
        }

        return $profile;
    }
}
