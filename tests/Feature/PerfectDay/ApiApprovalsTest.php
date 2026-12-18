<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskApproval;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\Store;
use Illuminate\Support\Facades\Queue;

/** Deciding a report that waits for an OK, and the approvals list across stores. */
class ApiApprovalsTest extends ApiTestCase
{
    private function uri(int $instance, string $action, string $store = self::STORE): string
    {
        return "stores/{$store}/tasks/{$instance}/{$action}";
    }

    /** A report sent for approval by `$reporter` (default Sam), waiting on any one of the role(s). */
    private function waiting(string|array $role = 'Store Manager', string $store = self::STORE, ?TaskTemplate $template = null, ?int $reporter = null, string $at = '-10 minutes'): TaskInstance
    {
        $template ??= $this->template(['name' => 'Cash pull']);
        $type = $this->reportType($template, 'Pull', $role);
        $reporter ??= $this->otherUser()->id;

        $task = $this->makeInstance($template, [
            'store_id' => $store,
            'source_type' => 'report_it',
            'report_type_id' => $type->id,
            'status' => 'waiting_approval',
            'completed_by_user_id' => $reporter,
            'completed_at' => now()->modify($at),
            'occurrence_key' => 'rep:'.uniqid(),
        ]);

        $this->approval($task, $role, ['requested_at' => now()->modify($at)]);

        return $task;
    }

    public function test_the_holder_of_the_approval_role_approves_and_the_reporter_is_told(): void
    {
        $task = $this->waiting();
        $this->giveRole('Store Manager');

        $json = $this->sendApi('POST', $this->uri($task->id, 'approve'))->assertOk()->json();

        $this->assertSame('done', $json['status']);
        $this->assertSame('approved', $json['approval']['status']);
        $this->assertSame(['id' => 9, 'name' => 'Dana Whitfield'], $json['approval']['decided_by']);
        $this->assertSame('2026-12-04T03:00:00Z', $json['approval']['decided_at']);
        $this->assertNull($json['approval']['reason']);
        $this->assertSame('done', $task->fresh()->status);

        $events = $this->outbox();
        $this->assertCount(1, $events);
        $this->assertSame('notifications.v1.notification.send', $events[0]->subject);
        $data = $events[0]->payload['data'];
        $this->assertSame(['web', 'mobile'], $data['channels']);
        $this->assertSame(10, $data['users'][0]['id']);
        $this->assertSame('task_approved', $data['users'][0]['data']['type']);
        $this->assertSame('Cash pull approved by Dana Whitfield', $data['users'][0]['data']['title']);
        $this->assertSame('/dashboard/perfect-day?store='.self::STORE."&task={$task->id}", $data['users'][0]['data']['action_url']);
        Queue::assertPushed(\App\Jobs\PublishOutboxEventJob::class, 1);
    }

