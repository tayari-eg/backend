<?php

namespace App\Domains\Incentives\Actions;

use App\Domains\Incentives\Models\TayarRank;
use App\Domains\Incentives\Models\TayarRankHistory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeleteTayarRankAction
{
    /**
     * SQLSTATE codes for a foreign key violation on MySQL (23000) and PostgreSQL (23503).
     */
    private const array FOREIGN_KEY_VIOLATIONS = ['23000', '23503'];

    /**
     * Can deadlock with a rank created or edited at the same moment; the loser is tried again.
     */
    private const int MAX_ATTEMPTS = 3;

    /**
     * @throws ValidationException for the starting (lowest) rank, or a rank a tayar holds or once held
     */
    public function handle(TayarRank $rank): void
    {
        try {
            DB::transaction(function () use ($rank): void {
                $rank = TayarRank::query()->lockForUpdate()->findOrFail($rank->id);

                if (! TayarRank::query()->where('level', '<', $rank->level)->exists()) {
                    throw ValidationException::withMessages(['tayar_rank' => __('admin.tayar_rank_is_starting')]);
                }

                $hasHistory = TayarRankHistory::query()->where('from_rank_id', $rank->id)->orWhere('to_rank_id', $rank->id)->exists();

                if ($hasHistory || $rank->tayarProfiles()->exists()) {
                    throw $this->inUse();
                }

                $rank->delete();
            }, self::MAX_ATTEMPTS);
        } catch (QueryException $exception) {
            // A tayar who got the rank at the same moment still holds the foreign key.
            if (! in_array((string) $exception->getCode(), self::FOREIGN_KEY_VIOLATIONS, true)) {
                throw $exception;
            }

            throw $this->inUse();
        }

        // The deleted hook ran before the commit, so another request may have cached the old ladder since.
        TayarRank::forgetLadder();
    }

    private function inUse(): ValidationException
    {
        return ValidationException::withMessages(['tayar_rank' => __('admin.tayar_rank_in_use')]);
    }
}
