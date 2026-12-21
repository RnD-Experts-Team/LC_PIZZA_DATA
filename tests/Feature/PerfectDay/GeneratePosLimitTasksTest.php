<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskTrigger;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\TestCase;
use Tests\Concerns\HasYesterdayNumbers;
use Tests\Concerns\SetsUpPerfectDayCommands;

/** pos_limit: once yesterday's numbers land, a task only when the number missed its limit. Now is 2026-12-03 09:00 Chicago. */
class GeneratePosLimitTasksTest extends TestCase
{
    use HasYesterdayNumbers, SetsUpPerfectDayCommands;

    private const STORE = '03795-00001';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPerfectDayCommands();
        $this->setUpYesterdayNumbers();
        $this->store();
        Carbon::setTestNow('2026-12-03 15:00:00');
    }

    private function generate(): void
    {
        $this->artisan('tasks:generate')->assertSuccessful();
    }

    private function limit(string $metric, string $comparison, float $limit): TaskTrigger
    {
        return $this->trigger($this->template(), 'pos_limit', ['metric' => $metric, 'comparison' => $comparison, 'limit_value' => $limit, 'offset_minutes' => 30, 'late_after_minutes' => 60]);
    }

    public function test_a_missed_limit_makes_one_task_once_the_day_lands(): void
    {
        $trigger = $this->limit('over_short', 'either_way', 5);

        $this->generate();
        $this->assertCount(0, $this->instances(), 'yesterday has not landed: wait');

        $this->day(self::STORE, '2026-12-02', ['over_short' => -12.4]);
        $this->generate();
        $this->generate();

        $task = $this->instances()->sole();
        $this->assertSame(['pos_limit', '2026-12-02', 'pos_limit:over_short:2026-12-02', '2026-12-03'], [$task->source_type, $task->source_ref, $task->occurrence_key, $task->business_date->toDateString()]);
        $this->assertSame(['over_short', 'either_way', 5.0, -12.4], [$task->limit_metric, $task->limit_comparison, $task->limit_value, $task->limit_actual]);
        $this->assertSame($this->at('2026-12-03 15:30'), $task->due_at->toDateTimeString());

        // Saving the triggers again (new ids) does not make a second one.
        $replacement = $trigger->replicate();
        $trigger->delete();
        $replacement->save();
        $this->generate();
        $this->assertCount(1, $this->instances());
    }

    public function test_inside_the_limit_or_no_number_makes_nothing(): void
    {
        $this->limit('over_short', 'either_way', 5);
        $this->limit('waste_percent', 'above', 2);
        $this->limit('portal_on_time_rate', 'below', 90);
        // -4.99 is inside ±5; no sales and no portal orders give no number.
        $this->day(self::STORE, '2026-12-02', ['over_short' => -4.99, 'net_sales' => 0, 'portal_used_orders' => 0, 'portal_on_time_rate' => 0]);
        $this->waste(self::STORE, '2026-12-02', 10, 3);

        $this->generate();

        $this->assertCount(0, $this->instances());
    }

    public function test_waste_comes_from_waste_hot_and_counts_from_the_summary(): void
    {
        $this->limit('waste_cost', 'above', 50);
        $this->limit('waste_percent', 'above', 2);
        $this->limit('refunded_orders', 'above', 3);
        $this->limit('portal_on_time_rate', 'below', 90);
        $this->day(self::STORE, '2026-12-02', ['net_sales' => 2000, 'refunded_orders' => 3, 'portal_used_orders' => 40, 'portal_on_time_rate' => 87.5]);
        $this->day('03795-00002', '2026-12-02', ['net_sales' => 10]);
        $this->waste(self::STORE, '2026-12-02', 12.5, 4);
        $this->waste(self::STORE, '2026-12-02', 3, 1);
        $this->waste(self::STORE, '2026-12-01', 99, 9);
        $this->waste('03795-00002', '2026-12-02', 99, 9);

        $this->generate();

        // Waste 53.00 (above 50) and 2.65 % of sales; 3 refunds is not above 3; portal 87.5 % is below 90.
        $made = $this->instances()->mapWithKeys(fn ($t) => [$t->limit_metric => $t->limit_actual])->sortKeys()->all();
        $this->assertSame(['portal_on_time_rate' => 87.5, 'waste_cost' => 53.0, 'waste_percent' => 2.65], $made);
    }
}
