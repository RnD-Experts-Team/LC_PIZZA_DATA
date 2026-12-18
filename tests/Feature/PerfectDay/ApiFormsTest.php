<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskApproval;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskStepChoice;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTrigger;
use App\Models\Store;
use Illuminate\Support\Facades\Http;

/** The "Something happened" forms: store and shift answers, one-type reports, global approvers, report subjects. */
class ApiFormsTest extends ApiTestCase
{
    private function reportTemplate(array $attributes = []): TaskTemplate
    {
        $template = $this->template($attributes);
        TaskTrigger::query()->create([
            'template_id' => $template->id, 'store_id' => self::STORE, 'type' => 'report_it', 'offset_minutes' => 0,
            'appear_before_minutes' => 0, 'interval' => 1, 'due_day_offset' => 0, 'due_zone' => 'store', 'busy_days' => 'any',
            'starts_at' => '2026-12-01', 'is_active' => true,
        ]);

        return $template;
    }

    private function file(TaskTemplate $template, array $body = []): TaskInstance
    {
        $id = $this->sendApi('POST', 'stores/'.self::STORE.'/tasks/report', ['template_id' => $template->id] + $body)->assertCreated()->json('id');

        return TaskInstance::query()->findOrFail($id);
    }

    private function save(TaskInstance $task, TaskStep $step, array $body)
    {
        return $this->sendApi('POST', 'stores/'.self::STORE.'/tasks/'.$task->id.'/steps/'.$step->id, $body);
    }

    public function test_a_report_with_one_type_files_through_it_without_asking(): void
    {
        $template = $this->reportTemplate(['name' => 'Money owed']);
        $type = $this->reportType($template, 'Money owed', 'Upper MGMT');

        $task = $this->file($template);

        $this->assertSame($type->id, $task->report_type_id);
    }

    public function test_a_store_answer_takes_a_real_store_number(): void
    {
        Store::create(['id' => 2, 'store_number' => self::OTHER_STORE, 'name' => 'Uptown', 'is_active' => true]);
        $template = $this->reportTemplate(['name' => 'Employee transfer']);
        $step = $this->step($template, ['title' => 'Which store?', 'answer_type' => 'store', 'answer_required' => true, 'proof_type' => 'none']);
        $task = $this->file($template);

        $this->save($task, $step, ['value' => '03795-77777'])->assertStatus(422)->assertJsonValidationErrors('value');
        $this->save($task, $step, ['value' => self::OTHER_STORE])->assertOk()->assertJsonPath('task.steps.0.result.value_text', self::OTHER_STORE);
        $this->sendApi('POST', 'stores/'.self::STORE.'/tasks/'.$task->id.'/complete')->assertOk();
    }

    public function test_a_call_off_is_reported_on_a_shift_and_hands_that_shift_to_operations(): void
    {
        config(['services.operations.base_url' => 'https://ops.test', 'services.operations.secret_key' => 'secret']);
        Http::fake(['https://ops.test/*' => Http::response(['data' => [
            ['assignment_id' => 551, 'assignment_status' => 'assigned', 'store_number' => self::STORE, 'employee_id' => 77, 'employee_name' => 'Ana Ruiz', 'position' => 'Cook', 'starts_at_utc' => '2026-12-04T15:00:00Z', 'ends_at_utc' => '2026-12-04T21:00:00Z'],
            ['assignment_id' => 552, 'assignment_status' => 'released', 'store_number' => self::STORE, 'employee_id' => 78, 'employee_name' => 'Bo Li', 'starts_at_utc' => '2026-12-04T15:00:00Z', 'ends_at_utc' => '2026-12-04T21:00:00Z'],
            ['assignment_id' => 553, 'assignment_status' => 'assigned', 'store_number' => self::OTHER_STORE, 'employee_id' => 79, 'employee_name' => 'Cy Fox', 'starts_at_utc' => '2026-12-04T15:00:00Z', 'ends_at_utc' => '2026-12-04T21:00:00Z'],
        ]])]);

        $template = $this->reportTemplate(['name' => 'Employee called off or did not show']);
        $shift = $this->step($template, ['position' => 1, 'title' => 'Which shift?', 'answer_type' => 'shift', 'answer_required' => true, 'proof_type' => 'none']);
        $what = $this->step($template, ['position' => 2, 'title' => 'What happened?', 'answer_type' => 'choice', 'answer_required' => true, 'proof_type' => 'none']);
        $calledOff = TaskStepChoice::query()->create(['step_id' => $what->id, 'position' => 1, 'label' => 'Called off', 'action' => 'operations_call_off']);
        $task = $this->file($template);

        // Only the store's shifts that are still assigned can be picked.
        $options = $this->getApi('stores/'.self::STORE.'/tasks/'.$task->id)->assertOk()->json('steps.0.shift_options');
        $this->assertSame([['551', 'Ana Ruiz']], array_map(fn ($o) => [$o['assignment_id'], $o['employee_name']], $options));

        // The shift becomes the report's source_ref, and the choice hands back the same action as on the shift tasks.
        $this->save($task, $shift, ['value' => '551'])->assertOk()->assertJsonPath('task.source_ref', '551');
        $this->save($task, $what, ['choice_id' => $calledOff->id])->assertOk()->assertJsonPath('action', 'operations_call_off');
    }

