<?php

namespace App\Domains\Accounts\Actions;

use App\Domains\Accounts\Enums\DocumentCollection;
use App\Domains\Accounts\Events\NationalIdSubmitted;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

class SubmitNationalIdAction
{
    /**
     * A new upload replaces both sides and clears the previous review. Files are written outside any DB transaction;
     * if the back fails, the new front is removed so no orphan file is left.
     *
     * @throws ModelNotFoundException when the account was deleted during the upload; both files are removed
     * @throws Throwable when a file cannot be stored
     */
    public function handle(User $user, UploadedFile $front, UploadedFile $back): User
    {
        /** @var Media|null $frontMedia */
        $frontMedia = null;

        try {
            $frontMedia = $user->addDocument($front, DocumentCollection::NationalIdFront->value);
            $backMedia = $user->addDocument($back, DocumentCollection::NationalIdBack->value);
        } catch (Throwable $exception) {
            $frontMedia?->delete();

            throw $exception;
        }

        try {
            DB::transaction(function () use ($user): void {
                // On the locked row, so a review that landed during the upload is cleared too.
                User::query()->lockForUpdate()->findOrFail($user->id)->forceFill([
                    'id_verified_at' => null,
                    'id_rejection_reason' => null,
                    'id_reviewed_by' => null,
                    'id_reviewed_at' => null,
                ])->save();
            });
        } catch (ModelNotFoundException $exception) {
            // Staff deleted the account during the upload, so nothing owns the new files.
            $frontMedia->delete();
            $backMedia->delete();

            throw $exception;
        }

        $user->refresh();

        NationalIdSubmitted::dispatch($user);

        return $user;
    }
}
