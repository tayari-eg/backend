<?php

namespace Tests\Feature\Domains\Incentives;

use App\Domains\Incentives\Actions\CreateTayarRankAction;
use App\Domains\Incentives\Models\TayarRank;
use Database\Seeders\TayarRankSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CreateTayarRankActionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TayarRankSeeder::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function attributes(array $overrides = []): array
    {
        return ['code' => 'legend', 'name' => ['ar' => 'أسطورة', 'en' => 'Legend'], 'min_delivered_orders_30d' => 200, 'min_rating' => '4.90', 'color' => '#000000', ...$overrides];
    }

    /**
     * @return array<string, list<string>>
     */
    private function errorsOf(array $attributes): array
    {
        try {
            app(CreateTayarRankAction::class)->handle($attributes);
        } catch (ValidationException $exception) {
            return $exception->errors();
        }

        $this->fail('The rank was expected to be refused.');
    }

    public function test_a_ladder_cached_before_the_commit_is_forgotten_after_it(): void
    {
        DB::transaction(function (): void {
            $before = TayarRank::ladder();
            app(CreateTayarRankAction::class)->handle($this->attributes());
            // Another request caches the ladder it still sees.
            cache()->forever('incentives:tayar-ranks:ladder', $before->map->getAttributes()->all());
        });

        $this->assertSame('legend', TayarRank::ladder()->last()->code);
    }

    public function test_the_thresholds_are_checked_again_against_the_current_top_rank(): void
    {
        app(CreateTayarRankAction::class)->handle($this->attributes());

        // Passed the request when 150 orders and 4.80 were the top.
        $this->assertSame(['min_delivered_orders_30d'], array_keys($this->errorsOf($this->attributes(['code' => 'late', 'min_delivered_orders_30d' => 160]))));
        $this->assertSame(['min_rating'], array_keys($this->errorsOf($this->attributes(['code' => 'late', 'min_rating' => null]))));
        $this->assertDatabaseCount('tayar_ranks', 5);
    }

    public function test_a_code_or_a_level_just_taken_is_a_validation_error(): void
    {
        $this->assertSame(['code'], array_keys($this->errorsOf($this->attributes(['code' => 'captain']))));

        // The level is taken between the lock and the insert.
        TayarRank::creating(function (TayarRank $rank): void {
            DB::table('tayar_ranks')->where('code', 'trainee')->update(['level' => $rank->level]);
        });

        $this->assertSame(['tayar_rank' => [__('admin.tayar_rank_just_added')]], $this->errorsOf($this->attributes()));
    }
}
