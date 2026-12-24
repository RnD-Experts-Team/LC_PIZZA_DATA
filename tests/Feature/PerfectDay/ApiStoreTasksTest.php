<?php

namespace Tests\Feature\PerfectDay;

use Illuminate\Http\UploadedFile;
use App\Models\Employee;
use App\Models\PerfectDay\StoreCashSetting;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskProof;
use App\Models\PerfectDay\TaskStepChoice;
use App\Models\PerfectDay\TaskApproval;
use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskStepResult;
use App\Models\PerfectDay\TaskTemplateRole;
use App\Models\PerfectDay\TaskTrigger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ApiStoreTasksTest extends ApiTestCase
{
    private function tasksUri(string $suffix = '', string $store = self::STORE): string
    {
        return "stores/{$store}/tasks".$suffix;
    }

    private function help(?int $templateId, ?int $stepId, string $label): void
    {
        DB::table('task_help_items')->insert([
            'template_id' => $templateId, 'step_id' => $stepId, 'position' => 1, 'kind' => 'link',
            'label' => $label, 'url' => 'https://example.test/help', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // ─── list ─────────────────────────────────────────────────────────

    public function test_list_defaults_to_the_store_local_today_and_orders_by_due(): void
    {
        $t = $this->template();
        $late = $this->makeInstance($t, ['due_at' => now()->addHour()]);
        $soon = $this->makeInstance($t, ['due_at' => now()->addMinute()]);
        // The UTC date is already the 4th; the store is still on the 3rd.
        $this->makeInstance($t, ['business_date' => '2026-12-04']);

        $response = $this->getApi($this->tasksUri())->assertOk();

        $response->assertJsonPath('date', '2026-12-03');
        $response->assertJsonPath('now', '2026-12-04T03:00:00Z');
        $this->assertSame([$soon->id, $late->id], collect($response->json('tasks'))->pluck('id')->all());

        // The 4th shows its own task and, still open and inside 24 h, the two carried over from the 3rd.
        $other = $this->getApi($this->tasksUri('?date=2026-12-04'))->assertOk();
        $this->assertCount(3, $other->json('tasks'));
    }

    public function test_open_tasks_of_an_earlier_day_stay_in_the_list_for_24_hours_after_their_due(): void
    {
        $t = $this->template();
        $each = $this->template(['fill_mode' => 'each_manager']);
        $other = $this->otherUser();

        // Today is the 3rd at 21:00 Chicago (03:00 UTC on the 4th); the list is asked for the 4th (past midnight).
        $carried = $this->makeInstance($t, ['business_date' => '2026-12-03', 'due_at' => now()->subHours(2), 'occurrence_key' => 'a']);
        $mine = $this->makeInstance($each, ['business_date' => '2026-12-03', 'due_at' => now()->subHour(), 'occurrence_key' => 'b', 'assignee_key' => 9, 'assigned_user_id' => 9]);
        $this->makeInstance($each, ['business_date' => '2026-12-03', 'due_at' => now()->subHour(), 'occurrence_key' => 'c', 'assignee_key' => $other->id, 'assigned_user_id' => $other->id]);
        $this->makeInstance($t, ['business_date' => '2026-12-03', 'due_at' => now()->subHours(25), 'occurrence_key' => 'd']);
        $this->makeInstance($t, ['business_date' => '2026-12-03', 'due_at' => now()->subHour(), 'occurrence_key' => 'e', 'status' => 'done']);
        $this->makeInstance($t, ['business_date' => '2026-12-03', 'due_at' => now()->subHour(), 'occurrence_key' => 'f', 'status' => 'cancelled']);
        $this->makeInstance($t, ['business_date' => '2026-12-03', 'due_at' => now()->subHour(), 'occurrence_key' => 'g', 'status' => 'missed']);

        $ids = collect($this->getApi($this->tasksUri('?date=2026-12-04'))->assertOk()->json('tasks'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$carried->id, $mine->id], $ids);
    }

    public function test_list_hides_upcoming_unless_asked_and_always_hides_cancelled(): void
    {
        $t = $this->template();
        $visible = $this->makeInstance($t);
        $upcoming = $this->makeInstance($t, ['appears_at' => now()->addHours(2)]);
        $this->makeInstance($t, ['status' => 'cancelled']);

        $default = $this->getApi($this->tasksUri())->assertOk();
        $this->assertSame([$visible->id], collect($default->json('tasks'))->pluck('id')->all());

        $all = $this->getApi($this->tasksUri('?include_upcoming=1'))->assertOk();
        $this->assertEqualsCanonicalizing([$visible->id, $upcoming->id], collect($all->json('tasks'))->pluck('id')->all());
    }

    public function test_list_shows_each_manager_tasks_only_to_their_owner_but_every_store_once_task(): void
    {
        $other = $this->otherUser();
        $once = $this->template();
        $each = $this->template(['fill_mode' => 'each_manager']);

        $shared = $this->makeInstance($once);
        $mine = $this->makeInstance($each, ['occurrence_key' => 'k1', 'assignee_key' => 9, 'assigned_user_id' => 9]);
        $this->makeInstance($each, ['occurrence_key' => 'k2', 'assignee_key' => $other->id, 'assigned_user_id' => $other->id]);

        $response = $this->getApi($this->tasksUri())->assertOk();

        $this->assertEqualsCanonicalizing([$shared->id, $mine->id], collect($response->json('tasks'))->pluck('id')->all());
    }

    public function test_the_instance_shape_has_steps_choices_help_and_the_current_result(): void
    {
        $t = $this->template(['category' => 'store', 'description' => 'Walk the store', 'tip' => 'Be quick']);
        $step = $this->step($t, ['answer_type' => 'choice', 'proof_type' => 'camera', 'camera_tile' => 'boh']);
        $followUp = $this->template();
        TaskStepChoice::create(['step_id' => $step->id, 'position' => 1, 'label' => 'Yes', 'follow_up_template_id' => $followUp->id]);
        TaskStepChoice::create(['step_id' => $step->id, 'position' => 2, 'label' => 'No']);
        $this->help($t->id, null, 'Template link');
        $this->help(null, $step->id, 'Step link');
        $task = $this->makeInstance($t, ['subject_name' => 'Pat', 'source_type' => 'shift', 'source_ref' => '812']);

        $json = $this->getApi($this->tasksUri('/'.$task->id))->assertOk()->json();

        $this->assertSame('Walk the store', $json['template']['description']);
        $this->assertSame('Template link', $json['template']['help'][0]['label']);
        $this->assertSame('Pat', $json['subject_name']);
        $this->assertSame('812', $json['source_ref']);
        $this->assertNull($json['context']);
        $this->assertNull($json['completed_by']);
        $this->assertSame(['Yes', 'No'], array_column($json['steps'][0]['choices'], 'label'));
        $this->assertSame([true, false], array_column($json['steps'][0]['choices'], 'opens_follow_up'));
        $this->assertSame('Step link', $json['steps'][0]['help'][0]['label']);
        $this->assertSame('boh', $json['steps'][0]['camera_tile']);
        $this->assertNull($json['steps'][0]['result']);
    }

    public function test_list_names_the_reportable_templates(): void
    {
        $reportable = $this->template(['name' => 'Broken oven', 'category' => 'cleaning']);
        TaskTrigger::factory()->create(['template_id' => $reportable->id, 'store_id' => self::STORE, 'type' => 'report_it', 'frequency_type' => null]);
        $inactiveTrigger = $this->template();
        TaskTrigger::factory()->create(['template_id' => $inactiveTrigger->id, 'store_id' => self::STORE, 'type' => 'report_it', 'is_active' => false]);
        $otherStore = $this->template();
        TaskTrigger::factory()->create(['template_id' => $otherStore->id, 'store_id' => self::OTHER_STORE, 'type' => 'report_it']);
        $inactiveTemplate = $this->template(['is_active' => false]);
        TaskTrigger::factory()->create(['template_id' => $inactiveTemplate->id, 'store_id' => self::STORE, 'type' => 'report_it']);

        $report = $this->getApi($this->tasksUri())->assertOk()->json('report_it');

        $this->assertSame([['id' => $reportable->id, 'slug' => $reportable->slug, 'name' => 'Broken oven', 'category' => 'cleaning', 'icon' => null, 'description' => null, 'types' => []]], $report);
    }

    public function test_range_returns_history_without_steps_and_filters_by_status(): void
    {
        $t = $this->template();
        $this->step($t);
        $old = $this->makeInstance($t, ['business_date' => '2026-11-20', 'status' => 'done']);
        $this->makeInstance($t, ['business_date' => '2026-11-21', 'status' => 'missed']);
        $this->makeInstance($t, ['business_date' => '2026-11-22', 'status' => 'cancelled']);
        $this->makeInstance($t, ['business_date' => '2026-12-03']);

        $all = $this->getApi($this->tasksUri('/range?from=2026-11-01&to=2026-11-30'))->assertOk();
        $this->assertCount(2, $all->json('tasks'));
        $this->assertArrayNotHasKey('steps', $all->json('tasks.0'));

        $done = $this->getApi($this->tasksUri('/range?from=2026-11-01&to=2026-12-31&status=done'))->assertOk();
        $this->assertSame([$old->id], collect($done->json('tasks'))->pluck('id')->all());

        $this->getApi($this->tasksUri('/range?from=2026-11-01'))->assertStatus(422);
    }

    public function test_an_instance_of_another_store_is_a_404_everywhere(): void
    {
        $t = $this->template();
        $step = $this->step($t);
        $task = $this->makeInstance($t, ['store_id' => self::OTHER_STORE]);
        $uri = $this->tasksUri('/'.$task->id);

        $this->getApi($uri)->assertNotFound();
        $this->uploadApi($uri.'/steps/'.$step->id, ['value' => '1'])->assertNotFound();
        $this->sendApi('POST', $uri.'/complete')->assertNotFound();
        $this->sendApi('POST', $uri.'/skip', ['reason' => 'x'])->assertNotFound();
        $this->sendApi('POST', $uri.'/reopen')->assertNotFound();
        $this->sendApi('POST', $uri.'/snooze', ['minutes' => 5])->assertNotFound();

        $this->assertSame('open', $task->fresh()->status);
    }

    public function test_a_step_of_another_template_is_a_404(): void
    {
        $task = $this->makeInstance($this->template());
        $foreign = $this->step($this->template());

        $this->uploadApi($this->tasksUri('/'.$task->id.'/steps/'.$foreign->id), ['value' => '1'])->assertNotFound();
    }

    // ─── saving a step ────────────────────────────────────────────────

    public function test_saving_a_step_with_a_camera_proof_then_resaving_supersedes_the_result(): void
    {
        $t = $this->template();
        $step = $this->step($t, ['answer_type' => 'number', 'proof_type' => 'camera', 'camera_tile' => 'register']);
        $task = $this->makeInstance($t);
        $uri = $this->tasksUri('/'.$task->id.'/steps/'.$step->id);

        $first = $this->uploadApi($uri, [
            'value' => '42.5',
            'note' => 'counted twice',
            'proofs' => [$this->proofFile('till.jpg')],
            'proof_kinds' => ['camera'],
            'proof_tiles' => ['register'],
            'proof_captured_at' => ['2026-12-04T02:59:00+00:00'],
        ])->assertOk();

        $first->assertJsonPath('action', null)->assertJsonPath('follow_up_id', null);
        $result = $first->json('task.steps.0.result');
        $this->assertEquals(42.5, $result['value_number']);
        $this->assertSame('counted twice', $result['note']);
        $this->assertSame(9, $result['user']['id']);
        $this->assertCount(1, $result['proofs']);
        $this->assertSame('camera', $result['proofs'][0]['kind']);
        $this->assertSame('register', $result['proofs'][0]['camera_tile']);
        $this->assertSame('2026-12-04T02:59:00Z', $result['proofs'][0]['captured_at']);
        $this->assertStringContainsString('/storage/perfect-day/'.self::STORE.'/2026-12-03/', $result['proofs'][0]['url']);

        $proof = TaskProof::query()->firstOrFail();
        Storage::disk('public')->assertExists($proof->file_path);

        // Same answer, same note, same proofs: nothing changes, so there is no new version.
        $this->uploadApi($uri, ['value' => '42.5', 'note' => 'counted twice'])->assertOk();
        $this->assertSame(1, TaskStepResult::count());
        $this->assertSame(1, TaskProof::count());

        // A new note is a change: it supersedes, the old result keeps its proof, the new one gets a copy.
        $this->uploadApi($uri, ['value' => '42.5', 'note' => 'fine'])->assertOk();
        $this->assertSame(2, TaskStepResult::count());
        $this->assertSame(2, TaskProof::count());
        $this->assertSame('counted twice', TaskStepResult::query()->mistaken()->firstOrFail()->note);
        $this->assertSame(1, TaskStepResult::query()->mistaken()->firstOrFail()->proofs()->count());
        $proof = TaskStepResult::query()->current()->firstOrFail()->proofs()->firstOrFail();

        // A different value supersedes; the proof is carried over on request.
        $second = $this->uploadApi($uri, ['value' => '50', 'keep_proof_ids' => [$proof->id]])->assertOk();

        $this->assertSame(3, TaskStepResult::count());
        $old = TaskStepResult::query()->mistaken()->orderByDesc('id')->firstOrFail();
        $new = TaskStepResult::query()->current()->firstOrFail();
        $this->assertSame($old->id, $new->corrected_from_id);
        $this->assertNotNull($old->superseded_at);
        $this->assertSame($new->id, $second->json('task.steps.0.result.id'));
        $this->assertEquals(50.0, $second->json('task.steps.0.result.value_number'));
        $this->assertCount(1, $second->json('task.steps.0.result.proofs'));
        $this->assertSame($proof->file_path, $new->proofs()->first()->file_path);
    }

    public function test_a_resave_without_proof_input_keeps_the_old_proofs_and_new_files_replace_them(): void
    {
        $t = $this->template();
        $step = $this->step($t, ['answer_type' => 'number', 'proof_type' => 'photo']);
        $task = $this->makeInstance($t);
        $uri = $this->tasksUri('/'.$task->id.'/steps/'.$step->id);

        $this->uploadApi($uri, ['value' => '1', 'proofs' => [$this->proofFile('a.jpg')]])->assertOk();
        $this->assertSame('photo', TaskProof::first()->kind);

        $kept = $this->uploadApi($uri, ['value' => '2'])->assertOk();
        $this->assertCount(1, $kept->json('task.steps.0.result.proofs'));

        $replaced = $this->uploadApi($uri, ['value' => '3', 'proofs' => [$this->proofFile('b.jpg')]])->assertOk();
        $proofs = $replaced->json('task.steps.0.result.proofs');
        $this->assertCount(1, $proofs);
        $this->assertSame('photo', $proofs[0]['kind']);
    }

    public function test_proofs_are_refused_on_a_step_without_proof_and_beyond_one_when_not_multiple(): void
    {
        $t = $this->template();
        $none = $this->step($t, ['position' => 1, 'answer_type' => 'number']);
        $single = $this->step($t, ['position' => 2, 'answer_type' => 'number', 'proof_type' => 'photo']);
        $task = $this->makeInstance($t);

        $this->uploadApi($this->tasksUri('/'.$task->id.'/steps/'.$none->id), ['value' => '1', 'proofs' => [$this->proofFile('a.jpg')]])
            ->assertStatus(422)->assertJsonValidationErrors('proofs');

        $this->uploadApi($this->tasksUri('/'.$task->id.'/steps/'.$single->id), ['value' => '1', 'proofs' => [$this->proofFile('a.jpg'), $this->proofFile('b.jpg')]])
            ->assertStatus(422)->assertJsonValidationErrors('proofs');

        $this->assertSame(0, TaskStepResult::count());
    }

    public function test_an_answer_of_the_wrong_type_is_a_422(): void
    {
        $t = $this->template();
        $step = $this->step($t, ['answer_type' => 'number']);
        $task = $this->makeInstance($t);

        $this->uploadApi($this->tasksUri('/'.$task->id.'/steps/'.$step->id), ['value' => 'abc'])
            ->assertStatus(422)->assertJsonValidationErrors('value');
    }

    public function test_boolean_and_text_answers_are_stored_in_their_columns(): void
    {
        $t = $this->template();
        $bool = $this->step($t, ['position' => 1, 'answer_type' => 'boolean']);
        $text = $this->step($t, ['position' => 2, 'answer_type' => 'text']);
        $task = $this->makeInstance($t);

        $this->uploadApi($this->tasksUri('/'.$task->id.'/steps/'.$bool->id), ['value' => '0'])->assertOk();
        $this->uploadApi($this->tasksUri('/'.$task->id.'/steps/'.$text->id), ['value' => 'all good'])->assertOk();

        $this->assertFalse(TaskStepResult::where('step_id', $bool->id)->first()->value_boolean);
        $this->assertSame('all good', TaskStepResult::where('step_id', $text->id)->first()->value_text);
    }

    public function test_a_step_cannot_be_saved_on_a_task_that_is_not_open(): void
    {
        $t = $this->template();
        $step = $this->step($t, ['answer_type' => 'number']);

        foreach (['done', 'skipped', 'missed', 'cancelled'] as $status) {
            $task = $this->makeInstance($t, ['status' => $status, 'occurrence_key' => 'k-'.$status]);
            $this->uploadApi($this->tasksUri('/'.$task->id.'/steps/'.$step->id), ['value' => '1'])->assertStatus(409);
        }

        $this->assertSame(0, TaskStepResult::count());
    }

    // ─── checks ───────────────────────────────────────────────────────

    public function test_a_failed_equals_setting_check_needs_a_note(): void
    {
        StoreCashSetting::create(['store_id' => self::STORE, 'register_float' => 50, 'over_short_tolerance' => 5]);
        $t = $this->template(['category' => 'cash']);
        $step = $this->step($t, ['answer_type' => 'money', 'check_type' => 'equals_setting', 'check_setting' => 'register_float']);
        $task = $this->makeInstance($t);
        $uri = $this->tasksUri('/'.$task->id.'/steps/'.$step->id);

        $this->uploadApi($uri, ['value' => '45'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'note_required')
            ->assertJsonPath('errors.note.0', 'note_required');
        $this->assertSame(0, TaskStepResult::count());

        $saved = $this->uploadApi($uri, ['value' => '45', 'note' => 'a $5 bill was swapped'])->assertOk();
        $saved->assertJsonPath('task.steps.0.result.check_passed', false);

        $passed = $this->uploadApi($uri, ['value' => '50'])->assertOk();
        $passed->assertJsonPath('task.steps.0.result.check_passed', true);
    }

    public function test_the_within_pos_tolerance_check_compares_with_yesterdays_pos_cash(): void
    {
        StoreCashSetting::create(['store_id' => self::STORE, 'register_float' => 50, 'over_short_tolerance' => 5]);
        DB::connection('aggregation')->table('daily_store_summary')->insert([
            'franchise_store' => self::STORE, 'business_date' => '2026-12-02', 'cash_sales' => 200, 'over_short' => -1.5,
        ]);
        $t = $this->template(['category' => 'cash']);
        $step = $this->step($t, ['answer_type' => 'money', 'check_type' => 'within_pos_tolerance']);
        $task = $this->makeInstance($t);
        $uri = $this->tasksUri('/'.$task->id.'/steps/'.$step->id);

        $this->uploadApi($uri, ['value' => '194'])->assertStatus(422)->assertJsonPath('message', 'note_required');
        $this->uploadApi($uri, ['value' => '205'])->assertOk()->assertJsonPath('task.steps.0.result.check_passed', true);
        $this->uploadApi($uri, ['value' => '195.5', 'note' => 'short'])->assertOk()->assertJsonPath('task.steps.0.result.check_passed', true);
        $this->uploadApi($uri, ['value' => '150', 'note' => 'short'])->assertOk()->assertJsonPath('task.steps.0.result.check_passed', false);
    }

    public function test_the_cash_context_carries_yesterdays_pos_figures_and_the_settings(): void
    {
        StoreCashSetting::create([
            'store_id' => self::STORE, 'safe_fund_amount' => 1500, 'register_float' => 60,
            'bank_name' => 'First Bank', 'bank_account_ending' => '4821',
        ]);
        DB::connection('aggregation')->table('daily_store_summary')->insert([
            ['franchise_store' => self::STORE, 'business_date' => '2026-12-02', 'cash_sales' => 1234.56, 'over_short' => -2.5],
            ['franchise_store' => self::STORE, 'business_date' => '2026-12-03', 'cash_sales' => 999, 'over_short' => 9],
        ]);
        $cash = $this->makeInstance($this->template(['category' => 'cash']));
        $plain = $this->makeInstance($this->template(['category' => 'store']));

        $tasks = collect($this->getApi($this->tasksUri())->assertOk()->json('tasks'))->keyBy('id');

        $this->assertEquals([
            'cash_sales' => 1234.56, 'over_short' => -2.5, 'register_float' => 60.0,
            'safe_fund_amount' => 1500.0, 'bank_name' => 'First Bank', 'bank_account_ending' => '4821',
        ], $tasks[$cash->id]['context']);
        $this->assertNull($tasks[$plain->id]['context']);
    }

    public function test_the_cash_context_has_empty_figures_without_a_pos_row_and_the_default_float(): void
    {
        $cash = $this->makeInstance($this->template(['category' => 'cash']));

        $context = $this->getApi($this->tasksUri('/'.$cash->id))->assertOk()->json('context');

        $this->assertNull($context['cash_sales']);
        $this->assertNull($context['over_short']);
        $this->assertEquals(50.0, $context['register_float']);
        $this->assertNull($context['safe_fund_amount']);
    }

    // ─── follow-ups ───────────────────────────────────────────────────

    public function test_a_choice_creates_a_follow_up_and_changing_the_choice_cancels_it(): void
    {
        $followTemplate = $this->template(['name' => 'Call the employee']);
        TaskTrigger::factory()->create([
            'template_id' => $followTemplate->id, 'store_id' => self::STORE, 'type' => 'follow_up',
            'frequency_type' => null, 'late_after_minutes' => 15,
        ]);
        $t = $this->template();
        $step = $this->step($t, ['answer_type' => 'choice']);
        $noShow = TaskStepChoice::create([
            'step_id' => $step->id, 'position' => 1, 'label' => 'No show', 'action' => 'operations_no_show',
            'follow_up_template_id' => $followTemplate->id, 'follow_up_due_minutes' => 30,
        ]);
        $onTime = TaskStepChoice::create(['step_id' => $step->id, 'position' => 2, 'label' => 'On time']);
        $parent = $this->makeInstance($t, ['source_ref' => 'shift:7', 'subject_employee_id' => 44, 'subject_name' => 'Pat']);
        $uri = $this->tasksUri('/'.$parent->id.'/steps/'.$step->id);

        $first = $this->uploadApi($uri, ['choice_id' => $noShow->id])->assertOk();
        $followUpId = $first->json('follow_up_id');
        $first->assertJsonPath('action', 'operations_no_show');

        $followUp = TaskInstance::findOrFail($followUpId);
        $this->assertSame('open', $followUp->status);
        $this->assertSame('follow_up', $followUp->source_type);
        $this->assertSame($parent->id, $followUp->parent_instance_id);
        $this->assertSame('fu:'.$parent->id.':'.$noShow->id, $followUp->occurrence_key);
        $this->assertSame(self::STORE, $followUp->store_id);
        $this->assertSame(self::TODAY, $followUp->business_date->toDateString());
        $this->assertSame('shift:7', $followUp->source_ref);
        $this->assertSame(44, $followUp->subject_employee_id);
        $this->assertSame('Pat', $followUp->subject_name);
        // parent due (+10) plus 30 minutes, late 15 minutes after that
        $this->assertTrue($followUp->due_at->equalTo(now()->addMinutes(40)));
        $this->assertTrue($followUp->late_at->equalTo(now()->addMinutes(55)));
        $this->assertTrue($followUp->appears_at->equalTo(now()));

        // The same choice again: nothing new, no action to repeat.
        $again = $this->uploadApi($uri, ['choice_id' => $noShow->id, 'note' => 'n'])->assertOk();
        $again->assertJsonPath('follow_up_id', $followUpId)->assertJsonPath('action', null);
        $this->assertSame(2, TaskInstance::count());

        // Another choice: the follow-up is cancelled.
        $changed = $this->uploadApi($uri, ['choice_id' => $onTime->id])->assertOk();
        $changed->assertJsonPath('follow_up_id', null);
        $this->assertSame('cancelled', $followUp->fresh()->status);
        $this->assertSame($onTime->id, $changed->json('task.steps.0.result.choice_id'));

        // And back: the same follow-up is brought back.
        $back = $this->uploadApi($uri, ['choice_id' => $noShow->id])->assertOk();
        $back->assertJsonPath('follow_up_id', $followUpId)->assertJsonPath('action', 'operations_no_show');
        $this->assertSame('open', $followUp->fresh()->status);
        $this->assertSame(2, TaskInstance::count());
    }

    public function test_a_follow_up_with_no_delay_is_due_now_and_never_before_now(): void
    {
        $followTemplate = $this->template();
        $t = $this->template();
        $step = $this->step($t, ['answer_type' => 'choice']);
        $now = TaskStepChoice::create(['step_id' => $step->id, 'position' => 1, 'label' => 'Now', 'follow_up_template_id' => $followTemplate->id]);
        $back = TaskStepChoice::create(['step_id' => $step->id, 'position' => 2, 'label' => 'Back', 'follow_up_template_id' => $followTemplate->id, 'follow_up_due_minutes' => -600]);
        $parent = $this->makeInstance($t);
        $uri = $this->tasksUri('/'.$parent->id.'/steps/'.$step->id);

        $a = TaskInstance::findOrFail($this->uploadApi($uri, ['choice_id' => $now->id])->json('follow_up_id'));
        $this->assertTrue($a->due_at->equalTo(now()));
        $this->assertNull($a->late_at);

        // A negative delay lands before now: due is never earlier than now.
        $b = TaskInstance::findOrFail($this->uploadApi($uri, ['choice_id' => $back->id])->json('follow_up_id'));
        $this->assertTrue($b->due_at->equalTo(now()));
    }

    public function test_a_choice_of_another_step_is_refused(): void
    {
        $t = $this->template();
        $step = $this->step($t, ['position' => 1, 'answer_type' => 'choice']);
        $other = $this->step($t, ['position' => 2, 'answer_type' => 'choice']);
        $foreign = TaskStepChoice::create(['step_id' => $other->id, 'position' => 1, 'label' => 'x']);
        $task = $this->makeInstance($t);

        $this->uploadApi($this->tasksUri('/'.$task->id.'/steps/'.$step->id), ['choice_id' => $foreign->id])
            ->assertStatus(422)->assertJsonValidationErrors('choice_id');
    }

    // ─── complete, skip, reopen, snooze, report ───────────────────────

    public function test_complete_refuses_with_what_is_missing_and_then_succeeds(): void
    {
        $t = $this->template();
        $needsBoth = $this->step($t, ['position' => 1, 'answer_type' => 'number', 'answer_required' => true, 'proof_type' => 'photo', 'proof_required' => true]);
        $this->step($t, ['position' => 2, 'answer_type' => 'text']);
        $task = $this->makeInstance($t);

        $refused = $this->sendApi('POST', $this->tasksUri('/'.$task->id.'/complete'))->assertStatus(422);
        $this->assertSame([['step_id' => $needsBoth->id, 'needs' => ['answer', 'proof']]], $refused->json('missing'));
        $this->assertNotEmpty($refused->json('message'));
        $this->assertSame('open', $task->fresh()->status);

        // The answer alone still leaves the proof missing.
        $this->uploadApi($this->tasksUri('/'.$task->id.'/steps/'.$needsBoth->id), ['value' => '3'])->assertOk();
        $partial = $this->sendApi('POST', $this->tasksUri('/'.$task->id.'/complete'))->assertStatus(422);
        $this->assertSame([['step_id' => $needsBoth->id, 'needs' => ['proof']]], $partial->json('missing'));

        $this->uploadApi($this->tasksUri('/'.$task->id.'/steps/'.$needsBoth->id), ['value' => '3', 'proofs' => [$this->proofFile('a.jpg')]])->assertOk();

        $done = $this->sendApi('POST', $this->tasksUri('/'.$task->id.'/complete'))->assertOk();
        $done->assertJsonPath('status', 'done')
            ->assertJsonPath('completed_by.id', 9)
            ->assertJsonPath('completed_by.name', 'Dana Whitfield')
            ->assertJsonPath('completed_at', '2026-12-04T03:00:00Z');

        $this->sendApi('POST', $this->tasksUri('/'.$task->id.'/complete'))->assertStatus(409);
    }

    public function test_a_step_asked_only_after_yes_is_missing_only_after_yes(): void
    {
        $template = $this->template();
        $tips = $this->step($template, ['position' => 1, 'answer_type' => 'boolean', 'answer_required' => true]);
        $amount = $this->step($template, ['position' => 2, 'answer_type' => 'money', 'answer_required' => true, 'only_if_yes_step_id' => $tips->id]);
        $task = $this->makeInstance($template);
        $missing = fn () => array_column($this->sendApi('POST', $this->tasksUri('/'.$task->id.'/complete'))->assertStatus(422)->json('missing'), 'step_id');
        $answer = fn (string $yes) => $this->uploadApi($this->tasksUri('/'.$task->id.'/steps/'.$tips->id), ['value' => $yes])->assertOk();

        $this->assertSame([$tips->id], $missing());
        $answer('1')->assertJsonPath('task.steps.1.only_if_yes_step_id', $tips->id);
        $this->assertSame([$amount->id], $missing());
        $answer('0');
        $this->sendApi('POST', $this->tasksUri('/'.$task->id.'/complete'))->assertOk();
    }

    public function test_a_task_without_steps_completes(): void
    {
        $task = $this->makeInstance($this->template());

        $this->sendApi('POST', $this->tasksUri('/'.$task->id.'/complete'))->assertOk()->assertJsonPath('status', 'done');
    }

    public function test_skip_needs_a_reason_and_reopen_brings_it_back(): void
    {
        $task = $this->makeInstance($this->template());
        $uri = $this->tasksUri('/'.$task->id);

        $this->sendApi('POST', $uri.'/skip')->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->sendApi('POST', $uri.'/reopen')->assertStatus(409);

        $this->sendApi('POST', $uri.'/skip', ['reason' => 'Oven is down'])
            ->assertOk()->assertJsonPath('status', 'skipped')->assertJsonPath('skip_reason', 'Oven is down');
        $this->sendApi('POST', $uri.'/skip', ['reason' => 'again'])->assertStatus(409);

        $this->sendApi('POST', $uri.'/reopen')
            ->assertOk()->assertJsonPath('status', 'open')->assertJsonPath('skip_reason', null);

        $this->sendApi('POST', $uri.'/complete')->assertOk();
        $this->sendApi('POST', $uri.'/reopen')
            ->assertOk()->assertJsonPath('status', 'open')->assertJsonPath('completed_at', null)->assertJsonPath('completed_by', null);
    }

    public function test_reopen_only_works_on_the_current_business_date(): void
    {
        $old = $this->makeInstance($this->template(), ['business_date' => '2026-12-02', 'status' => 'done']);
        $missed = $this->makeInstance($this->template(), ['status' => 'missed']);

        $this->sendApi('POST', $this->tasksUri('/'.$old->id.'/reopen'))->assertStatus(409);
        $this->sendApi('POST', $this->tasksUri('/'.$missed->id.'/reopen'))->assertStatus(409);
    }

    public function test_snooze_sets_snoozed_until_within_one_to_120_minutes(): void
    {
        $task = $this->makeInstance($this->template());
        $uri = $this->tasksUri('/'.$task->id.'/snooze');

        $this->sendApi('POST', $uri, ['minutes' => 0])->assertStatus(422);
        $this->sendApi('POST', $uri, ['minutes' => 121])->assertStatus(422);
        $this->sendApi('POST', $uri)->assertStatus(422);

        $this->sendApi('POST', $uri, ['minutes' => 30])
            ->assertOk()->assertJsonPath('snoozed_until', '2026-12-04T03:30:00Z');

        $done = $this->makeInstance($this->template(), ['status' => 'done']);
        $this->sendApi('POST', $this->tasksUri('/'.$done->id.'/snooze'), ['minutes' => 5])->assertStatus(409);
    }

    public function test_report_it_creates_an_open_instance_due_now(): void
    {
        $t = $this->template(['name' => 'Broken oven']);
        $trigger = TaskTrigger::factory()->create([
            'template_id' => $t->id, 'store_id' => self::STORE, 'type' => 'report_it', 'frequency_type' => null, 'late_after_minutes' => 20,
        ]);

        $response = $this->sendApi('POST', $this->tasksUri('/report'), ['template_id' => $t->id, 'note' => 'Left oven is cold'])->assertCreated();

        $response->assertJsonPath('status', 'open')
            ->assertJsonPath('source_type', 'report_it')
            ->assertJsonPath('business_date', self::TODAY)
            ->assertJsonPath('due_at', '2026-12-04T03:00:00Z')
            ->assertJsonPath('late_at', '2026-12-04T03:20:00Z')
            ->assertJsonPath('template.name', 'Broken oven');

        $row = TaskInstance::findOrFail($response->json('id'));
        $this->assertSame($trigger->id, $row->trigger_id);
        $this->assertSame(9, $row->created_by_user_id);
        $this->assertStringStartsWith('rep:', $row->occurrence_key);
        $this->assertSame(0, $row->assignee_key);

        // Reporting twice makes two tasks.
        $this->sendApi('POST', $this->tasksUri('/report'), ['template_id' => $t->id])->assertCreated();
        $this->assertSame(2, TaskInstance::count());
    }

    public function test_report_it_is_refused_without_an_active_report_trigger_for_the_store(): void
    {
        $plain = $this->template();
        $elsewhere = $this->template();
        TaskTrigger::factory()->create(['template_id' => $elsewhere->id, 'store_id' => self::OTHER_STORE, 'type' => 'report_it']);
        $calendar = $this->template();
        TaskTrigger::factory()->create(['template_id' => $calendar->id, 'store_id' => self::STORE, 'type' => 'calendar']);

        foreach ([$plain, $elsewhere, $calendar] as $template) {
            $this->sendApi('POST', $this->tasksUri('/report'), ['template_id' => $template->id])
                ->assertStatus(422)->assertJsonValidationErrors('template_id');
        }

        $this->sendApi('POST', $this->tasksUri('/report'))->assertStatus(422);
        $this->assertSame(0, TaskInstance::count());
    }

    public function test_the_cash_settings_of_a_store_are_its_row_or_the_defaults(): void
    {
        $this->getApi('stores/'.self::STORE.'/cash-settings')->assertOk()->assertExactJson([
            'store_id' => self::STORE, 'safe_fund_amount' => null, 'register_float' => 50.0, 'over_short_tolerance' => 5.0,
            'deposit_weekday' => null, 'bank_name' => null, 'bank_account_ending' => null,
        ]);

        StoreCashSetting::create(['store_id' => self::STORE, 'safe_fund_amount' => 800.5, 'deposit_weekday' => 2, 'bank_name' => 'First Bank']);

        $this->getApi('stores/'.self::STORE.'/cash-settings')->assertOk()
            ->assertJsonPath('safe_fund_amount', 800.5)
            ->assertJsonPath('deposit_weekday', 2)
            ->assertJsonPath('bank_name', 'First Bank');
    }

    public function test_requests_need_a_valid_token(): void
    {
        $this->tokenActive = false;
        $this->getApi($this->tasksUri())->assertUnauthorized();

        $this->tokenActive = true;
        $this->tokenAuthorized = false;
        $this->getApi($this->tasksUri())->assertForbidden();
    }

    // ─── review fixes ─────────────────────────────────────────────────

    public function test_a_typed_employee_name_is_stored_and_counts_as_an_answer(): void
    {
        $t = $this->template();
        $step = $this->step($t, ['answer_type' => 'employee', 'answer_required' => true]);
        $task = $this->makeInstance($t);
        $uri = $this->tasksUri('/'.$task->id.'/steps/'.$step->id);

        $this->sendApi('POST', $this->tasksUri('/'.$task->id.'/complete'))->assertStatus(422);

        $saved = $this->uploadApi($uri, ['value' => '  Marco from Elm St  '])->assertOk();
        $saved->assertJsonPath('task.steps.0.result.value_text', 'Marco from Elm St')
            ->assertJsonPath('task.steps.0.result.employee_id', null);

        $this->sendApi('POST', $this->tasksUri('/'.$task->id.'/complete'))->assertOk()->assertJsonPath('status', 'done');
    }

    public function test_an_employee_id_wins_over_a_typed_name(): void
    {
        Employee::query()->create(['id' => 77, 'first_name' => 'Pat', 'last_name' => 'Lee', 'store_id' => self::STORE, 'active' => true]);
        $t = $this->template();
        $step = $this->step($t, ['answer_type' => 'employee']);
        $task = $this->makeInstance($t);

        $this->uploadApi($this->tasksUri('/'.$task->id.'/steps/'.$step->id), ['employee_id' => 77, 'value' => 'ignored'])
            ->assertOk()
            ->assertJsonPath('task.steps.0.result.employee_id', 77)
            ->assertJsonPath('task.steps.0.result.value_text', null);
    }

    public function test_proofs_replace_with_nothing_removes_every_proof(): void
    {
        $t = $this->template();
        $step = $this->step($t, ['answer_type' => 'number', 'proof_type' => 'photo', 'proof_multiple' => true]);
        $task = $this->makeInstance($t);
        $uri = $this->tasksUri('/'.$task->id.'/steps/'.$step->id);

        $this->uploadApi($uri, ['value' => '1', 'proofs' => [$this->proofFile('a.jpg'), $this->proofFile('b.jpg')]])->assertOk();
        $first = TaskStepResult::query()->current()->firstOrFail();
        $keep = $first->proofs()->orderBy('id')->first();

        // Without proofs_replace an empty keep list is just "nothing sent": the proofs stay.
        $this->uploadApi($uri, ['value' => '1', 'note' => 'x'])->assertOk()->assertJsonCount(2, 'task.steps.0.result.proofs');

        // proofs_replace=1 plus a keep list is the whole list.
        $kept = TaskStepResult::query()->current()->firstOrFail()->proofs()->orderBy('id')->first();
        $this->uploadApi($uri, ['value' => '1', 'note' => 'x', 'proofs_replace' => '1', 'keep_proof_ids' => [$kept->id]])
            ->assertOk()->assertJsonCount(1, 'task.steps.0.result.proofs');

        // proofs_replace=1 with nothing at all: every proof is gone.
        $this->uploadApi($uri, ['value' => '1', 'note' => 'x', 'proofs_replace' => '1'])
            ->assertOk()->assertJsonCount(0, 'task.steps.0.result.proofs');
        $this->assertSame(0, TaskStepResult::query()->current()->firstOrFail()->proofs()->count());

        // The older results keep theirs: nothing is hard-deleted.
        $this->assertTrue(TaskStepResult::query()->mistaken()->get()->contains(fn ($r) => $r->proofs()->count() > 0));
        $this->assertNotNull($keep->fresh());
    }

    public function test_only_the_whitelisted_proof_types_are_accepted(): void
    {
        $t = $this->template();
        $step = $this->step($t, ['answer_type' => 'none', 'proof_type' => 'file', 'proof_multiple' => true]);
        $task = $this->makeInstance($t);
        $uri = $this->tasksUri('/'.$task->id.'/steps/'.$step->id);

        $svg = tempnam(sys_get_temp_dir(), 'svg');
        file_put_contents($svg, '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $html = tempnam(sys_get_temp_dir(), 'html');
        file_put_contents($html, '<html><script>alert(1)</script></html>');

        $this->uploadApi($uri, ['proofs' => [new UploadedFile($svg, 'x.svg', 'image/svg+xml', null, true)]])
            ->assertStatus(422)->assertJsonValidationErrors('proofs.0');
        // Declared as a PNG, but the content is SVG: the server's view of the file counts.
        $this->uploadApi($uri, ['proofs' => [new UploadedFile($svg, 'x.png', 'image/png', null, true)]])
            ->assertStatus(422)->assertJsonValidationErrors('proofs.0');
        $this->uploadApi($uri, ['proofs' => [new UploadedFile($html, 'x.pdf', 'application/pdf', null, true)]])
            ->assertStatus(422)->assertJsonValidationErrors('proofs.0');
        $this->assertSame(0, TaskProof::count());

        $this->uploadApi($uri, ['proofs' => [$this->proofFile('ok.png')]])->assertOk();
        $this->assertSame('image/png', TaskProof::firstOrFail()->mime_type);
    }

    public function test_resaving_with_a_changed_note_or_proofs_supersedes_and_never_deletes_proofs(): void
    {
        $t = $this->template();
        $step = $this->step($t, ['answer_type' => 'number', 'proof_type' => 'photo']);
        $task = $this->makeInstance($t);
        $uri = $this->tasksUri('/'.$task->id.'/steps/'.$step->id);

        $this->uploadApi($uri, ['value' => '5', 'proofs' => [$this->proofFile('a.jpg')]])->assertOk();
        $original = TaskProof::firstOrFail();

        // Same value and note, new proof: a new version; the first proof stays on the old one.
        $this->uploadApi($uri, ['value' => '5', 'proofs' => [$this->proofFile('b.jpg')]])->assertOk();

        $this->assertSame(2, TaskStepResult::count());
        $this->assertNotNull($original->fresh());
        $this->assertSame($original->result_id, TaskStepResult::query()->mistaken()->firstOrFail()->id);
        $this->assertSame(1, TaskStepResult::query()->current()->firstOrFail()->proofs()->count());
        Storage::disk('public')->assertExists($original->file_path);

        // A note on its own is a change too.
        $this->uploadApi($uri, ['value' => '5', 'note' => 'recounted'])->assertOk();
        $this->assertSame(3, TaskStepResult::count());
        $this->assertSame(2, TaskStepResult::query()->mistaken()->count());
    }

    private function pdfFile(string $name = 'note.pdf'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($path, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");

        return new UploadedFile($path, $name, 'application/pdf', null, true);
    }

    public function test_an_image_step_is_completed_by_an_uploaded_photo_as_well_as_a_camera_screenshot(): void
    {
        $t = $this->template();
        $camera = $this->step($t, ['position' => 1, 'answer_type' => 'none', 'proof_type' => 'camera', 'camera_tile' => 'register', 'proof_required' => true]);
        $either = $this->step($t, ['position' => 2, 'answer_type' => 'none', 'proof_type' => 'camera_or_photo', 'proof_required' => true]);
        $task = $this->makeInstance($t);

        // An attached photo on a camera step: kind photo, no tile needed.
        $a = $this->uploadApi($this->tasksUri('/'.$task->id.'/steps/'.$camera->id), [
            'proofs' => [$this->proofFile('phone.jpg')],
            'proof_kinds' => ['photo'],
        ])->assertOk();
        $this->assertSame('photo', $a->json('task.steps.0.result.proofs.0.kind'));

        // No kind sent on a camera_or_photo step: an image is a photo.
        $b = $this->uploadApi($this->tasksUri('/'.$task->id.'/steps/'.$either->id), ['proofs' => [$this->proofFile('x.jpg')]])->assertOk();
        $this->assertSame('photo', $b->json('task.steps.1.result.proofs.0.kind'));
        $this->assertSame('image/png', $b->json('task.steps.1.result.proofs.0.mime_type'));

        // A real screenshot is still a camera proof.
        $this->uploadApi($this->tasksUri('/'.$task->id.'/steps/'.$either->id), [
            'proofs' => [$this->proofFile('shot.png')], 'proof_kinds' => ['camera'], 'proof_tiles' => ['register'],
        ])->assertOk()->assertJsonPath('task.steps.1.result.proofs.0.kind', 'camera');

        $this->postJson('/api/engine/'.$this->tasksUri('/'.$task->id.'/complete'), [], $this->headers())->assertOk()->assertJsonPath('status', 'done');

        // An image step takes images only, judged by the file itself.
        $t2 = $this->template();
        $photo = $this->step($t2, ['answer_type' => 'none', 'proof_type' => 'photo']);
        $task2 = $this->makeInstance($t2);
        $this->uploadApi($this->tasksUri('/'.$task2->id.'/steps/'.$photo->id), ['proofs' => [$this->pdfFile()]])
            ->assertStatus(422)->assertJsonValidationErrors('proofs.0');
    }

    public function test_a_note_can_carry_attachments_on_any_step_even_one_without_proof(): void
    {
        $t = $this->template();
        $step = $this->step($t, ['answer_type' => 'text', 'proof_type' => 'none']);
        $task = $this->makeInstance($t);
        $uri = $this->tasksUri('/'.$task->id.'/steps/'.$step->id);

        $response = $this->uploadApi($uri, [
            'value' => 'all good',
            'note' => 'see the receipt',
            'attachments' => [$this->proofFile('receipt.png'), $this->pdfFile('invoice.pdf')],
        ])->assertOk();

        $result = $response->json('task.steps.0.result');
        $this->assertSame([], $result['proofs']);
        $this->assertCount(2, $result['attachments']);
        $this->assertSame(['id', 'url', 'mime_type', 'original_name'], array_keys($result['attachments'][0]));
        $this->assertSame(['receipt.png', 'invoice.pdf'], array_column($result['attachments'], 'original_name'));
        $this->assertSame(['image/png', 'application/pdf'], array_column($result['attachments'], 'mime_type'));
        $this->assertStringContainsString('/storage/perfect-day/'.self::STORE.'/2026-12-03/', $result['attachments'][0]['url']);
        $this->assertSame(['attachment', 'attachment'], TaskProof::query()->orderBy('id')->pluck('kind')->all());

        // Proofs on a step without proof are still refused.
        $this->uploadApi($uri, ['value' => 'all good', 'proofs' => [$this->proofFile('a.jpg')]])
            ->assertStatus(422)->assertJsonValidationErrors('proofs');

        // The same type whitelist as proofs.
        $html = tempnam(sys_get_temp_dir(), 'html');
        file_put_contents($html, '<html><script>alert(1)</script></html>');
        $this->uploadApi($uri, ['value' => 'all good', 'attachments' => [new UploadedFile($html, 'x.pdf', 'application/pdf', null, true)]])
            ->assertStatus(422)->assertJsonValidationErrors('attachments.0');
    }

    public function test_an_attachment_is_never_a_proof(): void
    {
        $t = $this->template();
        $step = $this->step($t, ['answer_type' => 'none', 'proof_type' => 'photo', 'proof_required' => true]);
        $task = $this->makeInstance($t);
        $uri = $this->tasksUri('/'.$task->id.'/steps/'.$step->id);
        $complete = '/api/engine/'.$this->tasksUri('/'.$task->id.'/complete');

        // Attachments alone do not satisfy a required proof.
        $this->uploadApi($uri, ['note' => 'photo later', 'attachments' => [$this->proofFile('a.png'), $this->proofFile('b.png')]])
            ->assertOk()->assertJsonCount(0, 'task.steps.0.result.proofs')->assertJsonCount(2, 'task.steps.0.result.attachments');
        $this->postJson($complete, [], $this->headers())
            ->assertStatus(422)->assertJsonPath('missing.0.needs', ['proof']);

        // They do not count against a single-proof step either: one proof plus two attachments is fine.
        $this->uploadApi($uri, ['note' => 'photo later', 'proofs' => [$this->proofFile('real.png')]])
            ->assertOk()->assertJsonCount(1, 'task.steps.0.result.proofs')->assertJsonCount(2, 'task.steps.0.result.attachments');
        $this->postJson($complete, [], $this->headers())->assertOk()->assertJsonPath('status', 'done');
    }

    public function test_changing_attachments_supersedes_and_the_old_result_keeps_its_own(): void
    {
        $t = $this->template();
        $step = $this->step($t, ['answer_type' => 'none', 'proof_type' => 'none']);
        $task = $this->makeInstance($t);
        $uri = $this->tasksUri('/'.$task->id.'/steps/'.$step->id);

        $this->uploadApi($uri, ['note' => 'n', 'attachments' => [$this->proofFile('a.png'), $this->pdfFile('b.pdf')]])->assertOk();
        $first = TaskStepResult::query()->current()->firstOrFail();
        [$a, $b] = $first->attachments()->orderBy('id')->get()->all();

        // Nothing sent for attachments: they stay and, with nothing else changed, there is no new version.
        $this->uploadApi($uri, ['note' => 'n'])->assertOk()->assertJsonCount(2, 'task.steps.0.result.attachments');
        $this->assertSame(1, TaskStepResult::count());

        // Same list sent back: still no new version.
        $this->uploadApi($uri, ['note' => 'n', 'attachments_replace' => '1', 'keep_attachment_ids' => [$a->id, $b->id]])->assertOk();
        $this->assertSame(1, TaskStepResult::count());

        // A new file supersedes; like proofs, the ones to carry over are listed, and the old result keeps its own.
        $added = $this->uploadApi($uri, ['note' => 'n', 'attachments' => [$this->proofFile('c.png')], 'keep_attachment_ids' => [$a->id, $b->id]])->assertOk();
        $this->assertSame(2, TaskStepResult::count());
        $added->assertJsonCount(3, 'task.steps.0.result.attachments');
        $this->assertSame(2, $first->fresh()->attachments()->count());
        $this->assertTrue($first->fresh()->is_mistaken);

        // Dropping one through the keep list supersedes again; nothing is hard-deleted.
        $second = TaskStepResult::query()->current()->firstOrFail();
        $keep = $second->attachments()->orderBy('id')->first();
        $this->uploadApi($uri, ['note' => 'n', 'attachments_replace' => '1', 'keep_attachment_ids' => [$keep->id]])
            ->assertOk()->assertJsonCount(1, 'task.steps.0.result.attachments');
        $this->assertSame(3, TaskStepResult::count());
        $this->assertSame(3, $second->fresh()->attachments()->count());

        // The marker with nothing else removes the last ones.
        $this->uploadApi($uri, ['note' => 'n', 'attachments_replace' => '1'])
            ->assertOk()->assertJsonCount(0, 'task.steps.0.result.attachments');
        $this->assertSame(4, TaskStepResult::count());
        $this->assertSame(0, TaskStepResult::query()->current()->firstOrFail()->attachments()->count());
        $this->assertNotNull($a->fresh());
        Storage::disk('public')->assertExists($a->file_path);
    }

    public function test_another_managers_each_manager_task_is_a_404_for_the_caller(): void
    {
        $other = $this->otherUser();
        $each = $this->template(['fill_mode' => 'each_manager']);
        $step = $this->step($each, ['answer_type' => 'number']);
        $theirs = $this->makeInstance($each, ['occurrence_key' => 'k', 'assignee_key' => $other->id, 'assigned_user_id' => $other->id]);
        $uri = $this->tasksUri('/'.$theirs->id);

        $this->getApi($uri)->assertNotFound();
        $this->uploadApi($uri.'/steps/'.$step->id, ['value' => '1'])->assertNotFound();
        $this->sendApi('POST', $uri.'/complete')->assertNotFound();
        $this->sendApi('POST', $uri.'/skip', ['reason' => 'x'])->assertNotFound();
        $this->sendApi('POST', $uri.'/snooze', ['minutes' => 5])->assertNotFound();

        $mine = $this->makeInstance($each, ['occurrence_key' => 'm', 'assignee_key' => 9, 'assigned_user_id' => 9]);
        $this->getApi($this->tasksUri('/'.$mine->id))->assertOk();
    }

    public function test_a_report_keeps_its_note_in_the_note_column_and_returns_it(): void
    {
        $t = $this->template(['name' => 'Broken oven']);
        TaskTrigger::factory()->create(['template_id' => $t->id, 'store_id' => self::STORE, 'type' => 'report_it', 'frequency_type' => null]);

        $response = $this->sendApi('POST', $this->tasksUri('/report'), ['template_id' => $t->id, 'note' => 'Left oven is cold'])->assertCreated();

        $response->assertJsonPath('note', 'Left oven is cold')->assertJsonPath('source_ref', null);
        $row = TaskInstance::findOrFail($response->json('id'));
        $this->assertSame('Left oven is cold', $row->note);
        $this->assertNull($row->source_ref);

        $this->getApi($this->tasksUri('/'.$row->id))->assertJsonPath('note', 'Left oven is cold');
        $this->assertNull($this->makeInstance($t, ['occurrence_key' => 'z'])->note);
    }

    // ─── who filed, who skipped, icon and roles ───────────────────────

    public function test_the_instance_names_who_filed_and_who_skipped_it_and_the_template_icon_and_roles(): void
    {
        $t = $this->template(['icon' => 'wrench']);
        TaskTemplateRole::create(['template_id' => $t->id, 'role_name' => 'Store Manager']);
        TaskTemplateRole::create(['template_id' => $t->id, 'role_name' => 'Shift Leader']);
        $this->otherUser();
        $task = $this->makeInstance($t, ['created_by_user_id' => 10, 'occurrence_key' => 'a']);
        $plain = $this->makeInstance($this->template(), ['occurrence_key' => 'b']);

        $shown = $this->getApi($this->tasksUri('/'.$task->id))->assertOk();
        $shown->assertJsonPath('created_by', ['id' => 10, 'name' => 'Sam Rowe'])
            ->assertJsonPath('skipped_by', null)
            ->assertJsonPath('cancelled_by', null)
            ->assertJsonPath('cancelled_at', null)
            ->assertJsonPath('template.icon', 'wrench')
            ->assertJsonPath('template.roles', ['Store Manager', 'Shift Leader']);
        $this->getApi($this->tasksUri('/'.$plain->id))->assertJsonPath('created_by', null)->assertJsonPath('template.icon', null)->assertJsonPath('template.roles', []);

        $this->sendApi('POST', $this->tasksUri('/'.$task->id.'/skip'), ['reason' => 'Oven is down'])
            ->assertOk()->assertJsonPath('skipped_by', ['id' => 9, 'name' => 'Dana Whitfield'])->assertJsonPath('created_by.name', 'Sam Rowe');
        $this->assertSame(9, $task->fresh()->skipped_by_user_id);

        // The list and the range carry the same fields; reopening clears who skipped it.
        $this->assertSame('Dana Whitfield', collect($this->getApi($this->tasksUri())->json('tasks'))->firstWhere('id', $task->id)['skipped_by']['name']);
        $range = collect($this->getApi($this->tasksUri('/range?from=2026-12-01&to=2026-12-31'))->json('tasks'))->firstWhere('id', $task->id);
        $this->assertSame(['wrench', 9, 10], [$range['template']['icon'], $range['skipped_by']['id'], $range['created_by']['id']]);

        $this->sendApi('POST', $this->tasksUri('/'.$task->id.'/reopen'))->assertOk()->assertJsonPath('skipped_by', null)->assertJsonPath('status', 'open');
        $this->assertNull($task->fresh()->skipped_by_user_id);
    }

    public function test_a_filed_report_names_its_reporter(): void
    {
        $t = $this->template();
        TaskTrigger::factory()->create(['template_id' => $t->id, 'store_id' => self::STORE, 'type' => 'report_it', 'frequency_type' => null]);

        $this->sendApi('POST', $this->tasksUri('/report'), ['template_id' => $t->id])
            ->assertCreated()->assertJsonPath('created_by', ['id' => 9, 'name' => 'Dana Whitfield']);
    }

    public function test_the_report_picker_carries_the_icon(): void
    {
        $t = $this->template(['name' => 'Broken oven', 'icon' => 'flame']);
        TaskTrigger::factory()->create(['template_id' => $t->id, 'store_id' => self::STORE, 'type' => 'report_it', 'frequency_type' => null]);

        $this->assertSame('flame', $this->getApi($this->tasksUri())->assertOk()->json('report_it.0.icon'));
    }

    // ─── range by template ────────────────────────────────────────────

    public function test_range_can_be_narrowed_to_one_template(): void
    {
        $a = $this->template();
        $b = $this->template();
        $inA = $this->makeInstance($a, ['business_date' => '2026-11-20', 'occurrence_key' => 'a1']);
        $this->makeInstance($b, ['business_date' => '2026-11-20', 'occurrence_key' => 'b1']);
        $this->makeInstance($a, ['business_date' => '2026-11-21', 'occurrence_key' => 'a2']);

        $both = $this->getApi($this->tasksUri('/range?from=2026-11-01&to=2026-11-30'))->assertOk();
        $this->assertCount(3, $both->json('tasks'));

        $one = $this->getApi($this->tasksUri('/range?from=2026-11-01&to=2026-11-30&template_id='.$a->id))->assertOk();
        $this->assertSame([$inA->id, $inA->id + 2], collect($one->json('tasks'))->pluck('id')->all());

        $this->assertSame([], $this->getApi($this->tasksUri('/range?from=2026-11-01&to=2026-11-30&template_id=99999'))->json('tasks'));
        $this->getApi($this->tasksUri('/range?from=2026-11-01&to=2026-11-30&template_id=abc'))->assertStatus(422)->assertJsonValidationErrors('template_id');
    }

    // ─── cancel a report filed by mistake ─────────────────────────────

    private function filedReport(array $attributes = []): TaskInstance
    {
        return $this->makeInstance($this->template(), $attributes + ['source_type' => 'report_it', 'created_by_user_id' => 9, 'occurrence_key' => 'rep:'.++$this->reports]);
    }

    private int $reports = 0;

    public function test_the_reporter_can_cancel_an_untouched_report_and_it_leaves_the_lists(): void
    {
        $t = $this->template(['name' => 'Broken oven']);
        TaskTrigger::factory()->create(['template_id' => $t->id, 'store_id' => self::STORE, 'type' => 'report_it', 'frequency_type' => null]);
        $id = $this->sendApi('POST', $this->tasksUri('/report'), ['template_id' => $t->id, 'note' => 'oops'])->assertCreated()->json('id');
        $kept = $this->filedReport();

        $this->sendApi('POST', $this->tasksUri('/'.$id.'/cancel'))
            ->assertOk()
            ->assertJsonPath('id', $id)
            ->assertJsonPath('status', 'cancelled')
            ->assertJsonPath('cancelled_at', '2026-12-04T03:00:00Z')
            ->assertJsonPath('cancelled_by', ['id' => 9, 'name' => 'Dana Whitfield'])
            ->assertJsonPath('created_by.id', 9);

        $row = TaskInstance::findOrFail($id);
        $this->assertSame(['cancelled', 9], [$row->status, $row->cancelled_by_user_id]);

        // Out of the day's list and the default range, like every cancelled task; still there when asked for by status.
        $this->assertSame([$kept->id], collect($this->getApi($this->tasksUri())->json('tasks'))->pluck('id')->all());
        $this->assertSame([$kept->id], collect($this->getApi($this->tasksUri('/range?from=2026-12-01&to=2026-12-31'))->json('tasks'))->pluck('id')->all());
        $this->assertSame([$id], collect($this->getApi($this->tasksUri('/range?from=2026-12-01&to=2026-12-31&status=cancelled'))->json('tasks'))->pluck('id')->all());

        // It is final: nothing more can be done to it.
        $this->sendApi('POST', $this->tasksUri('/'.$id.'/cancel'))->assertStatus(409);
        $this->sendApi('POST', $this->tasksUri('/'.$id.'/skip'), ['reason' => 'x'])->assertStatus(409);
        $this->sendApi('POST', $this->tasksUri('/'.$id.'/reopen'))->assertStatus(409);
    }

    public function test_a_report_whose_approval_is_still_pending_and_unanswered_can_be_cancelled(): void
    {
        $task = $this->filedReport();
        $this->approval($task, 'Area Coach');

        $this->sendApi('POST', $this->tasksUri('/'.$task->id.'/cancel'))->assertOk()->assertJsonPath('status', 'cancelled');
    }

    public function test_only_the_one_who_filed_the_report_may_cancel_it(): void
    {
        $this->otherUser();
        $task = $this->filedReport(['created_by_user_id' => 10]);

        $this->sendApi('POST', $this->tasksUri('/'.$task->id.'/cancel'))
            ->assertStatus(403)->assertJsonPath('message', 'Only the one who filed this report can cancel it.');

        $this->assertSame('open', $task->fresh()->status);
        $this->assertNull($task->fresh()->cancelled_by_user_id);
    }

    public function test_a_report_that_has_an_answer_cannot_be_cancelled(): void
    {
        $task = $this->filedReport();
        $step = $this->step($task->template, ['answer_type' => 'text']);

        $this->uploadApi($this->tasksUri('/'.$task->id.'/steps/'.$step->id), ['value' => 'broken'])->assertOk();

        $this->sendApi('POST', $this->tasksUri('/'.$task->id.'/cancel'))
            ->assertStatus(409)->assertJsonPath('message', 'A report with an answer cannot be cancelled.');
        $this->assertSame('open', $task->fresh()->status);
    }

    public function test_a_task_that_is_not_a_report_cannot_be_cancelled(): void
    {
        $task = $this->makeInstance($this->template(), ['created_by_user_id' => 9]);

        $this->sendApi('POST', $this->tasksUri('/'.$task->id.'/cancel'))
            ->assertStatus(409)->assertJsonPath('message', 'Only a report can be cancelled.');
        $this->assertSame('open', $task->fresh()->status);
    }

    public function test_a_report_that_was_decided_or_is_not_open_cannot_be_cancelled(): void
    {
        $approved = $this->filedReport(['status' => 'done', 'completed_by_user_id' => 9, 'completed_at' => now()]);
        $this->approval($approved, 'Area Coach', ['status' => TaskApproval::APPROVED, 'decided_by_user_id' => 10, 'decided_at' => now()]);
        $done = $this->filedReport(['status' => 'done']);
        $skipped = $this->filedReport(['status' => 'skipped']);

        $this->sendApi('POST', $this->tasksUri('/'.$approved->id.'/cancel'))
            ->assertStatus(409)->assertJsonPath('message', 'A report that was decided cannot be cancelled.');
        $this->sendApi('POST', $this->tasksUri('/'.$done->id.'/cancel'))->assertStatus(409)->assertJsonPath('message', 'Only an open report can be cancelled.');
        $this->sendApi('POST', $this->tasksUri('/'.$skipped->id.'/cancel'))->assertStatus(409);

        $this->assertSame(['done', 'done', 'skipped'], [$approved->fresh()->status, $done->fresh()->status, $skipped->fresh()->status]);
    }

    public function test_cancelling_is_a_404_for_another_store_or_another_managers_task(): void
    {
        $task = $this->filedReport();
        $this->otherUser();
        $theirs = $this->filedReport(['assignee_key' => 10, 'assigned_user_id' => 10, 'created_by_user_id' => 9]);

        $this->sendApi('POST', $this->tasksUri('/'.$task->id.'/cancel', self::OTHER_STORE))->assertNotFound();
        $this->sendApi('POST', $this->tasksUri('/'.$theirs->id.'/cancel'))->assertNotFound();
        $this->sendApi('POST', $this->tasksUri('/999/cancel'))->assertNotFound();
    }
}
