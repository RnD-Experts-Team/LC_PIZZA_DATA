<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskTrigger;
use App\Services\DataEntry\ScheduleEvaluationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\TestCase;
use Tests\Concerns\MigratesPerfectDay;

/** ScheduleEvaluationService on a TaskTrigger, as it works on a KeyStoreRule. */
class ScheduleEvaluationTaskTriggerTest extends TestCase
{
    use MigratesPerfectDay;

    private ScheduleEvaluationService $schedule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migratePerfectDay();
        $this->schedule = new ScheduleEvaluationService();
    }

    private function due(TaskTrigger $trigger, string $date): bool
    {
        return $this->schedule->isDueOnDate($trigger->fresh(), Carbon::parse($date));
    }

    public function test_daily_with_interval_and_window(): void
    {
        $trigger = TaskTrigger::factory()->create([
            'frequency_type' => 'daily', 'interval' => 2, 'starts_at' => '2026-12-01', 'ends_at' => '2026-12-09',
        ]);

        $this->assertTrue($this->due($trigger, '2026-12-01'));
        $this->assertFalse($this->due($trigger, '2026-12-02'));
        $this->assertTrue($this->due($trigger, '2026-12-03'));
        $this->assertTrue($this->due($trigger, '2026-12-09'));
        $this->assertFalse($this->due($trigger, '2026-12-11'), 'past ends_at');
        $this->assertFalse($this->due($trigger, '2026-11-29'), 'before starts_at');
        $this->assertFalse($this->schedule->inWindow($trigger->fresh(), Carbon::parse('2026-12-10')));
    }

    public function test_weekly_uses_the_tuesday_week_start_and_the_child_week_days(): void
    {
        // Start Tuesday 2026-12-01, every second week.
        $tuesdayFriday = TaskTrigger::factory()->weekly([2, 5], 2)->create(['starts_at' => '2026-12-01']);

        $this->assertTrue($this->due($tuesdayFriday, '2026-12-01'));
        $this->assertTrue($this->due($tuesdayFriday, '2026-12-04'));
        $this->assertFalse($this->due($tuesdayFriday, '2026-12-02'), 'not a chosen weekday');
        $this->assertFalse($this->due($tuesdayFriday, '2026-12-08'), 'odd week');
        $this->assertTrue($this->due($tuesdayFriday, '2026-12-15'));

        // A Monday belongs to the week that began the Tuesday before it, so the
        // Monday after the first Tuesday is still week 0 (ISO Monday weeks would
        // call it week 1).
        $monday = TaskTrigger::factory()->weekly([1], 2)->create(['starts_at' => '2026-12-01']);

        $this->assertTrue($this->due($monday, '2026-12-07'));
        $this->assertFalse($this->due($monday, '2026-12-14'));
        $this->assertTrue($this->due($monday, '2026-12-21'));

        // No week days chosen: never due.
        $none = TaskTrigger::factory()->weekly([])->create();
        $this->assertFalse($this->due($none, '2026-12-01'));
    }

    public function test_monthly_nth_weekday_last_weekday_and_fixed_day(): void
    {
        // December 2026 starts on a Tuesday.
        $secondTuesday = TaskTrigger::factory()->monthlyNth(2, 2)->create();
        $this->assertTrue($this->due($secondTuesday, '2026-12-08'));
        $this->assertFalse($this->due($secondTuesday, '2026-12-01'));
        $this->assertFalse($this->due($secondTuesday, '2026-12-15'));

        $lastFriday = TaskTrigger::factory()->monthlyNth(-1, 5)->create();
        $this->assertTrue($this->due($lastFriday, '2026-12-25'));
        $this->assertFalse($this->due($lastFriday, '2026-12-18'));
        $this->assertTrue($this->due($lastFriday, '2026-11-27'));

        $fixed = TaskTrigger::factory()->create(['frequency_type' => 'monthly', 'month_day' => 15]);
        $this->assertTrue($this->due($fixed, '2026-12-15'));
        $this->assertFalse($this->due($fixed, '2026-12-14'));

        // Every second month from October: December yes, November no.
        $everyOther = TaskTrigger::factory()->monthlyNth(2, 2, 2)->create(['starts_at' => '2026-10-01']);
        $this->assertTrue($this->due($everyOther, '2026-12-08'));
        $this->assertFalse($this->due($everyOther, '2026-11-10'));
    }

    public function test_monthly_any_day_is_never_due_and_yearly_works(): void
    {
        $anyDay = TaskTrigger::factory()->create(['frequency_type' => 'monthly', 'interval' => 1])->fresh();
        $this->assertFalse($this->schedule->isDueOnDate($anyDay, Carbon::parse('2026-12-20')));

        $yearly = TaskTrigger::factory()->create(['frequency_type' => 'yearly', 'year_month' => 12, 'month_day' => 3]);
        $this->assertTrue($this->due($yearly, '2026-12-03'));
        $this->assertFalse($this->due($yearly, '2026-12-04'));
    }
}
