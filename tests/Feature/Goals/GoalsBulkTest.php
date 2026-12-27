<?php

namespace Tests\Feature\Goals;

use App\Models\Goal;
use App\Services\Goals\GoalScoreCache;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesAuthServer;

/**
 * GET /goals and POST /goals/bulk, and what keeps the store score right:
 * metrics the score reads can't be deleted, and saved goals forget the
 * remembered scores.
 *
 * Tests\TestCase migrates the MySQL connections; these build their three tables
 * on the in-memory sqlite connection, like ThrottleTest, so they run anywhere.
 */
class GoalsBulkTest extends TestCase
{
    use FakesAuthServer;

    private const A = '03795-00001';

    private const B = '03795-00017';

    private const OTHER = '03795-00099';

    private const SALES = 4;

    private const OVERTIME = 10;

    private const PORTAL = 11;

    private const FLOOR = 19;

    private const CEIL = 20;

    private const UPSELLING = 30;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('image_path')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('goal_metrics', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });
        Schema::create('goals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goal_metric_id')->constrained('goal_metrics')->cascadeOnDelete();
            $table->string('store_id');
            $table->date('week_start_date');
            $table->date('week_end_date');
            $table->decimal('goal', 15, 4);
            $table->timestamps();
            $table->unique(['goal_metric_id', 'store_id', 'week_start_date']);
        });

        foreach ([self::SALES => 'Sales', self::OVERTIME => 'Over-Time Hours', self::PORTAL => 'Portal', self::FLOOR => 'Labor Floor %', self::CEIL => 'Labor Ceil %', self::UPSELLING => 'Upselling'] as $id => $name) {
            \DB::table('goal_metrics')->insert(['id' => $id, 'name' => $name]);
        }

        $this->fakeAuthServer();
    }

    /** Saved as MySQL keeps a date column (Y-m-d); through the model sqlite would keep a time too. */
    private function goal(string $store, int $metric, string $start, float $goal, ?string $end = null): Goal
    {
        $id = \DB::table('goals')->insertGetId([
            'store_id' => $store,
            'goal_metric_id' => $metric,
            'week_start_date' => $start,
            'week_end_date' => $end ?? date('Y-m-d', strtotime($start.' +6 days')),
            'goal' => $goal,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Goal::query()->findOrFail($id);
    }

    /** @param  list<array<string, mixed>>  $goals */
    private function save(array $goals, ?array $stores = null): TestResponse
    {
        return $this->postJson('/api/goals/bulk', [
            'store_ids' => $stores ?? array_values(array_unique(array_column($goals, 'store_id'))),
            'goals' => $goals,
        ], $this->headers());
    }

    private function row(string $store, int $metric, string $week, mixed $goal): array
    {
        return ['store_id' => $store, 'goal_metric_id' => $metric, 'week_start_date' => $week, 'goal' => $goal];
    }

    // ── Read ──────────────────────────────────────────────────────────────

    public function test_many_stores_are_read_in_one_answer_with_no_pages(): void
    {
        $a = $this->goal(self::A, self::FLOOR, '2026-11-03', 20);
        $this->goal(self::A, self::CEIL, '2026-11-03', 24);
        $this->goal(self::B, self::UPSELLING, '2026-11-24', 359);
        $this->goal(self::OTHER, self::FLOOR, '2026-11-03', 20);
        $this->goal(self::A, self::FLOOR, '2026-12-01', 20);

        $response = $this->getJson('/api/goals?stores='.self::A.','.self::B.'&from=2026-11-03&to=2026-11-30', $this->headers())
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->assertSame([
            'id' => $a->id,
            'store_id' => self::A,
            'goal_metric_id' => self::FLOOR,
            'week_start_date' => '2026-11-03',
            'week_end_date' => '2026-11-09',
            'goal' => '20.0000',
        ], $response->json('data.0'));
        $this->assertArrayNotHasKey('metric', $response->json('data.0'));
        $this->assertArrayNotHasKey('current_page', $response->json());
    }

    public function test_a_goal_over_several_weeks_that_began_earlier_is_read_with_its_real_dates(): void
    {
        $this->goal(self::A, self::SALES, '2026-10-27', 10299, '2026-11-09');

        $this->getJson('/api/goals?stores='.self::A.'&from=2026-11-03&to=2026-11-30', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.0.week_start_date', '2026-10-27')
            ->assertJsonPath('data.0.week_end_date', '2026-11-09');
    }

    public function test_a_store_without_goals_is_no_error(): void
    {
        $this->getJson('/api/goals?stores='.self::A.'&from=2026-11-03&to=2026-11-30', $this->headers())
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    public function test_the_read_needs_stores_and_a_short_range(): void
    {
        $this->getJson('/api/goals?from=2026-11-03&to=2026-11-30', $this->headers())->assertStatus(422)->assertJsonValidationErrors('stores');
        $this->getJson('/api/goals?stores=,,&from=2026-11-03&to=2026-11-30', $this->headers())->assertStatus(422)->assertJsonValidationErrors('stores');
        $this->getJson('/api/goals?stores='.self::A.'&from=2026-11-30&to=2026-11-03', $this->headers())->assertStatus(422)->assertJsonValidationErrors('to');
        $this->getJson('/api/goals?stores='.self::A.'&from=2026-09-01&to=2026-11-30', $this->headers())->assertStatus(422)->assertJsonValidationErrors('to');

        $many = implode(',', array_map(fn (int $i): string => sprintf('03795-%05d', $i), range(1, 51)));
        $this->getJson("/api/goals?stores={$many}&from=2026-11-03&to=2026-11-30", $this->headers())->assertStatus(422)->assertJsonValidationErrors('stores');
    }

    public function test_pizzasys_is_asked_with_the_stores_of_the_read(): void
    {
        $this->getJson('/api/goals?stores='.self::A.','.self::B.'&from=2026-11-03&to=2026-11-30', $this->headers())->assertOk();

        Http::assertSent(fn (Request $r): bool => $r['path'] === '/api/goals'
            && $r['store_context']['query']['stores'] === self::A.','.self::B);
    }

    // ── Save ──────────────────────────────────────────────────────────────

    public function test_a_number_adds_or_changes_a_goal_and_null_removes_it(): void
    {
        $changed = $this->goal(self::A, self::CEIL, '2026-11-03', 22);
        $this->goal(self::B, self::OVERTIME, '2026-11-03', 25);

        $response = $this->save([
            $this->row(self::A, self::FLOOR, '2026-11-03', 20),
            $this->row(self::A, self::CEIL, '2026-11-03', 24),
            $this->row(self::B, self::OVERTIME, '2026-11-03', null),
            $this->row(self::B, self::PORTAL, '2026-11-03', null),
        ])->assertOk()->assertJsonPath('message', 'Goals saved.')->assertJsonCount(2, 'data');

        $this->assertSame(['2026-11-03', '2026-11-09', '20.0000'], [
            $response->json('data.0.week_start_date'), $response->json('data.0.week_end_date'), $response->json('data.0.goal'),
        ]);
        $this->assertSame($changed->id, $response->json('data.1.id'));
        $this->assertSame('24.0000', $response->json('data.1.goal'));
        $this->assertSame(2, Goal::query()->count());
        $this->assertFalse(Goal::query()->where('store_id', self::B)->exists());
    }

    public function test_zero_is_a_real_goal(): void
    {
        $this->save([$this->row(self::A, self::OVERTIME, '2026-11-03', 0)])->assertOk();

        $this->assertSame('0.0000', Goal::query()->sole()->goal);
    }

    public function test_sending_the_same_save_twice_changes_nothing(): void
    {
        $rows = [$this->row(self::A, self::FLOOR, '2026-11-03', 20), $this->row(self::A, self::CEIL, '2026-11-03', 24)];

        $first = $this->save($rows)->assertOk()->json('data');
        $second = $this->save($rows)->assertOk()->json('data');

        $this->assertSame(array_column($first, 'id'), array_column($second, 'id'));
        $this->assertSame(2, Goal::query()->count());
    }

    public function test_one_wrong_row_saves_nothing_and_every_wrong_row_is_told(): void
    {
        $this->save([
            $this->row(self::A, self::FLOOR, '2026-11-03', 20),
            $this->row(self::A, self::CEIL, '2026-11-04', 24),
            $this->row(self::A, 999, '2026-11-03', 1),
            $this->row(self::A, self::SALES, '2026-11-03', -1),
            ['store_id' => self::A, 'goal_metric_id' => self::PORTAL, 'week_start_date' => '2026-11-03'],
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Some goals are not valid.')
            ->assertJsonPath('errors', function (array $e): bool {
                $keys = array_keys($e);
                sort($keys);

                return $keys === ['goals.1.week_start_date', 'goals.2.goal_metric_id', 'goals.3.goal', 'goals.4.goal'];
            })
            ->assertJsonValidationErrors(['goals.1.week_start_date' => 'The week start must be a Tuesday (weeks run Tuesday to Monday).']);

        $this->assertSame(0, Goal::query()->count());
    }

    public function test_the_same_goal_twice_in_one_save_is_refused(): void
    {
        $this->save([
            $this->row(self::A, self::FLOOR, '2026-11-03', 20),
            $this->row(self::A, self::FLOOR, '2026-11-03', 21),
        ])->assertStatus(422)->assertJsonValidationErrors(['goals.1.goal']);

        $this->assertSame(0, Goal::query()->count());
    }

    public function test_a_percent_goal_is_at_most_100(): void
    {
        $this->save([$this->row(self::A, self::PORTAL, '2026-11-03', 101)])->assertStatus(422)->assertJsonValidationErrors(['goals.0.goal']);
        $this->save([$this->row(self::A, self::UPSELLING, '2026-11-03', 359)])->assertOk();
    }

    public function test_the_labor_floor_must_be_below_the_ceiling_also_against_the_saved_one(): void
    {
        $this->save([
            $this->row(self::A, self::FLOOR, '2026-11-03', 24),
            $this->row(self::A, self::CEIL, '2026-11-03', 24),
        ])->assertStatus(422)->assertJsonValidationErrors(['goals.0.goal', 'goals.1.goal']);

        $this->goal(self::A, self::CEIL, '2026-11-10', 24);
        $this->save([$this->row(self::A, self::FLOOR, '2026-11-10', 25)])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['goals.0.goal' => 'The labor floor must be lower than the labor ceiling.']);
        $this->save([$this->row(self::A, self::FLOOR, '2026-11-10', 20)])->assertOk();

        // Removing the ceiling leaves nothing to compare with.
        $this->save([$this->row(self::A, self::CEIL, '2026-11-10', null), $this->row(self::A, self::FLOOR, '2026-11-10', 30)])->assertOk();
    }

    public function test_a_week_inside_a_goal_over_several_weeks_is_refused(): void
    {
        $this->goal(self::A, self::SALES, '2026-10-27', 10299, '2026-11-09');

        $this->save([
            $this->row(self::A, self::SALES, '2026-11-03', 9000),
            $this->row(self::A, self::SALES, '2026-10-27', null),
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['goals.0.week_start_date' => 'This week is part of a goal from 2026-10-27 to 2026-11-09. Change or remove that goal first.'])
            ->assertJsonValidationErrors(['goals.1.week_start_date']);

        $this->assertSame('10299.0000', Goal::query()->sole()->goal);
    }

    public function test_every_store_of_the_rows_must_be_in_store_ids(): void
    {
        $this->save([$this->row(self::B, self::FLOOR, '2026-11-03', 20)], [self::A])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['goals.0.store_id' => 'This store is not in store_ids.']);

        $this->save([$this->row(self::A, self::FLOOR, '2026-11-03', 20)], [])->assertStatus(422)->assertJsonValidationErrors('store_ids');
    }

    public function test_pizzasys_is_asked_with_store_ids_and_its_refusal_saves_nothing(): void
    {
        $this->tokenAuthorized = false;

        $this->save([$this->row(self::A, self::FLOOR, '2026-11-03', 20)])->assertForbidden();

        $this->assertSame(0, Goal::query()->count());
        Http::assertSent(fn (Request $r): bool => $r['path'] === '/api/goals/bulk'
            && $r['store_context']['body']['store_ids'] === [self::A]);
    }

    public function test_at_most_2000_rows(): void
    {
        $rows = array_fill(0, 2001, $this->row(self::A, self::UPSELLING, '2026-11-03', 1));

        $this->save($rows)->assertStatus(422)->assertJsonValidationErrors('goals');
    }

    // ── The store score ───────────────────────────────────────────────────

    public function test_a_save_forgets_the_remembered_scores_of_its_weeks(): void
    {
        Cache::put(GoalScoreCache::weekScoresKey('2026-11-03'), ['old']);
        Cache::put(GoalScoreCache::weekScoresKey('2026-11-03', self::A), ['old']);
        Cache::put(GoalScoreCache::weekScoresKey('2026-11-10'), ['kept']);
        $version = GoalScoreCache::version();

        $this->save([$this->row(self::A, self::FLOOR, '2026-11-03', 20)])->assertOk();

        $this->assertNull(Cache::get(GoalScoreCache::weekScoresKey('2026-11-03')));
        $this->assertNull(Cache::get(GoalScoreCache::weekScoresKey('2026-11-03', self::A)));
        $this->assertSame(['kept'], Cache::get(GoalScoreCache::weekScoresKey('2026-11-10')));
        $this->assertNotSame($version, GoalScoreCache::version());
    }

    public function test_a_goal_changed_one_at_a_time_also_forgets_every_week_it_covers(): void
    {
        $goal = $this->goal(self::A, self::SALES, '2026-10-27', 10299, '2026-11-09');
        Cache::put(GoalScoreCache::weekScoresKey('2026-10-27'), ['old']);
        Cache::put(GoalScoreCache::weekScoresKey('2026-11-03'), ['old']);

        $this->putJson('/api/stores/'.self::A."/goals/{$goal->id}", ['goal' => 9000], $this->headers())->assertOk();

        $this->assertNull(Cache::get(GoalScoreCache::weekScoresKey('2026-10-27')));
        $this->assertNull(Cache::get(GoalScoreCache::weekScoresKey('2026-11-03')));
    }

    public function test_a_metric_the_score_reads_can_not_be_deleted(): void
    {
        $this->goal(self::A, self::FLOOR, '2026-11-03', 20);

        $this->deleteJson('/api/goal-metrics/'.self::FLOOR, [], $this->headers())
            ->assertStatus(422)
            ->assertJsonPath('message', 'The store score uses this goal metric, so it can not be deleted.');
        $this->assertSame(1, Goal::query()->count());

        $this->deleteJson('/api/goal-metrics/'.self::UPSELLING, [], $this->headers())->assertOk();
    }
}
