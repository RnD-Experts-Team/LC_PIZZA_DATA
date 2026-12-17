<?php

namespace Tests\Feature\Incentives;

use App\Models\Goal;
use App\Models\GoalMetric;
use Tests\Concerns\IncentivesTestSetup;
use Tests\IncentivesTestCase as TestCase;

/** Goals as CSV: template, preview, save. */
class GoalImportTest extends TestCase
{
    use IncentivesTestSetup;

    private const FUTURE = '2027-01-05';

    private int $floor;
    private int $ceil;
    private int $portal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIncentives();
        $this->floor = GoalMetric::create(['name' => 'Labor Floor %'])->id;
        $this->ceil = GoalMetric::create(['name' => 'Labor Ceil %'])->id;
        $this->portal = GoalMetric::create(['name' => 'Portal %'])->id;
        Goal::create(['goal_metric_id' => $this->portal, 'store_id' => 'S1', 'week_start_date' => self::FUTURE, 'week_end_date' => '2027-01-11', 'goal' => 90]);
    }

    public function test_template_has_a_row_per_store_and_current_goals(): void
    {
        $res = $this->get('/api/goals/template.csv?week=' . self::FUTURE, $this->headers())->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $csv = $res->getContent();
        $lines = array_map('str_getcsv', explode("\n", trim(ltrim($csv, "\xEF\xBB\xBF"))));
        $this->assertSame(['store_id', 'Labor Floor %', 'Labor Ceil %', 'Portal %'], $lines[0]);
        $this->assertSame(['S1', '', '', '90'], $lines[1]);
        $this->assertSame('S2', $lines[2][0]);
    }

    public function test_preview_reports_every_problem_and_saves_nothing(): void
    {
        $r = $this->postJson('/api/goals/import?dry_run=1', ['week' => self::FUTURE, 'rows' => [
            ['store_id' => 'S1', 'Labor Floor %' => '22', 'Labor Ceil %' => '20'],
            ['store_id' => 'S9', 'Portal %' => '90'],
            ['store_id' => 'S2', 'Portal %' => 'abc', 'Speed %' => '5'],
            ['store_id' => 'S1', 'Portal %' => '91'],
        ]], $this->headers())->assertStatus(422)->json();

        $msgs = collect($r['errors'])->map(fn ($e) => "{$e['row']}|{$e['column']}")->all();
        $this->assertEqualsCanonicalizing(['2|Labor Floor %', '3|store_id', '4|Portal %', '4|speed %', '5|store_id'], $msgs);
        $this->assertFalse($r['saved']);
        $this->assertSame(1, Goal::query()->count());
    }

    public function test_save_only_changes_and_empty_cells_keep_goals(): void
    {
        $rows = [
            ['store_id' => 'S1', 'Labor Floor %' => '18', 'Labor Ceil %' => '21', 'Portal %' => '90'],   // portal unchanged
            ['store_id' => 'S2', 'Labor Floor %' => '', 'Portal %' => '88.5%'],
        ];
        $preview = $this->postJson('/api/goals/import?dry_run=1', ['week' => self::FUTURE, 'rows' => $rows], $this->headers())->assertOk()->json();
        $this->assertCount(3, $preview['changes']);
        $this->assertSame(1, Goal::query()->count());

        $this->postJson('/api/goals/import', ['week' => self::FUTURE, 'rows' => $rows], $this->headers())->assertOk()->assertJsonPath('saved', true);
        $this->assertSame(4, Goal::query()->count());
        $this->assertEquals(88.5, Goal::query()->where(['store_id' => 'S2', 'goal_metric_id' => $this->portal])->value('goal'));
    }

    public function test_after_the_week_starts_the_import_needs_a_reason(): void
    {
        $rows = [['store_id' => 'S1', 'Portal %' => '80']];
        $this->postJson('/api/goals/import', ['week' => '2026-11-10', 'rows' => $rows], $this->headers())->assertOk();  // default reason "CSV import"
        $this->assertEquals(80, Goal::query()->whereDate('week_start_date', '2026-11-10')->value('goal'));
    }
}
