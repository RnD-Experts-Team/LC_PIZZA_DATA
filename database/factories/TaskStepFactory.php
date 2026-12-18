<?php

namespace Database\Factories;

use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TaskStep>
 */
class TaskStepFactory extends Factory
{
    protected $model = TaskStep::class;

    public function definition(): array
    {
        $title = fake()->unique()->words(3, true);

        return [
            'template_id' => TaskTemplate::factory(),
            'position' => 1,
            'slug' => Str::slug($title).'-'.Str::lower(Str::random(5)),
            'title' => Str::ucfirst($title),
            'tip' => null,
            'answer_type' => 'none',
            'answer_required' => false,
            'proof_type' => 'none',
            'proof_required' => false,
            'proof_multiple' => false,
            'camera_tile' => null,
            'check_type' => null,
            'check_setting' => null,
        ];
    }
}
