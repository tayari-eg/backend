<?php

namespace App\Domains\Incentives\Actions;

use App\Domains\Incentives\Models\TayarRank;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateTayarRankAction
{
    /**
     * Two ranks created at the same moment can deadlock on the top rank; the loser is tried again.
     */
    private const int MAX_ATTEMPTS = 3;

    /**
     * Adds a rank above the current top one. Tayars move at the next nightly run.
     *
     * @param  array{code: string, name: array{ar: string, en: string}, min_delivered_orders_30d: int, min_rating?: string|null, color: string}  $attributes
     *
     * @throws ValidationException when a threshold is below the top rank's, or another request just took the code or the level
     */
    public function handle(array $attributes): TayarRank
    {
        try {
            return DB::transaction(function () use ($attributes): TayarRank {
                $top = TayarRank::query()->orderByDesc('level')->lockForUpdate()->first();

                // The request checked the thresholds before the lock, maybe against an older top rank.
                foreach (['min_delivered_orders_30d', 'min_rating'] as $threshold) {
                    if ($top?->needsMoreThan($threshold, $attributes[$threshold] ?? null)) {
                        throw ValidationException::withMessages([
                            $threshold => __('admin.tayar_rank_below_previous', ['rank' => $top->getTranslation('name', app()->getLocale())]),
                        ]);
                    }
                }

                $rank = new TayarRank;
                $rank->forceFill([...$attributes, 'level' => ($top->level ?? 0) + 1])->save();

                // The saved hook runs before the commit, so another request may cache the old ladder after it.
                DB::afterCommit(fn () => TayarRank::forgetLadder());

                return $rank;
            }, self::MAX_ATTEMPTS);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(TayarRank::query()->where('code', $attributes['code'])->exists()
                ? ['code' => __('validation.unique', ['attribute' => __('validation.attributes.code')])]
                : ['tayar_rank' => __('admin.tayar_rank_just_added')]);
        }
    }
}
