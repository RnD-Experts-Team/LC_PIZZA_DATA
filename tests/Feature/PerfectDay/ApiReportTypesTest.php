<?php

namespace Tests\Feature\PerfectDay;

use App\Models\Employee;
use App\Models\PerfectDay\TaskApproval;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTrigger;
use Illuminate\Support\Facades\Queue;

/** Report types on "Something happened", sending a report for approval, and the report subject. */
class ApiReportTypesTest extends ApiTestCase
{
    private function uri(string $suffix = ''): string
    {
        return 'stores/'.self::STORE.'/tasks'.$suffix;
    }

    /** A report_it template for the store with two active types (one needs an OK) and one that is turned off. */
    private function reportable(array $attributes = []): TaskTemplate
    {
        $t = $this->template($attributes + ['name' => 'Cash pull', 'category' => 'cash']);
        TaskTrigger::factory()->create(['template_id' => $t->id, 'store_id' => self::STORE, 'type' => 'report_it', 'frequency_type' => null]);
        $this->reportType($t, 'Drop');
        $this->reportType($t, 'Pull', 'Store Manager');
        $this->reportType($t, 'Old kind', 'Store Manager', false);

        return $t;
    }

    public function test_the_report_list_carries_the_active_types_in_order(): void
    {
        $t = $this->reportable();
        $plain = $this->template(['name' => 'Item turned off']);
        TaskTrigger::factory()->create(['template_id' => $plain->id, 'store_id' => self::STORE, 'type' => 'report_it', 'frequency_type' => null]);

        $report = collect($this->getApi($this->uri())->assertOk()->json('report_it'))->keyBy('id');

        $types = $report[$t->id]['types'];
        $this->assertSame(['Drop', 'Pull'], array_column($types, 'label'));
        $this->assertSame([[], ['Store Manager']], array_column($types, 'approval_roles'));
        $this->assertSame(['id', 'label', 'approval_roles'], array_keys($types[0]));
        $this->assertSame([], $report[$plain->id]['types']);
    }

    public function test_a_template_with_active_types_needs_one_picked(): void
    {
        $t = $this->reportable();

        $this->sendApi('POST', $this->uri('/report'), ['template_id' => $t->id])
            ->assertStatus(422)->assertJsonValidationErrors('report_type_id')->assertJsonPath('message', 'Pick a type');
        $this->assertSame(0, TaskInstance::count());
    }

    public function test_a_type_of_another_template_or_one_turned_off_is_refused(): void
    {
        $t = $this->reportable();
        $other = $this->reportable(['name' => 'Other report']);
        $off = $t->reportTypes()->where('label', 'Old kind')->first();
        $foreign = $other->reportTypes()->first();

        foreach ([$off->id, $foreign->id, 9999] as $id) {
            $this->sendApi('POST', $this->uri('/report'), ['template_id' => $t->id, 'report_type_id' => $id])
                ->assertStatus(422)->assertJsonValidationErrors('report_type_id');
        }

        $this->assertSame(0, TaskInstance::count());
    }

    public function test_a_report_keeps_its_type_and_a_template_without_types_needs_none(): void
    {
        $t = $this->reportable();
        $drop = $t->reportTypes()->where('label', 'Drop')->first();

        $json = $this->sendApi('POST', $this->uri('/report'), ['template_id' => $t->id, 'report_type_id' => $drop->id, 'note' => 'Till 2'])
            ->assertCreated()->json();

        $this->assertSame(['id' => $drop->id, 'label' => 'Drop'], $json['report_type']);
        $this->assertNull($json['approval']);
        $this->assertFalse($json['was_late']);
        $this->assertSame($drop->id, TaskInstance::findOrFail($json['id'])->report_type_id);

        $plain = $this->template();
        TaskTrigger::factory()->create(['template_id' => $plain->id, 'store_id' => self::STORE, 'type' => 'report_it', 'frequency_type' => null]);
        $this->sendApi('POST', $this->uri('/report'), ['template_id' => $plain->id])->assertCreated()->assertJsonPath('report_type', null);

        // A type cannot be forced onto a template that has none.
        $this->sendApi('POST', $this->uri('/report'), ['template_id' => $plain->id, 'report_type_id' => $drop->id])
            ->assertStatus(422)->assertJsonValidationErrors('report_type_id');
    }

    public function test_done_on_a_type_without_an_approval_role_is_done_and_asks_nobody(): void
    {
        $t = $this->reportable();
        $drop = $t->reportTypes()->where('label', 'Drop')->first();
        $id = $this->sendApi('POST', $this->uri('/report'), ['template_id' => $t->id, 'report_type_id' => $drop->id])->json('id');

        $this->sendApi('POST', $this->uri("/{$id}/complete"))->assertOk()->assertJsonPath('status', 'done')->assertJsonPath('approval', null);

        $this->assertSame(0, TaskApproval::count());
        $this->assertCount(0, $this->outbox());
    }