    public function test_rejecting_needs_a_reason_is_final_and_tells_the_reporter_why(): void
    {
        $task = $this->waiting();
        $this->giveRole('Store Manager');

        $this->sendApi('POST', $this->uri($task->id, 'reject'))->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->sendApi('POST', $this->uri($task->id, 'reject'), ['reason' => 'ab'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->assertSame('waiting_approval', $task->fresh()->status);
        $this->assertCount(0, $this->outbox());

        $json = $this->sendApi('POST', $this->uri($task->id, 'reject'), ['reason' => 'The count is off by 20'])->assertOk()->json();

        $this->assertSame('rejected', $json['status']);
        $this->assertSame('rejected', $json['approval']['status']);
        $this->assertSame('The count is off by 20', $json['approval']['reason']);
        $this->assertSame('Dana Whitfield', $json['approval']['decided_by']['name']);

        $data = $this->outbox()->last()->payload['data']['users'][0];
        $this->assertSame(10, $data['id']);
        $this->assertSame('task_rejected', $data['data']['type']);
        $this->assertSame('Cash pull rejected by Dana Whitfield', $data['data']['title']);
        $this->assertSame('The count is off by 20', $data['data']['body']);

        // Final: no second decision, and the reporter cannot reopen it.
        $this->sendApi('POST', $this->uri($task->id, 'approve'))->assertStatus(409);
        $this->actAs(\App\Models\User::findOrFail(10));
        $this->sendApi('POST', $this->uri($task->id, 'reopen'))->assertStatus(409);
    }

    public function test_a_second_decision_is_a_409_naming_who_decided(): void
    {
        $task = $this->waiting();
        $this->giveRole('Store Manager');
        $this->sendApi('POST', $this->uri($task->id, 'approve'))->assertOk();

        $this->sendApi('POST', $this->uri($task->id, 'approve'))->assertStatus(409)->assertJsonPath('message', 'Already decided by Dana Whitfield.');
        $this->sendApi('POST', $this->uri($task->id, 'reject'), ['reason' => 'too late'])->assertStatus(409);
        $this->assertCount(1, $this->outbox());
    }

    public function test_a_task_that_is_not_waiting_is_a_409_for_the_review_all_holder(): void
    {
        $this->tokenPermissions = ['review all tasks'];
        $open = $this->makeInstance($this->template());

        $this->sendApi('POST', $this->uri($open->id, 'approve'))->assertStatus(409)->assertJsonPath('message', 'This task is not waiting for approval.');
        $this->sendApi('POST', $this->uri(9999, 'approve'))->assertNotFound();
    }

    public function test_someone_without_the_role_at_the_store_is_a_403(): void
    {
        $task = $this->waiting('Store Manager');

        // No role at all, a different role here, and the right role at another store.
        $this->sendApi('POST', $this->uri($task->id, 'approve'))->assertForbidden();
        $this->giveRole('Shift Leader');
        $this->giveRole('Store Manager', self::OTHER_STORE);
        $this->sendApi('POST', $this->uri($task->id, 'approve'))->assertForbidden();
        $this->sendApi('POST', $this->uri($task->id, 'reject'), ['reason' => 'nope nope'])->assertForbidden();

        // An inactive role row does not count.
        $this->giveRole('Store Manager');
        \Illuminate\Support\Facades\DB::table('user_store_roles')->where('role_name', 'Store Manager')->where('store_id', self::STORE)->update(['active' => false]);
        $this->sendApi('POST', $this->uri($task->id, 'approve'))->assertForbidden();

        $this->assertSame('waiting_approval', $task->fresh()->status);
        $this->assertSame('pending', $task->approval->fresh()->status);
        $this->assertCount(0, $this->outbox());
    }

    public function test_the_reporter_may_approve_their_own_report(): void
    {
        $task = $this->waiting(reporter: 9);
        $this->giveRole('Store Manager');

        $this->sendApi('POST', $this->uri($task->id, 'approve'))->assertOk()->assertJsonPath('status', 'done');

        // They are told like anyone else.
        $this->assertSame(9, $this->outbox()->last()->payload['data']['users'][0]['id']);
    }

    public function test_a_review_all_holder_decides_any_pending_approval_and_is_recorded(): void
    {
        $task = $this->waiting('Store Manager');
        $other = $this->waiting('Area Coach', self::OTHER_STORE);
        $this->tokenPermissions = ['review all tasks'];

        $this->sendApi('POST', $this->uri($task->id, 'approve'))->assertOk()->assertJsonPath('approval.decided_by.id', 9);
        $this->sendApi('POST', $this->uri($other->id, 'reject', self::OTHER_STORE), ['reason' => 'not like this'])
            ->assertOk()->assertJsonPath('status', 'rejected')->assertJsonPath('approval.decided_by.name', 'Dana Whitfield');

        $this->assertSame(9, $task->approval->fresh()->decided_by_user_id);
    }

    public function test_the_list_holds_the_pending_approvals_the_caller_can_decide_oldest_first(): void
    {
        $this->giveRole('Store Manager');
        $newer = $this->waiting('Store Manager', at: '-5 minutes');
        $older = $this->waiting('Store Manager', at: '-30 minutes');
        $this->waiting('Area Coach');                                  // another role here
        $this->waiting('Store Manager', self::OTHER_STORE);            // my role, but not at that store
        $decided = $this->waiting('Store Manager', at: '-40 minutes');
        $decided->approval->update(['status' => 'approved']);
        $this->makeInstance($this->template(), ['status' => 'done']);   // not a report at all

        $json = $this->getApi('approvals?stores[]='.self::STORE.'&stores[]='.self::OTHER_STORE)->assertOk()->json();

        $this->assertSame([$older->id, $newer->id], array_column($json['approvals'], 'id'));
        $first = $json['approvals'][0];
        $this->assertSame('waiting_approval', $first['status']);
        $this->assertSame('pending', $first['approval']['status']);
        $this->assertSame('Pull', $first['report_type']['label']);
        $this->assertArrayHasKey('steps', $first);
        $this->assertSame('Sam Rowe', $first['completed_by']['name']);
    }

    public function test_one_request_batches_the_approvals_of_several_stores(): void
    {
        Store::create(['id' => 2, 'store_number' => self::OTHER_STORE, 'name' => 'Uptown', 'timezone' => 'America/Chicago', 'is_active' => true]);
        $this->giveRole('Store Manager');
        $this->giveRole('Area Coach', self::OTHER_STORE);
        $here = $this->waiting('Store Manager', at: '-10 minutes');
        $there = $this->waiting('Area Coach', self::OTHER_STORE, at: '-20 minutes');

        $both = $this->getApi('approvals?stores[]='.self::STORE.'&stores[]='.self::OTHER_STORE)->assertOk()->json('approvals');
        $this->assertSame([$there->id, $here->id], array_column($both, 'id'));

        // Only the stores asked.
        $this->assertSame([$here->id], array_column($this->getApi('approvals?stores[]='.self::STORE)->json('approvals'), 'id'));

        // No store, or none held: nothing to decide.
        $this->getApi('approvals')->assertStatus(422)->assertJsonValidationErrors('stores');
        $this->assertSame([], $this->getApi('approvals?stores[]=03795-00777')->json('approvals'));
    }

    public function test_a_review_all_holder_lists_every_pending_approval_at_the_stores_asked(): void
    {
        $a = $this->waiting('Store Manager');
        $b = $this->waiting('Area Coach', self::OTHER_STORE);
        $this->tokenPermissions = ['review all tasks'];

        $ids = array_column($this->getApi('approvals?stores[]='.self::STORE.'&stores[]='.self::OTHER_STORE)->json('approvals'), 'id');

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $ids);
    }

    public function test_an_approver_reads_the_report_but_an_ordinary_manager_does_not_see_another_managers_task(): void
    {
        $each = $this->template(['fill_mode' => 'each_manager', 'name' => 'Mine only']);
        $type = $this->reportType($each, 'Pull', 'Store Manager');
        $task = $this->makeInstance($each, [
            'occurrence_key' => 'a', 'assignee_key' => 10, 'assigned_user_id' => 10, 'report_type_id' => $type->id,
            'status' => 'waiting_approval', 'completed_by_user_id' => 10,
        ]);
        $this->approval($task, 'Store Manager');

        $this->getApi('stores/'.self::STORE."/tasks/{$task->id}")->assertNotFound();

        $this->giveRole('Store Manager');
        $this->getApi('stores/'.self::STORE."/tasks/{$task->id}")->assertOk()->assertJsonPath('approval.role_names', ['Store Manager']);
        $this->sendApi('POST', $this->uri($task->id, 'approve'))->assertOk();
    }

    public function test_a_report_waiting_on_several_roles_is_decided_by_the_holder_of_any_one_of_them(): void
    {
        $task = $this->waiting(['Store Manager', 'Upper MGMT']);

        // Neither role held: not listed, not decidable.
        $this->giveRole('Shift Leader');
        $this->assertSame([], $this->getApi('approvals?stores[]='.self::STORE)->json('approvals'));
        $this->sendApi('POST', $this->uri($task->id, 'approve'))->assertForbidden();

        // The second role alone is enough, and it can be held globally.
        $this->giveRole('Upper MGMT', null);
        $listed = $this->getApi('approvals?stores[]='.self::STORE)->assertOk()->json('approvals');
        $this->assertSame([$task->id], array_column($listed, 'id'));
        $this->assertSame(['Store Manager', 'Upper MGMT'], $listed[0]['approval']['role_names']);

        $this->sendApi('POST', $this->uri($task->id, 'approve'))->assertOk()->assertJsonPath('status', 'done');

        // The first decision is final, whoever holds the other role.
        $this->giveRole('Store Manager', self::STORE, 10);
        $this->actAs($this->otherUser());
        $this->sendApi('POST', $this->uri($task->id, 'reject'), ['reason' => 'too late'])->assertStatus(409);
    }

    public function test_the_holder_of_the_first_role_can_reject_and_the_other_role_then_finds_it_decided(): void
    {
        $task = $this->waiting(['Store Manager', 'Upper MGMT']);
        $this->giveRole('Store Manager');

        $this->sendApi('POST', $this->uri($task->id, 'reject'), ['reason' => 'Count is wrong'])->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertSame([], $this->getApi('approvals?stores[]='.self::STORE)->json('approvals'));
    }
}
