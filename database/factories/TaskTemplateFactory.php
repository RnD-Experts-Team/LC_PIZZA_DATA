<?php

namespace Database\Factories;

use App\Models\PerfectDay\TaskTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TaskTemplate>
 */
class TaskTemplateFactory extends Factory
{
    protected $model = TaskTemplate::class;

    public function definition(): array
    {
        $name = fake()->unique()->words(3, true);

        return [
            'name' => Str::title($name),
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(5)),
            'category' => 'store',
            'description' => null,
            'tip' => null,
            'fill_mode' => 'store_once',
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    public function eachManager(): static
    {
        return $this->state(['fill_mode' => 'each_manager']);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