    public function test_mark_done_on_an_approval_type_waits_for_approval_and_asks_the_role_at_the_store(): void
    {
        $t = $this->reportable(['name' => 'Cash pull']);
        $this->step($t, ['answer_type' => 'text', 'answer_required' => true]);
        $pull = $t->reportTypes()->where('label', 'Pull')->first();
        $id = $this->sendApi('POST', $this->uri('/report'), ['template_id' => $t->id, 'report_type_id' => $pull->id])->json('id');

        // Missing steps are refused as before.
        $this->sendApi('POST', $this->uri("/{$id}/complete"))->assertStatus(422)->assertJsonPath('missing.0.needs', ['answer']);

        $stepId = $t->steps()->first()->id;
        $this->uploadApi($this->uri("/{$id}/steps/{$stepId}"), ['value' => '200 pulled'])->assertOk();

        $json = $this->sendApi('POST', $this->uri("/{$id}/complete"))->assertOk()->json();

        $this->assertSame('waiting_approval', $json['status']);
        $this->assertSame(['id' => 9, 'name' => 'Dana Whitfield'], $json['completed_by']);
        $this->assertSame('2026-12-04T03:00:00Z', $json['completed_at']);
        $this->assertSame([
            'status' => 'pending', 'role_names' => ['Store Manager'], 'requested_at' => '2026-12-04T03:00:00Z',
            'decided_by' => null, 'decided_at' => null, 'reason' => null,
        ], $json['approval']);

        $approval = TaskApproval::firstOrFail();
        $this->assertSame($id, $approval->instance_id);

        $events = $this->outbox();
        $this->assertCount(1, $events);
        $this->assertSame('notifications.v1.notification.role.send', $events[0]->subject);
        $data = $events[0]->payload['data'];
        $this->assertSame(['web', 'mobile'], $data['channels']);
        $this->assertSame(['Store Manager'], $data['roles']);
        $this->assertSame([self::STORE], $data['stores']);
        $this->assertSame('task_approval', $data['payload']['type']);
        $this->assertSame('Approve: Cash pull · Pull', $data['payload']['title']);
        $this->assertSame(self::STORE.' · Downtown · Dana Whitfield', $data['payload']['body']);
        $this->assertSame("/dashboard/perfect-day?tab=approve&task={$id}", $data['payload']['action_url']);
        Queue::assertPushed(\App\Jobs\PublishOutboxEventJob::class, 1);
    }

    public function test_a_report_waiting_for_approval_is_read_only_and_cannot_be_reopened(): void
    {
        $t = $this->reportable();
        $pull = $t->reportTypes()->where('label', 'Pull')->first();
        $step = $this->step($t, ['answer_type' => 'text']);
        $id = $this->sendApi('POST', $this->uri('/report'), ['template_id' => $t->id, 'report_type_id' => $pull->id])->json('id');
        $this->sendApi('POST', $this->uri("/{$id}/complete"))->assertOk();

        $this->uploadApi($this->uri("/{$id}/steps/{$step->id}"), ['value' => 'late edit'])->assertStatus(409);
        $this->sendApi('POST', $this->uri("/{$id}/complete"))->assertStatus(409);
        $this->sendApi('POST', $this->uri("/{$id}/skip"), ['reason' => 'x'])->assertStatus(409);
        $this->sendApi('POST', $this->uri("/{$id}/reopen"))->assertStatus(409);
    }

    public function test_an_approved_report_cannot_be_reopened_either(): void
    {
        $t = $this->reportable();
        $pull = $t->reportTypes()->where('label', 'Pull')->first();
        $id = $this->sendApi('POST', $this->uri('/report'), ['template_id' => $t->id, 'report_type_id' => $pull->id])->json('id');
        $this->sendApi('POST', $this->uri("/{$id}/complete"))->assertOk();
        $this->giveRole('Store Manager');
        $this->sendApi('POST', $this->uri("/{$id}/approve"))->assertOk()->assertJsonPath('status', 'done');

        $this->sendApi('POST', $this->uri("/{$id}/reopen"))->assertStatus(409);
    }

    public function test_was_late_is_true_only_for_a_task_finished_after_its_late_time(): void
    {
        $t = $this->template();
        $late = $this->makeInstance($t, ['status' => 'done', 'late_at' => now()->subMinutes(30), 'completed_at' => now()->subMinutes(5)]);
        $inTime = $this->makeInstance($t, ['status' => 'done', 'late_at' => now()->addMinutes(30), 'completed_at' => now()->subMinutes(5)]);
        $never = $this->makeInstance($t, ['status' => 'done', 'late_at' => null, 'completed_at' => now()]);
        $open = $this->makeInstance($t, ['late_at' => now()->subMinutes(30)]);

        $this->assertTrue($this->getApi($this->uri("/{$late->id}"))->json('was_late'));
        $this->assertFalse($this->getApi($this->uri("/{$inTime->id}"))->json('was_late'));
        $this->assertFalse($this->getApi($this->uri("/{$never->id}"))->json('was_late'));
        $this->assertFalse($this->getApi($this->uri("/{$open->id}"))->json('was_late'));
    }

