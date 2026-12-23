<?php

namespace App\Domains\Incentives\Actions;

use App\Domains\Incentives\Models\TayarRank;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateTayarRankAction
{
    /**
     * Can deadlock with a rank created, edited or deleted at the same moment; the loser is tried again.
     */
    private const int MAX_ATTEMPTS = 3;

    /**
     * Staff change only the name, the thresholds and the colour; the code and level stay. Tayars move at the next
     * nightly run.
     *
     * @param  array{name?: array{ar: string, en: string}, min_delivered_orders_30d?: int, min_rating?: string|null, color?: string}  $attributes
     *
     * @throws ValidationException when a threshold is below the previous rank's or above the next one's
     * @throws ModelNotFoundException when the rank was deleted at the same moment
     */
    public function handle(TayarRank $rank, array $attributes): TayarRank
    {
        DB::transaction(function () use ($rank, $attributes): void {
            $ladder = TayarRank::query()->orderByDesc('level')->lockForUpdate()->get();
            $locked = $ladder->findOrFail($rank->id);
            $locked->fill($attributes);

            $this->ensureBetweenNeighbours(
                $locked,
                previous: $ladder->first(fn (TayarRank $other): bool => $other->level < $locked->level),
                next: $ladder->last(fn (TayarRank $other): bool => $other->level > $locked->level),
                attributes: $attributes,
            );

            $locked->save();

            // The saved hook runs before the commit, so another request may cache the old ladder after it.
            DB::afterCommit(fn () => TayarRank::forgetLadder());
        }, self::MAX_ATTEMPTS);

        return $rank->refresh();
    }

    /**
     * The request checked the thresholds sent before the lock, maybe against older neighbours.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function ensureBetweenNeighbours(TayarRank $rank, ?TayarRank $previous, ?TayarRank $next, array $attributes): void
    {
        $errors = [];

        foreach (['min_delivered_orders_30d', 'min_rating'] as $threshold) {
            if (! array_key_exists($threshold, $attributes)) {
                continue;
            }

            if ($previous?->needsMoreThan($threshold, $rank->getAttribute($threshold))) {
                $errors[$threshold] = __('admin.tayar_rank_below_previous', ['rank' => $previous->getTranslation('name', app()->getLocale())]);
            } elseif ($next !== null && $rank->needsMoreThan($threshold, $next->getAttribute($threshold))) {
                $errors[$threshold] = __('admin.tayar_rank_above_next', ['rank' => $next->getTranslation('name', app()->getLocale())]);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