    public function test_a_report_about_no_employee_is_about_its_first_step_and_its_follow_up_carries_it(): void
    {
        $back = $this->template(['name' => 'Turn the item back on', 'stays_open' => true]);
        $template = $this->reportTemplate(['name' => 'Item turned off']);
        $item = $this->step($template, ['position' => 1, 'title' => 'Which item?', 'answer_type' => 'text', 'answer_required' => true, 'proof_type' => 'none']);
        $backOn = $this->step($template, ['position' => 2, 'title' => 'Is it back on already?', 'answer_type' => 'choice', 'answer_required' => true, 'proof_type' => 'none']);
        $notYet = TaskStepChoice::query()->create(['step_id' => $backOn->id, 'position' => 1, 'label' => 'Not yet', 'follow_up_template_id' => $back->id]);
        $task = $this->file($template);

        $this->save($task, $item, ['value' => 'Stuffed Crazy Bread'])->assertOk()->assertJsonPath('task.subject_name', 'Stuffed Crazy Bread');
        $followUp = $this->save($task, $backOn, ['choice_id' => $notYet->id])->assertOk()->json('follow_up_id');

        $this->assertSame('Stuffed Crazy Bread', TaskInstance::query()->findOrFail($followUp)->subject_name);
    }

    public function test_an_approval_role_held_globally_decides_at_every_store(): void
    {
        $template = $this->reportTemplate(['name' => 'Cash pull']);
        $type = $this->reportType($template, 'Pull', 'Upper MGMT');
        $task = $this->makeInstance($template, [
            'source_type' => 'report_it', 'report_type_id' => $type->id, 'status' => 'waiting_approval',
            'completed_by_user_id' => $this->otherUser()->id, 'completed_at' => now()->subMinutes(5), 'occurrence_key' => 'rep:x',
        ]);
        $this->approval($task, 'Upper MGMT', ['requested_at' => now()->subMinutes(5)]);

        // Held at another store only: not here.
        $this->giveRole('Upper MGMT', self::OTHER_STORE);
        $this->assertSame([], $this->getApi('approvals?stores[]='.self::STORE)->json('approvals'));

        // Held globally: here too.
        $this->giveRole('Upper MGMT', null);
        $this->assertSame([$task->id], array_column($this->getApi('approvals?stores[]='.self::STORE)->json('approvals'), 'id'));
        $this->getApi('stores/'.self::STORE.'/tasks/'.$task->id)->assertOk();
        $this->sendApi('POST', 'stores/'.self::STORE.'/tasks/'.$task->id.'/approve')->assertOk()->assertJsonPath('status', 'done');
    }

    public function test_a_global_overseer_opens_what_it_oversees_at_any_store_and_nothing_else(): void
    {
        $overseen = $this->template(['name' => 'Opening cash']);
        \App\Models\PerfectDay\TaskTemplateOverseerRole::query()->create(['template_id' => $overseen->id, 'role_name' => 'Specialist']);
        $other = $this->template(['name' => 'Shift notes']);
        $seen = $this->makeInstance($overseen);
        $unseen = $this->makeInstance($other);

        // Held for every store, and nothing at this store itself.
        $this->giveRole('Specialist', null);

        $this->getApi('stores/'.self::STORE.'/tasks/'.$seen->id)->assertOk();
        $this->getApi('stores/'.self::STORE.'/tasks/'.$unseen->id)->assertNotFound();

        // Someone who works at the store reads its store-wide tasks as before.
        $this->giveRole('Store Manager', self::STORE);
        $this->getApi('stores/'.self::STORE.'/tasks/'.$unseen->id)->assertOk();
    }
}