    public function test_the_first_employee_step_of_a_report_sets_its_subject(): void
    {
        Employee::query()->create(['id' => 77, 'first_name' => 'Pat', 'last_name' => 'Lee', 'store_id' => self::STORE, 'active' => true]);
        Employee::query()->create(['id' => 78, 'first_name' => 'Kim', 'last_name' => 'Ray', 'store_id' => self::STORE, 'active' => true]);
        $t = $this->template();
        TaskTrigger::factory()->create(['template_id' => $t->id, 'store_id' => self::STORE, 'type' => 'report_it', 'frequency_type' => null]);
        $first = $this->step($t, ['position' => 1, 'answer_type' => 'employee']);
        $second = $this->step($t, ['position' => 2, 'answer_type' => 'employee']);
        $id = $this->sendApi('POST', $this->uri('/report'), ['template_id' => $t->id])->json('id');

        // The second employee step is about someone else: it does not move the subject.
        $this->uploadApi($this->uri("/{$id}/steps/{$second->id}"), ['employee_id' => 78])->assertOk();
        $this->assertNull(TaskInstance::find($id)->subject_employee_id);

        $this->uploadApi($this->uri("/{$id}/steps/{$first->id}"), ['employee_id' => 77])->assertOk()
            ->assertJsonPath('task.subject_employee_id', 77)->assertJsonPath('task.subject_name', 'Pat Lee');

        // A typed name is a subject too (no employee id); saving again moves it.
        $this->uploadApi($this->uri("/{$id}/steps/{$first->id}"), ['value' => 'Marco from Elm St'])->assertOk()
            ->assertJsonPath('task.subject_employee_id', null)->assertJsonPath('task.subject_name', 'Marco from Elm St');
    }

    public function test_a_calendar_task_never_takes_a_subject_from_its_steps(): void
    {
        Employee::query()->create(['id' => 77, 'first_name' => 'Pat', 'last_name' => 'Lee', 'store_id' => self::STORE, 'active' => true]);
        $t = $this->template();
        $step = $this->step($t, ['answer_type' => 'employee']);
        $task = $this->makeInstance($t);

        $this->uploadApi($this->uri("/{$task->id}/steps/{$step->id}"), ['employee_id' => 77])->assertOk();

        $this->assertNull($task->fresh()->subject_employee_id);
    }

    public function test_range_filters_by_subject_employee(): void
    {
        $t = $this->template();
        $about = $this->makeInstance($t, ['subject_employee_id' => 77, 'status' => 'done']);
        $this->makeInstance($t, ['subject_employee_id' => 78, 'status' => 'done']);
        $this->makeInstance($t, ['status' => 'done']);

        $ids = collect($this->getApi($this->uri('/range?from=2026-12-01&to=2026-12-31&subject_employee_id=77'))->assertOk()->json('tasks'))->pluck('id')->all();
        $this->assertSame([$about->id], $ids);

        $this->assertCount(3, $this->getApi($this->uri('/range?from=2026-12-01&to=2026-12-31'))->json('tasks'));
    }

    public function test_a_type_with_several_approval_roles_asks_all_of_them_and_keeps_them_as_requested(): void
    {
        $t = $this->reportable(['name' => 'Money owed']);
        $both = $this->reportType($t, 'Expense', ['Upper MGMT', 'Schedule Specialist']);
        $id = $this->sendApi('POST', $this->uri('/report'), ['template_id' => $t->id, 'report_type_id' => $both->id])->assertCreated()->json('id');

        $json = $this->sendApi('POST', $this->uri("/{$id}/complete"))->assertOk()->json();

        $this->assertSame('waiting_approval', $json['status']);
        $this->assertSame(['Upper MGMT', 'Schedule Specialist'], $json['approval']['role_names']);

        $events = $this->outbox();
        $this->assertCount(1, $events);
        $this->assertSame('notifications.v1.notification.role.send', $events[0]->subject);
        $this->assertSame(['Upper MGMT', 'Schedule Specialist'], $events[0]->payload['data']['roles']);

        // The head edits the type afterwards: the approval keeps the roles it asked.
        $both->approvalRoles()->delete();
        $both->approvalRoles()->create(['role_name' => 'Area Coach']);

        $this->assertSame(['Upper MGMT', 'Schedule Specialist'], TaskApproval::firstOrFail()->roles()->pluck('role_name')->all());
        $this->getApi($this->uri("/{$id}"))->assertOk()->assertJsonPath('approval.role_names', ['Upper MGMT', 'Schedule Specialist']);
    }
}
