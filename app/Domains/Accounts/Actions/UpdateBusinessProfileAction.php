<?php

namespace App\Domains\Accounts\Actions;

use App\Domains\Accounts\Events\BusinessProfileSubmitted;
use App\Domains\Accounts\Models\BusinessProfile;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

class UpdateBusinessProfileAction
{
    /**
     * Only a change to a reviewed attribute sends an approved or rejected profile back to pending. Decided from the
     * locked row, so a review that lands at the same moment is never overwritten. With $byStaff, an approved profile
     * stays approved: staff made the change.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<array{type: string, url: string}>|null  $links  null keeps the current links
     *
     * @throws ModelNotFoundException when the profile was deleted at the same moment
     */
    public function handle(BusinessProfile $profile, array $attributes, ?array $links, bool $byStaff = false): BusinessProfile
    {
        $returnedToPending = DB::transaction(function () use ($profile, $attributes, $links, $byStaff): bool {
            $locked = BusinessProfile::query()->lockForUpdate()->findOrFail($profile->id);
            $locked->fill($attributes);

            $returnedToPending = $locked->isDirty(BusinessProfile::REVIEWED_ATTRIBUTES)
                && ! ($byStaff && $locked->isApproved())
                && $locked->returnToPendingReview();

            $locked->save();

            if ($links !== null) {
                $locked->links()->delete();
                $locked->links()->createMany($links);
            }

            return $returnedToPending;
        });

        $profile->refresh();

        if ($returnedToPending) {
            BusinessProfileSubmitted::dispatch($profile);
        }

        return $profile;
    }
}
