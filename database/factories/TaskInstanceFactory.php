<?php

namespace Database\Factories;

use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TaskInstance>
 */
class TaskInstanceFactory extends Factory
{
    protected $model = TaskInstance::class;

    public function definition(): array
    {
        $due = now()->utc()->startOfMinute();

        return [
            'template_id' => TaskTemplate::factory(),
            'store_id' => '03795-00001',
            'business_date' => $due->toDateString(),
            'trigger_id' => null,
            'source_type' => 'calendar',
            'source_ref' => null,
            'occurrence_key' => 'cal:'.$due->toDateString().':'.Str::lower(Str::random(6)),
            'assignee_key' => 0,
            'appears_at' => $due->copy()->startOfDay(),
            'due_at' => $due,
            'late_at' => null,
            'status' => 'open',
        ];
    }

    public function done(): static
    {
        return $this->state(['status' => 'done', 'completed_at' => now()->utc()]);
    }
}
