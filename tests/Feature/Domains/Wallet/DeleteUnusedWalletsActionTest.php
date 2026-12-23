<?php

namespace Tests\Feature\Domains\Wallet;

use App\Domains\Wallet\Actions\DeleteUnusedWalletsAction;
use App\Domains\Wallet\Models\Wallet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeleteUnusedWalletsActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_an_empty_wallet_without_transactions_is_deleted(): void
    {
        $user = User::factory()->create();
        $empty = Wallet::factory()->create(['user_id' => $user->id]);
        $withBalance = Wallet::factory()->business()->create(['user_id' => $user->id]);
        $withBalance->forceFill(['balance' => '-5.00'])->save();
        $withTransactions = Wallet::factory()->create();
        $this->postToWallet($withTransactions, '10.00');
        $this->postToWallet($withTransactions, '-10.00');

        app(DeleteUnusedWalletsAction::class)->handle($user->id);
        app(DeleteUnusedWalletsAction::class)->handle($withTransactions->user_id);

        $this->assertModelMissing($empty);
        $this->assertModelExists($withBalance);
        $this->assertModelExists($withTransactions);
    }
}
