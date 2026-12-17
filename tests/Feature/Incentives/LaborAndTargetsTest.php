<?php

namespace Tests\Feature\Incentives;

use App\Models\DataOutboxEvent;
use App\Models\Goal;
use App\Models\GoalMetric;
use App\Models\Incentives\IncWeek;
use App\Models\UserStoreRole;
use App\Services\Incentives\EnteredValueService;
use App\Services\Incentives\HrLaborService;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\IncentivesTestSetup;
use Tests\IncentivesTestCase as TestCase;

/** Labor/OT (recalculation, HR source, pull), target notifications and the weekly commands. */
class LaborAndTargetsTest extends TestCase
{
    use IncentivesTestSetup;

    private const W = '2026-11-10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIncentives();
    }

    private function laborCard(array $labor, array $ot): void
    {
        $this->setScore(self::W, 'S1');
        $this->source[self::W]['S1']['lines']['labor'] = $labor;
        $this->source[self::W]['S1']['lines']['overtime_hours'] = $ot;
    }

    private function line(array $card, string $metric): array
    {
        return collect($card['lines'])->firstWhere('metric', $metric);
    }

    public function test_labor_and_overtime_points_follow_the_store_score_formulas(): void
    {
        $this->laborCard(['goal' => '18–21', 'actual' => 20, 'points' => 30], ['goal' => 10, 'actual' => 8, 'points' => 10]);
        $url = '/api/incentives/weeks/' . self::W . '/overrides';

        // 21.5 is 0.5 over the ceiling: 0.30 − 0.005×30 = 0.15 → 15 points (ReportsController::laborScore).
        $card = $this->postJson($url, ['store_id' => 'S1', 'reason' => 'labor from payroll', 'changes' => [
            ['metric' => 'labor', 'field' => 'actual', 'value' => 21.5],
        ]], $this->headers())->assertOk()->json();
        $this->assertEquals(15.0, $this->line($card, 'labor')['points']);
        $this->assertSame('specialist', $this->line($card, 'labor')['actual_source']);

        // 14 OT hours vs goal 10: 0.10 − 4/100 = 0.06 → 6 points (overtimeHoursScoreNew).
        $card = $this->postJson($url, ['store_id' => 'S1', 'reason' => 'ot correction', 'changes' => [
            ['metric' => 'overtime_hours', 'field' => 'actual', 'value' => 14],
        ]], $this->headers())->assertOk()->json();
        $this->assertEquals(6.0, $this->line($card, 'overtime_hours')['points']);
        $this->assertEquals(100 - 15 - 4, $card['score']);
    }

    public function test_hr_source_replaces_labor_and_blocks_publishing_when_missing(): void
    {
        config(['incentives.labor_source' => 'hr']);
        $this->laborCard(['goal' => '18–21', 'actual' => 19, 'points' => 30], ['goal' => 10, 'actual' => 0, 'points' => 10]);
        $this->person(90001, 'Rebecca');
        $this->assign(90001, self::W, 'S1');   // S1 takes part in the week

        $preview = $this->getJson('/api/incentives/weeks/' . self::W . '/preview', $this->headers())->assertOk()->json();
        $card = collect($preview['stores'])->firstWhere('store_id', 'S1');
        $this->assertContains('labor: no HR data', $card['missing']);
        $this->assertFalse($preview['can_publish']);

        $values = app(EnteredValueService::class);
        $values->save($values->keyId('labor_hr'), 'S1', self::W, 22, 'HR', null);
        $values->save($values->keyId('overtime_hr'), 'S1', self::W, 12, 'HR', null);

        $card = collect($this->getJson('/api/incentives/weeks/' . self::W . '/preview', $this->headers())->json('stores'))->firstWhere('store_id', 'S1');
        $this->assertSame([], $card['missing']);
        $this->assertEquals(22.0, $this->line($card, 'labor')['actual']);
        $this->assertSame('hr', $this->line($card, 'labor')['actual_source']);
        $this->assertEquals(0.0, $this->line($card, 'labor')['points']);           // 1 over: 0.30 − 0.30 = 0
        $this->assertEquals(8.0, $this->line($card, 'overtime_hours')['points']);  // 2 over: 0.10 − 0.02
    }

    public function test_pull_labor_saves_hr_numbers_and_keeps_the_specialists(): void
    {
        config(['incentives.hr.base_url' => 'http://hr.test', 'incentives.hr.secret' => 's3cret', 'incentives.hr.secret_header' => 'X-Secret-Key']);
        Http::fake(['hr.test/*' => Http::response(['week_start' => self::W, 'stores' => [
            ['store_number' => 'S1', 'labor_percent' => 21.3, 'overtime_hours' => 4.5],
            ['store_number' => 'S2', 'labor_percent' => 19.0, 'overtime_hours' => 0],
            ['store_number' => '7777', 'labor_percent' => 30, 'overtime_hours' => 1],
        ]])]);

        // The specialist already typed S2's labor: it must stay.
        $values = app(EnteredValueService::class);
        $values->save($values->keyId('labor_hr'), 'S2', self::W, 18.5, 'typed', 9);

        $this->artisan('incentives:pull-labor', ['--week' => self::W])->assertSuccessful();

        Http::assertSent(fn ($r) => $r->hasHeader('X-Secret-Key', 's3cret') && str_contains($r->url(), 'week_start=' . self::W));
        $this->assertEquals(21.3, $values->current($values->keyId('labor_hr'), 'S1', self::W));
        $this->assertEquals(4.5, $values->current($values->keyId('overtime_hr'), 'S1', self::W));
        $this->assertEquals(18.5, $values->current($values->keyId('labor_hr'), 'S2', self::W));
        $this->assertEquals(0.0, $values->current($values->keyId('overtime_hr'), 'S2', self::W));

        // Same numbers again: nothing new; the endpoint gives the same summary.
        $r = $this->postJson('/api/incentives/weeks/' . self::W . '/labor/refresh', [], $this->headers())->assertOk()->json();
        $this->assertSame(0, $r['saved']);
        $this->assertSame(['S2:labor'], $r['kept_specialist']);
        $this->assertSame(['7777'], $r['unknown_stores']);
    }

    public function test_pull_labor_fails_clearly_without_hr_address(): void
    {
        config(['incentives.hr.base_url' => '']);
        $this->postJson('/api/incentives/weeks/' . self::W . '/labor/refresh', [], $this->headers())
            ->assertStatus(502)->assertJsonPath('message', 'HR_LABOR_BASE_URL is not set: the HR project address is unknown.');
        $this->artisan('incentives:pull-labor', ['--week' => self::W])->assertFailed();
    }

    public function test_hr_store_numbers_map_to_data_store_ids(): void
    {
        $known = ['03795-00001', '03798-00001', '99001'];
        $this->assertSame('03795-00001', HrLaborService::resolveStore('3795', $known));
        $this->assertSame('03795-00001', HrLaborService::resolveStore('03795-00001', $known));
        $this->assertSame('99001', HrLaborService::resolveStore('99001', $known));
        $this->assertNull(HrLaborService::resolveStore('1234', $known));
    }

    public function test_saving_targets_tells_the_store_people_once_per_store(): void
    {
        $metric = GoalMetric::create(['name' => 'Portal %'])->id;
        $this->person(90001, 'Rebecca');
        $this->assign(90001, '2027-01-05', 'S1');

        $this->putJson('/api/goals/week', ['week' => '2027-01-05', 'goals' => [
            ['store_id' => 'S1', 'goal_metric_id' => $metric, 'goal' => 90],
            ['store_id' => 'S2', 'goal_metric_id' => $metric, 'goal' => 88],
        ]], $this->headers())->assertOk();

        $sent = DataOutboxEvent::query()->where('subject', 'like', 'notifications.%')->get()
            ->map(fn ($e) => collect(data_get($e->payload, 'data.users'))->pluck('id')->sort()->values()->all())->all();
        // S1: the store manager (500) + the person working there (90001); S2: the store manager.
        $this->assertEqualsCanonicalizing([[500, 90001], [500]], $sent);

        // Saving the same numbers again changes nothing and tells no one.
        $this->putJson('/api/goals/week', ['week' => '2027-01-05', 'goals' => [['store_id' => 'S1', 'goal_metric_id' => $metric, 'goal' => 90]]], $this->headers())->assertOk();
        $this->assertSame(2, DataOutboxEvent::query()->where('subject', 'like', 'notifications.%')->count());
    }

    public function test_remind_targets_and_prepare_week(): void
    {
        config(['incentives.specialist_user_ids' => [42]]);
        $ids = [];
        foreach (config('incentives.required_goal_metrics') as $name) {
            $ids[] = GoalMetric::create(['name' => $name])->id;
        }
        foreach ($ids as $id) {   // S1 complete, S2 has nothing
            Goal::create(['goal_metric_id' => $id, 'store_id' => 'S1', 'week_start_date' => '2027-01-05', 'week_end_date' => '2027-01-11', 'goal' => 1]);
        }

        $this->artisan('incentives:remind-targets', ['--week' => '2027-01-05'])->assertSuccessful()->expectsOutputToContain('S2');
        $note = DataOutboxEvent::query()->where('subject', 'like', 'notifications.%')->sole();
        $this->assertSame([42], collect(data_get($note->payload, 'data.users'))->pluck('id')->all());
        $this->assertStringContainsString('S2', data_get($note->payload, 'data.users.0.data.body'));

        $this->artisan('incentives:prepare-week', ['--week' => '2027-01-05'])->assertSuccessful();
        $this->assertSame('draft', IncWeek::query()->where('week_start', '2027-01-05')->value('status'));
        $this->artisan('incentives:prepare-week', ['--week' => '2027-01-05'])->expectsOutputToContain('already draft');
    }
}
