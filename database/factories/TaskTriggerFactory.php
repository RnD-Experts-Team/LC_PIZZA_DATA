<?php

namespace Database\Factories;

use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTrigger;
use App\Models\PerfectDay\TaskTriggerWeekDay;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaskTrigger>
 */
class TaskTriggerFactory extends Factory
{
    protected $model = TaskTrigger::class;

    public function definition(): array
    {
        return [
            'template_id' => TaskTemplate::factory(),
            'store_id' => '03795-00001',
            'type' => 'calendar',
            'offset_minutes' => 0,
            'appear_before_minutes' => 0,
            'late_after_minutes' => null,
            'frequency_type' => 'daily',
            'interval' => 1,
            'month_day' => null,
            'week_of_month' => null,
            'week_day' => null,
            'year_month' => null,
            'due_time' => null,
            'due_day_offset' => 0,
            'due_zone' => 'store',
            'busy_days' => 'any',
            'starts_at' => '2026-01-01',
            'ends_at' => null,
            'is_active' => true,
        ];
    }

    public function weekly(array $isoDays, int $interval = 1): static
    {
        return $this
            ->state(['frequency_type' => 'weekly', 'interval' => $interval])
            ->afterCreating(function (TaskTrigger $trigger) use ($isoDays) {
                foreach ($isoDays as $day) {
                    TaskTriggerWeekDay::query()->create(['trigger_id' => $trigger->id, 'iso_day' => $day]);
                }
                $trigger->unsetRelation('weekDays');
            });
    }

    public function monthlyNth(int $weekOfMonth, int $isoDay, int $interval = 1): static
    {
        return $this->state([
            'frequency_type' => 'monthly',
            'interval' => $interval,
            'week_of_month' => $weekOfMonth,
            'week_day' => $isoDay,
        ]);
    }
}
