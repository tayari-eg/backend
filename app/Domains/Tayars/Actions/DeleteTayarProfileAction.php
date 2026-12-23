<?php

namespace App\Domains\Tayars\Actions;

use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderOffer;
use App\Domains\Tayars\Models\TayarProfile;
use App\Domains\Tayars\Models\Vehicle;
use App\Domains\Wallet\Actions\DeleteUnusedWalletsAction;
use App\Domains\Wallet\Enums\WalletType;
use App\Domains\Wallet\Models\WalletTransaction;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeleteTayarProfileAction
{
    /**
     * SQLSTATE codes for a foreign key violation on MySQL (23000) and PostgreSQL (23503).
     */
    private const array FOREIGN_KEY_VIOLATIONS = ['23000', '23503'];

    /**
     * A deadlock is tried again; the locks are taken in the order SwitchAppModeAction takes them (tayar profile, user).
     */
    private const int MAX_ATTEMPTS = 3;

    public function __construct(private DeleteUnusedWalletsAction $deleteUnusedWallets) {}

    /**
     * Deletes the application with its vehicles, documents, reviews and work sessions; the account stays and can apply
     * again. A tayar who got the signup bonus has a wallet transaction, so is kept.
     *
     * @throws ValidationException (errors.tayar_profile) when the tayar was offered or took an order, or has wallet transactions
     */
    public function handle(TayarProfile $profile): void
    {
        try {
            DB::transaction(function () use ($profile): void {
                $profile = TayarProfile::query()->lockForUpdate()->findOrFail($profile->id);
                User::query()->lockForUpdate()->findOrFail($profile->user_id);

                $hasHistory = Order::withTrashed()->where('tayar_id', $profile->user_id)->exists()
                    || OrderOffer::query()->where('tayar_id', $profile->user_id)->exists()
                    || WalletTransaction::query()->whereHas('wallet', fn ($wallets) => $wallets
                        ->where('user_id', $profile->user_id)
                        ->where('type', WalletType::Tayar))->exists();

                if ($hasHistory) {
                    throw $this->hasHistory();
                }

                // The sessions hold a foreign key to the vehicles, and the profile one to its current session.
                $profile->forceFill(['is_online' => false, 'current_work_session_id' => null])->save();
                $profile->workSessions()->delete();
                $profile->vehicles()->get()->each(fn (Vehicle $vehicle) => $vehicle->deleteWithFilesAfterCommit());

                // Checked again under the wallet lock, for a posting that landed since the check above.
                if (! $this->deleteUnusedWallets->handle($profile->user_id, WalletType::Tayar)) {
                    throw $this->hasHistory();
                }

                $profile->deleteWithFilesAfterCommit();
            }, self::MAX_ATTEMPTS);
        } catch (QueryException $exception) {
            // An offer, an order or a wallet transaction saved at the same moment holds the foreign key.
            if (! in_array((string) $exception->getCode(), self::FOREIGN_KEY_VIOLATIONS, true)) {
                throw $exception;
            }

            throw $this->hasHistory();
        }
    }

    private function hasHistory(): ValidationException
    {
        return ValidationException::withMessages(['tayar_profile' => __('admin.tayar_has_history')]);
    }
}
