<?php

namespace Tests\Feature\Domains\Incentives;

use App\Domains\Incentives\Actions\DeleteTayarRankAction;
use App\Domains\Incentives\Models\TayarRank;
use Database\Seeders\TayarRankSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeleteTayarRankActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_ladder_cached_before_the_commit_is_forgotten_after_the_delete(): void
    {
        $this->seed(TayarRankSeeder::class);
        $before = TayarRank::ladder()->map->getAttributes()->all();
        // Runs after the model's own deleted hook: another request caches the ladder it still sees.
        TayarRank::deleted(fn () => cache()->forever('incentives:tayar-ranks:ladder', $before));

        app(DeleteTayarRankAction::class)->handle(TayarRank::query()->where('code', 'senior_captain')->firstOrFail());

        $this->assertNull(cache()->get('incentives:tayar-ranks:ladder'));
        $this->assertSame(['trainee', 'tayar', 'captain'], TayarRank::ladder()->pluck('code')->all());
    }
}
