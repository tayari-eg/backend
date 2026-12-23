<?php

namespace App\Domains\Wallet\Actions;

use App\Domains\Wallet\Enums\WalletType;
use App\Domains\Wallet\Models\Wallet;
use Brick\Math\BigDecimal;

class DeleteUnusedWalletsAction
{
    /**
     * Deletes the user's wallets that never had a transaction, of one type or of every type, so the account can be
     * deleted. A wallet with transactions or a balance always stays; returns whether none stayed. Call it inside the
     * transaction that deletes the owner.
     */
    public function handle(int $userId, ?WalletType $type = null): bool
    {
        $wallets = Wallet::query()
            ->where('user_id', $userId)
            ->when($type !== null, fn ($query) => $query->where('type', $type))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        // Locking reads see a posting that committed after the caller's transaction took its snapshot.
        [$unused, $used] = $wallets->partition(fn (Wallet $wallet): bool => BigDecimal::of($wallet->balance)->isZero()
            && $wallet->transactions()->lockForUpdate()->first() === null);

        Wallet::query()->whereKey($unused->modelKeys())->delete();

        return $used->isEmpty();
    }
}
