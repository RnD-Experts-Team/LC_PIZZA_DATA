<?php

namespace Tests\Feature\Incentives;

use App\Models\Goal;
use App\Models\GoalMetric;
use App\Models\Incentives\IncAuditLog;
use Tests\Concerns\IncentivesTestSetup;
use Tests\IncentivesTestCase as TestCase;

/** Goals for all stores of a week, in the existing goals table. */
class GoalWeekTest extends TestCase
{
    use IncentivesTestSetup;

    private const PAST = '2026-11-10';
    private const FUTURE = '2027-01-05';

    private int $portal;
    private int $hnr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIncentives();
        $this->portal = GoalMetric::create(['name' => 'Portal %'])->id;
        $this->hnr = GoalMetric::create(['name' => 'HNR+ %'])->id;
    }

    public function test_save_many_goals_and_read_the_grid(): void
    {
        $this->putJson('/api/goals/week', ['week' => self::FUTURE, 'goals' => [
            ['store_id' => 'S1', 'goal_metric_id' => $this->portal, 'goal' => 90],
            ['store_id' => 'S2', 'goal_metric_id' => $this->portal, 'goal' => 88.5],
            ['store_id' => 'S1', 'goal_metric_id' => $this->hnr, 'goal' => 85],
        ]], $this->headers())->assertOk()->assertJsonPath('changed', 3);

        $grid = $this->getJson('/api/goals/week?week=' . self::FUTURE, $this->headers())->assertOk()->json();
        $this->assertEquals(88.5, collect($grid['stores'])->firstWhere('store_id', 'S2')['goals'][$this->portal]);
        $this->assertSame('2027-01-11', $grid['week_end']);
        $this->assertSame(3, Goal::query()->count());
        $this->assertSame(3, IncAuditLog::query()->where('subject', 'goal')->count());
    }

    public function test_after_the_week_starts_a_reason_is_required_and_logged(): void
    {
        $body = ['week' => self::PAST, 'goals' => [['store_id' => 'S1', 'goal_metric_id' => $this->portal, 'goal' => 90]]];
        $this->putJson('/api/goals/week', $body, $this->headers())->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->putJson('/api/goals/week', $body + ['reason' => 'late goals from ops'], $this->headers())->assertOk();
        $this->putJson('/api/goals/week', ['week' => self::PAST, 'reason' => 'typo', 'goals' => [['store_id' => 'S1', 'goal_metric_id' => $this->portal, 'goal' => 92]]], $this->headers())->assertOk();

        $changes = $this->getJson('/api/goals/changes?week=' . self::PAST, $this->headers())->assertOk()->json('changes');
        $this->assertCount(2, $changes);
        $this->assertSame('typo', $changes[0]['reason']);
        $this->assertEquals(90, $changes[0]['before']);
        $this->assertEquals(92, $changes[0]['after']);
    }

    public function test_bad_rows_save_nothing(): void
    {
        $this->putJson('/api/goals/week', ['week' => self::FUTURE, 'goals' => [
            ['store_id' => 'S1', 'goal_metric_id' => $this->portal, 'goal' => 90],
            ['store_id' => 'NOPE', 'goal_metric_id' => $this->portal, 'goal' => 90],
        ]], $this->headers())->assertStatus(422);
        $this->assertSame(0, Goal::query()->count());

        $this->putJson('/api/goals/week', ['week' => '2027-01-06', 'goals' => [['store_id' => 'S1', 'goal_metric_id' => $this->portal, 'goal' => 1]]], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('week');
    }

    public function test_null_deletes_and_copy_fills_only_empty_cells(): void
    {
        $this->putJson('/api/goals/week', ['week' => self::FUTURE, 'goals' => [
            ['store_id' => 'S1', 'goal_metric_id' => $this->portal, 'goal' => 90],
            ['store_id' => 'S2', 'goal_metric_id' => $this->portal, 'goal' => 80],
        ]], $this->headers())->assertOk();

        $next = '2027-01-12';
        $this->putJson('/api/goals/week', ['week' => $next, 'goals' => [['store_id' => 'S1', 'goal_metric_id' => $this->portal, 'goal' => 95]]], $this->headers())->assertOk();
        $this->postJson('/api/goals/copy', ['from' => self::FUTURE, 'to' => $next], $this->headers())->assertOk()->assertJsonPath('changed', 1);

        $grid = collect($this->getJson('/api/goals/week?week=' . $next, $this->headers())->json('stores'))->keyBy('store_id');
        $this->assertEquals(95, $grid['S1']['goals'][$this->portal]); // kept
        $this->assertEquals(80, $grid['S2']['goals'][$this->portal]); // copied

        $this->putJson('/api/goals/week', ['week' => $next, 'goals' => [['store_id' => 'S2', 'goal_metric_id' => $this->portal, 'goal' => null]]], $this->headers())
            ->assertOk()->assertJsonPath('changed', 1);
    }
}
