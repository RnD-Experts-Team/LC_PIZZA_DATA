<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskHelpItem;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskProof;
use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskStepChoice;
use App\Models\PerfectDay\TaskStepResult;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTemplateRole;
use App\Models\PerfectDay\TaskTrigger;
use App\Models\PerfectDay\TaskTriggerWeekDay;
use Illuminate\Foundation\Testing\TestCase;
use Tests\Concerns\MigratesPerfectDay;

class PerfectDayModelsTest extends TestCase
{
    use MigratesPerfectDay;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migratePerfectDay();
    }

    public function test_week_days_accessor_returns_sorted_integer_iso_days(): void
    {
        $trigger = TaskTrigger::factory()->create();
        foreach ([5, 2, 7] as $day) {
            TaskTriggerWeekDay::query()->create(['trigger_id' => $trigger->id, 'iso_day' => $day]);
        }

        $fresh = TaskTrigger::query()->find($trigger->id);

        $this->assertSame([2, 5, 7], $fresh->week_days);
        $this->assertSame([], TaskTrigger::factory()->create()->week_days);
    }

    public function test_template_relations_are_ordered_by_position(): void
    {
        $template = TaskTemplate::factory()->create();
        TaskTemplateRole::query()->create(['template_id' => $template->id, 'role_name' => 'Store Manager']);
        $second = TaskStep::factory()->create(['template_id' => $template->id, 'position' => 2]);
        $first = TaskStep::factory()->create(['template_id' => $template->id, 'position' => 1]);
        TaskStepChoice::query()->create(['step_id' => $first->id, 'position' => 2, 'label' => 'B']);
        TaskStepChoice::query()->create(['step_id' => $first->id, 'position' => 1, 'label' => 'A']);
        TaskHelpItem::query()->create(['template_id' => $template->id, 'position' => 2, 'kind' => 'link', 'label' => 'Two', 'url' => 'https://x.test/2']);
        TaskHelpItem::query()->create(['template_id' => $template->id, 'position' => 1, 'kind' => 'link', 'label' => 'One', 'url' => 'https://x.test/1']);
        TaskHelpItem::query()->create(['step_id' => $first->id, 'position' => 1, 'kind' => 'link', 'label' => 'Step help', 'url' => 'https://x.test/s']);

        $template = TaskTemplate::query()->with(['roles', 'steps.choices', 'helpItems'])->find($template->id);

        $this->assertSame([$first->id, $second->id], $template->steps->pluck('id')->all());
        $this->assertSame(['A', 'B'], $template->steps->first()->choices->pluck('label')->all());
        $this->assertSame(['One', 'Two'], $template->helpItems->pluck('label')->all());
        $this->assertSame(['Step help'], $first->helpItems->pluck('label')->all());
        $this->assertSame(['Store Manager'], $template->roles->pluck('role_name')->all());
    }

    public function test_instance_relations_and_result_scopes(): void
    {
        $template = TaskTemplate::factory()->create();
        $step = TaskStep::factory()->create(['template_id' => $template->id]);
        $trigger = TaskTrigger::factory()->create(['template_id' => $template->id]);
        $parent = TaskInstance::factory()->create(['template_id' => $template->id]);
        $instance = TaskInstance::factory()->create([
            'template_id' => $template->id, 'trigger_id' => $trigger->id, 'parent_instance_id' => $parent->id,
        ]);

        $old = TaskStepResult::query()->create([
            'instance_id' => $instance->id, 'step_id' => $step->id, 'user_id' => 1,
            'value_number' => 10, 'is_mistaken' => true, 'superseded_at' => now(),
        ]);
        $current = TaskStepResult::query()->create([
            'instance_id' => $instance->id, 'step_id' => $step->id, 'user_id' => 1,
            'value_number' => 12.5, 'corrected_from_id' => $old->id,
        ]);
        TaskProof::query()->create([
            'result_id' => $current->id, 'kind' => 'photo', 'disk' => 'local', 'file_path' => 'p/1.jpg',
            'original_name' => '1.jpg', 'mime_type' => 'image/jpeg', 'size' => 10,
        ]);

        $instance = TaskInstance::query()->find($instance->id);
        $current = TaskStepResult::query()->find($current->id);

        $this->assertSame($template->id, $instance->template->id);
        $this->assertSame([$step->id], $instance->steps->pluck('id')->all());
        $this->assertSame($parent->id, $instance->parent->id);
        $this->assertSame($trigger->id, $instance->trigger->id);
        $this->assertSame([$instance->id], $parent->followUps->pluck('id')->all());
        $this->assertSame([$current->id], $instance->results()->current()->pluck('id')->all());
        $this->assertSame([$old->id], $instance->results()->mistaken()->pluck('id')->all());
        $this->assertSame([$old->id], $current->mistakenVersions()->pluck('id')->all());
        $this->assertCount(1, $current->proofs);
        $this->assertSame('12.5000', $current->value_number);
    }

    public function test_instance_still_sees_its_template_and_steps_after_the_template_is_archived(): void
    {
        $instance = TaskInstance::factory()->create();
        TaskStep::factory()->create(['template_id' => $instance->template_id]);

        $instance->template->delete();

        $instance = TaskInstance::query()->find($instance->id);
        $this->assertNotNull($instance->template);
        $this->assertTrue($instance->template->trashed());
        $this->assertCount(1, $instance->steps);
    }
}
