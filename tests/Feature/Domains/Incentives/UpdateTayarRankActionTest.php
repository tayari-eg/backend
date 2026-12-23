<?php

namespace Tests\Feature\Domains\Incentives;

use App\Domains\Incentives\Actions\UpdateTayarRankAction;
use App\Domains\Incentives\Models\TayarRank;
use Database\Seeders\TayarRankSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class UpdateTayarRankActionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TayarRankSeeder::class);
    }

    private function rank(string $code): TayarRank
    {
        return TayarRank::query()->where('code', $code)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, list<string>>
     */
    private function errorsOf(TayarRank $rank, array $attributes): array
    {
        try {
            app(UpdateTayarRankAction::class)->handle($rank, $attributes);
        } catch (ValidationException $exception) {
            return $exception->errors();
        }

        $this->fail('The update was expected to be refused.');
    }

    public function test_the_thresholds_are_checked_again_against_the_current_neighbours(): void
    {
        $top = $this->rank('senior_captain');
        // Both landed after the request checked the thresholds.
        (new TayarRank)->forceFill(['code' => 'legend', 'level' => 5, 'name' => ['ar' => 'أسطورة', 'en' => 'Legend'], 'min_delivered_orders_30d' => 200, 'min_rating' => '4.90', 'color' => '#000000'])->save();
        TayarRank::query()->where('code', 'captain')->update(['min_delivered_orders_30d' => 140, 'min_rating' => '4.70']);

        $locale = app()->getLocale();
        $above = [__('admin.tayar_rank_above_next', ['rank' => $this->rank('legend')->getTranslation('name', $locale)])];
        $below = [__('admin.tayar_rank_below_previous', ['rank' => $this->rank('captain')->getTranslation('name', $locale)])];

        $this->assertSame(['min_delivered_orders_30d' => $above, 'min_rating' => $above], $this->errorsOf($top, ['min_delivered_orders_30d' => 201, 'min_rating' => '4.91']));
        $this->assertSame(['min_delivered_orders_30d' => $below, 'min_rating' => $below], $this->errorsOf($top, ['min_delivered_orders_30d' => 139, 'min_rating' => null]));
        $this->assertSame(150, $this->rank('senior_captain')->min_delivered_orders_30d);

        $updated = app(UpdateTayarRankAction::class)->handle($top, ['min_delivered_orders_30d' => 200, 'min_rating' => '4.7']);
        $this->assertSame([200, '4.70'], [$updated->min_delivered_orders_30d, $updated->min_rating]);
    }

    public function test_a_ladder_cached_before_the_commit_is_forgotten_after_it(): void
    {
        DB::transaction(function (): void {
            $before = TayarRank::ladder();
            app(UpdateTayarRankAction::class)->handle($this->rank('captain'), ['min_delivered_orders_30d' => 70]);
            // Another request caches the ladder it still sees.
            cache()->forever('incentives:tayar-ranks:ladder', $before->map->getAttributes()->all());
        });

        $this->assertSame(70, TayarRank::ladder()->firstWhere('code', 'captain')->min_delivered_orders_30d);
    }
}
