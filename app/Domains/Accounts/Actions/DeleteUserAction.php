<?php

namespace App\Domains\Accounts\Actions;

use App\Domains\Accounts\Enums\StaffRole;
use App\Domains\Accounts\Enums\UserStatus;
use App\Domains\Accounts\Models\BusinessProfile;
use App\Domains\Accounts\Models\StaffNotification;
use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderOffer;
use App\Domains\Orders\Models\OrderRating;
use App\Domains\Orders\Models\OrderStatusHistory;
use App\Domains\Tayars\Actions\DeleteTayarProfileAction;
use App\Domains\Tayars\Models\TayarProfile;
use App\Domains\Tayars\Models\TayarReview;
use App\Domains\Wallet\Actions\DeleteUnusedWalletsAction;
use App\Domains\Wallet\Models\WalletPosting;
use App\Domains\Wallet\Models\WalletTransaction;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeleteUserAction
{
    /**
     * SQLSTATE codes for a foreign key violation on MySQL (23000) and PostgreSQL (23503).
     */
    private const array FOREIGN_KEY_VIOLATIONS = ['23000', '23503'];

    /**
     * A deadlock is tried again; the locks are taken in the order SwitchAppModeAction takes them (tayar profile, user).
     */
    private const int MAX_ATTEMPTS = 3;

    public function __construct(
        private DeleteBusinessProfileAction $deleteBusinessProfile,
        private DeleteTayarProfileAction $deleteTayarProfile,
        private DeleteUnusedWalletsAction $deleteUnusedWallets,
    ) {}

    /**
     * Deletes a customer or staff account with its profiles, documents, devices, inbox and logins. An account that took part in
     * an order, has wallet transactions, made a staff decision or sent a staff notification is kept, so the history still says who: block it.
     *
     * @throws ValidationException (errors.user) for the actor's own account, the last active super admin, or an account with history
     */
    public function handle(User $user, User $actor): void
    {
        if ($user->is($actor)) {
            throw ValidationException::withMessages(['user' => __('admin.cannot_delete_self')]);
        }

        try {
            DB::transaction(function () use ($user): void {
                // The locks come before any plain read: on MySQL the first one fixes what the history checks can see.
                TayarProfile::query()->where('user_id', $user->id)->lockForUpdate()->first();
                $user = User::query()->lockForUpdate()->findOrFail($user->id);

                // Locking every active super admin stops two super admins from deleting each other at the same moment.
                $activeSuperAdminIds = User::query()
                    ->role(StaffRole::SuperAdmin->value)
                    ->where('status', UserStatus::Active)
                    ->lockForUpdate()
                    ->pluck('id');

                if ($activeSuperAdminIds->all() === [$user->id]) {
                    throw ValidationException::withMessages(['user' => __('admin.last_super_admin')]);
                }

                if ($this->isInHistory($user)) {
                    throw $this->hasHistory();
                }

                try {
                    if ($user->businessProfile !== null) {
                        $this->deleteBusinessProfile->handle($user->businessProfile);
                    }

                    if ($user->tayarProfile !== null) {
                        $this->deleteTayarProfile->handle($user->tayarProfile);
                    }
                } catch (ValidationException) {
                    // History that landed since the check above is reported on the user, not on a profile.
                    throw $this->hasHistory();
                }

                $this->deleteUnusedWallets->handle($user->id);
                $user->tokens()->delete();
                $user->deleteWithFilesAfterCommit();
            }, self::MAX_ATTEMPTS);
        } catch (QueryException $exception) {
            // An order, a wallet transaction or a staff decision saved at the same moment holds the foreign key.
            if (! in_array((string) $exception->getCode(), self::FOREIGN_KEY_VIOLATIONS, true)) {
                throw $exception;
            }

            throw $this->hasHistory();
        }
    }

    private function hasHistory(): ValidationException
    {
        return ValidationException::withMessages(['user' => __('admin.user_has_history')]);
    }

    private function isInHistory(User $user): bool
    {
        $orderColumns = ['sender_id', 'receiver_user_id', 'tayar_id', 'cancelled_by', 'cancel_fee_owed_to_tayar_id'];

        return Order::withTrashed()->whereAny($orderColumns, '=', $user->id)->exists()
            || OrderOffer::query()->where('tayar_id', $user->id)->exists()
            || OrderStatusHistory::query()->where('changed_by', $user->id)->exists()
            || OrderRating::query()->whereAny(['rater_id', 'rated_user_id', 'comment_hidden_by'], '=', $user->id)->exists()
            || WalletTransaction::query()->whereHas('wallet', fn ($wallets) => $wallets->where('user_id', $user->id))->exists()
            || WalletPosting::query()->where('created_by', $user->id)->exists()
            || StaffNotification::query()->where('created_by', $user->id)->exists()
            || BusinessProfile::query()->where('reviewed_by', $user->id)->exists()
            || TayarProfile::query()->where('reviewed_by', $user->id)->exists()
            || TayarReview::query()->where('reviewed_by', $user->id)->exists()
            || User::query()->where('id_reviewed_by', $user->id)->exists();
    }
}
