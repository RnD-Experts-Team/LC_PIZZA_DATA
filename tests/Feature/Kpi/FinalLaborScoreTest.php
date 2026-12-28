<?php

namespace Tests\Feature\Kpi;

use App\Models\Goal;
use App\Models\GoalMetric;
use App\Models\NonNegotiableReport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\PerfectDay\ApiTestCase;

/** The real store score, from its own tables, with final labor read from Hiring. */
class FinalLaborScoreTest extends ApiTestCase
{
    private const WEEK = '2026-11-17';

    /** What Hiring answers: store => week => percent. */
    private array $labor = [];

    private int $hiringStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['services.hiring.base_url' => 'http://hiring.test', 'services.hiring.secret_key' => 'shared']);
        Http::fake(['hiring.test/*' => fn () => Http::response(['by_store' => $this->labor], $this->hiringStatus)]);

        // Its migration is MySQL only; these are the columns the score reads.
        Schema::connection('aggregation')->drop('daily_store_summary');
        Schema::connection('aggregation')->create('daily_store_summary', function (Blueprint $table) {
            $table->string('franchise_store');
            $table->date('business_date');
            foreach (['royalty_obligation', 'hnr_transactions', 'hnr_broken_promises', 'portal_eligible_orders', 'portal_used_orders', 'portal_on_time_orders'] as $column) {
                $table->decimal($column, 12, 2)->default(0);
            }
        });
        $this->artisan('migrate', ['--realpath' => true, '--force' => true, '--path' => array_map(database_path(...), [
            'migrations/2026_05_21_000001_create_goal_metrics_table.php',
            'migrations/2026_05_21_000002_create_goals_table.php',
            'migrations/2026_06_12_213616_create_non_negotiable_reports_table.php',
            'migrations/2026_06_16_132130_create_transfer_in_outs_table.php',
            'migrations/2026_06_16_133248_create_inventory_orders_table.php',
            'migrations/2026_09_02_000001_create_hnr_plus_items_table.php',
            'migrations/2026_12_23_000001_create_goer_reviews_tables.php',
            'migrations/2026_12_23_100000_create_kpi_tables.php',
            'migrations/2026_12_28_100000_add_lc_audits_to_kpi.php',
        ])])->assertExitCode(0);

        for ($day = CarbonImmutable::parse(self::WEEK)->subWeeks(6); $day->lte(CarbonImmutable::parse(self::WEEK)->addDays(6)); $day = $day->addDay()) {
            DB::connection('aggregation')->table('daily_store_summary')->insert([
                'franchise_store' => self::STORE, 'business_date' => $day->toDateString(), 'royalty_obligation' => 1000,
            ]);
        }

        foreach ([19 => ['Labor Floor %', 19], 20 => ['Labor Ceil %', 24]] as $id => [$name, $goal]) {
            GoalMetric::unguarded(fn () => GoalMetric::query()->create(['id' => $id, 'name' => $name]));
            Goal::query()->create([
                'goal_metric_id' => $id, 'store_id' => self::STORE, 'goal' => $goal,
                'week_start_date' => self::WEEK, 'week_end_date' => '2026-11-23',
            ]);
        }
    }

    private function week(): array
    {
        Cache::flush();

        $weeks = $this->getJson('/api/stores/'.self::STORE.'/kpi/2026/12', $this->headers())->assertOk()->json('store.weeks');

        return collect($weeks)->firstWhere('week_start', self::WEEK);
    }

    private function laborLine(array $week): array
    {
        return collect($week['lines'])->firstWhere('key', 'labor');
    }

    public function test_the_labor_line_uses_hirings_final_labor_and_the_score_is_summed_again(): void
    {
        $estimate = $this->week();
        $this->assertFalse($estimate['has_final_labor']);
        $this->assertEquals(0, $this->laborLine($estimate)['score'], 'no labor entered: 0% is far under the floor');

        // 0.5 points over the 24% ceiling costs half of the 30.
        $this->labor = [self::STORE => [self::WEEK => 24.5]];
        $final = $this->week();
        $this->assertTrue($final['has_final_labor']);
        $this->assertEquals([15, 24.5], [$this->laborLine($final)['score'], $this->laborLine($final)['actual_percent']]);
        $this->assertEquals($estimate['score'] + 15, $final['score']);
        $this->assertEquals(array_sum(array_column($final['lines'], 'score')), $final['score']);

        // The penalty still comes off, and never below 0.
        NonNegotiableReport::unguarded(fn () => NonNegotiableReport::query()->create(['store_number' => self::STORE, 'date' => '2026-11-18', 'action' => 'Downtime']));
        $this->assertEquals(max(0, $final['score'] - 25), $this->week()['score']);

        Http::assertSent(fn ($r) => str_starts_with($r->url(), 'http://hiring.test/api/v1/labor/weekly') && $r->hasHeader('X-Secret-Key', 'shared'));
    }

    public function test_business_reports_shows_the_same_score_as_the_kpi(): void
    {
        $this->labor = [self::STORE => [self::WEEK => 22]];
        $kpi = $this->week()['score'];

        $this->postJson('/api/reports/business/store-score', ['start_date' => self::WEEK, 'end_date' => '2026-11-23', 'stores' => [self::STORE]], $this->headers())
            ->assertOk()->assertJsonPath('by_store.'.self::STORE.'.weeks.'.self::WEEK.'.score', $kpi);
    }

    public function test_a_period_is_one_call_to_hiring_shared_by_every_store(): void
    {
        $this->getJson('/api/stores/'.self::STORE.'/kpi/2026/12', $this->headers())->assertOk()->assertJsonPath('final_labor_unavailable', false);
        $this->getJson('/api/stores/'.self::OTHER_STORE.'/kpi/2026/12', $this->headers())->assertOk();
        $this->getJson('/api/kpi/2026/12', $this->headers())->assertOk();

        $calls = Http::recorded(fn ($request): bool => str_starts_with($request->url(), 'http://hiring.test/'));
        $this->assertCount(1, $calls);
        $this->assertSame(['start_date' => '2026-11-03', 'end_date' => '2026-11-30'], $calls->first()[0]->data());
    }

    public function test_when_hiring_does_not_answer_the_estimate_is_shown_and_marked_until_it_does(): void
    {
        $estimate = $this->week();
        $this->labor = [self::STORE => [self::WEEK => 22]];
        $this->hiringStatus = 429;

        $week = $this->week();
        $this->assertTrue($week['final_labor_unavailable']);
        $this->assertFalse($week['has_final_labor']);
        $this->assertEquals($estimate['score'], $week['score']);

        // Hiring is left alone for a minute, then the score corrects itself.
        $this->hiringStatus = 200;
        $url = '/api/stores/'.self::STORE.'/kpi/2026/12';
        $this->getJson($url, $this->headers())->assertJsonPath('final_labor_unavailable', true);
        $this->travel(61)->seconds();
        $weeks = $this->getJson($url, $this->headers())->assertJsonPath('final_labor_unavailable', false)->json('store.weeks');
        $this->assertEquals($estimate['score'] + 30, collect($weeks)->firstWhere('week_start', self::WEEK)['score']);

        config(['services.hiring.base_url' => null]);
        $this->assertTrue($this->week()['final_labor_unavailable'], 'nor does a missing setting stop the page');
    }
}
