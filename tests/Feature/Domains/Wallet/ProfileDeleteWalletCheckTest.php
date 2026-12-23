<?php

namespace Tests\Feature\Domains\Wallet;

use App\Domains\Accounts\Actions\DeleteBusinessProfileAction;
use App\Domains\Accounts\Models\BusinessProfile;
use App\Domains\Tayars\Actions\DeleteTayarProfileAction;
use App\Domains\Tayars\Models\TayarProfile;
use App\Domains\Wallet\Models\Wallet;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProfileDeleteWalletCheckTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, bool}>
     */
    public static function cases(): array
    {
        return [
            'business, transaction after the first check' => ['business', true],
            'business, balance without a transaction' => ['business', false],
            'tayar, transaction after the first check' => ['tayar', true],
            'tayar, balance without a transaction' => ['tayar', false],
        ];
    }

    /**
     * Runs the callback once, right after the first history check on the wallet transactions.
     */
    private function afterTheFirstCheck(Closure $callback): void
    {
        $hasRun = false;
        DB::listen(function (QueryExecuted $query) use ($callback, &$hasRun): void {
            if (! $hasRun && str_starts_with($query->sql, 'select exists') && str_contains($query->sql, 'wallet_transactions')) {
                $hasRun = true;
                $callback();
            }
        });
    }

    #[DataProvider('cases')]
    public function test_a_wallet_used_after_the_first_check_keeps_the_profile_and_its_files(string $side, bool $withTransaction): void
    {
        Storage::fake('local');
        [$profile, $wallet, $delete, $error] = $side === 'business'
            ? [$profile = BusinessProfile::factory()->create(), Wallet::factory()->business()->create(['user_id' => $profile->user_id]), DeleteBusinessProfileAction::class, ['business_profile' => [__('admin.business_profile_has_history')]]]
            : [$profile = $this->onlineTayar(30.0, 31.2), Wallet::factory()->create(['user_id' => $profile->user_id]), DeleteTayarProfileAction::class, ['tayar_profile' => [__('admin.tayar_has_history')]]];
        $profile->addMedia(UploadedFile::fake()->image('front.jpg'))->toMediaCollection('national_id_front');
        $this->afterTheFirstCheck(fn () => $withTransaction
            ? $this->postToWallet($wallet, '10.00')
            : $wallet->forceFill(['balance' => '5.00'])->save());

        try {
            app($delete)->handle($profile);
            $this->fail('The delete was expected to be refused.');
        } catch (ValidationException $exception) {
            $this->assertSame($error, $exception->errors());
        }

        $this->assertModelExists($profile);
        $this->assertModelExists($wallet);
        $this->assertDatabaseCount('media', 1);
        $this->assertCount(1, Storage::disk('local')->allFiles());

        if ($profile instanceof TayarProfile) {
            $this->assertTrue($profile->refresh()->is_online);
            $this->assertDatabaseCount('vehicles', 1);
            $this->assertDatabaseCount('tayar_work_sessions', 1);
        }
    }

    public function test_an_unused_wallet_does_not_stop_the_delete(): void
    {
        $profile = BusinessProfile::factory()->create();
        $wallet = Wallet::factory()->business()->create(['user_id' => $profile->user_id]);

        app(DeleteBusinessProfileAction::class)->handle($profile);

        $this->assertModelMissing($profile);
        $this->assertModelMissing($wallet);
    }
}
