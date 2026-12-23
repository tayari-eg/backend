<?php

namespace App\Domains\Accounts\Actions;

use App\Domains\Accounts\Models\BusinessProfile;
use App\Domains\Orders\Models\Order;
use App\Domains\Wallet\Actions\DeleteUnusedWalletsAction;
use App\Domains\Wallet\Enums\WalletType;
use App\Domains\Wallet\Models\WalletTransaction;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeleteBusinessProfileAction
{
    /**
     * SQLSTATE codes for a foreign key violation on MySQL (23000) and PostgreSQL (23503).
     */
    private const array FOREIGN_KEY_VIOLATIONS = ['23000', '23503'];

    /**
     * A deadlock is tried again.
     */
    private const int MAX_ATTEMPTS = 3;

    public function __construct(private DeleteUnusedWalletsAction $deleteUnusedWallets) {}

    /**
     * Deletes the profile with its links and documents; the account stays and can create a new profile.
     *
     * @throws ValidationException (errors.business_profile) when the business has sent an order or has wallet transactions
     */
    public function handle(BusinessProfile $profile): void
    {
        try {
            DB::transaction(function () use ($profile): void {
                // Creating an order needs a shared lock on its sender, so none can be created while this row is locked.
                User::query()->lockForUpdate()->findOrFail($profile->user_id);
                $profile = BusinessProfile::query()->lockForUpdate()->findOrFail($profile->id);

                $hasHistory = Order::withTrashed()->where('sender_id', $profile->user_id)->exists()
                    || WalletTransaction::query()->whereHas('wallet', fn ($wallets) => $wallets
                        ->where('user_id', $profile->user_id)
                        ->where('type', WalletType::Business))->exists();

                if ($hasHistory) {
                    throw $this->hasHistory();
                }

                // Checked again under the wallet lock, for a posting that landed since the check above.
                if (! $this->deleteUnusedWallets->handle($profile->user_id, WalletType::Business)) {
                    throw $this->hasHistory();
                }

                $profile->deleteWithFilesAfterCommit();
            }, self::MAX_ATTEMPTS);
        } catch (QueryException $exception) {
            // An order or a wallet transaction saved at the same moment holds the foreign key.
            if (! in_array((string) $exception->getCode(), self::FOREIGN_KEY_VIOLATIONS, true)) {
                throw $exception;
            }

            throw $this->hasHistory();
        }
    }

    private function hasHistory(): ValidationException
    {
        return ValidationException::withMessages(['business_profile' => __('admin.business_profile_has_history')]);
    }
}
