<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskInstance;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SetsUpPerfectDayCommands;

/** shift_start / shift_end / clock_out from the faked OperationsPizza feeds. */
class GenerateShiftTasksTest extends TestCase
{
    use SetsUpPerfectDayCommands;

    private array $shiftRows = [];

    private array $clockRows = [];

    private bool $feedsDown = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPerfectDayCommands();
        $this->store();

        Http::fake(function (Request $request) {
            if ($this->feedsDown) {
                return Http::response('boom', 500);
            }

            return Http::response(['data' => str_contains($request->url(), 'clock-outs') ? $this->clockRows : $this->shiftRows]);
        });

        Carbon::setTestNow('2026-12-03 15:00:00');
    }

    private function generate(): void
    {
        $this->artisan('tasks:generate')->assertSuccessful();
    }

    private function shift(int $assignment, string $start, string $end, array $extra = []): array
    {
        return $extra + [
            'shift_id' => 100 + $assignment, 'assignment_id' => $assignment, 'assignment_status' => 'assigned',
            'covers_assignment_id' => null, 'store_number' => '03795-00001', 'employee_id' => 500 + $assignment,
            'employee_name' => "Employee {$assignment}", 'position' => 'Cashier',
            'starts_at_utc' => Carbon::parse($start, 'UTC')->format('Y-m-d\TH:i:s\Z'),
            'ends_at_utc' => Carbon::parse($end, 'UTC')->format('Y-m-d\TH:i:s\Z'),
            'absence_reason' => null, 'has_unpublished_changes' => false,
        ];
    }

    public function test_shift_start_at_minus_120_minus_30_and_0_from_the_feed(): void
    {
        $early = $this->template();
        $reminder = $this->template();
        $atStart = $this->template();
        $this->trigger($early, 'shift_start', ['offset_minutes' => -120, 'appear_before_minutes' => 30, 'late_after_minutes' => 15]);
        $this->trigger($reminder, 'shift_start', ['offset_minutes' => -30]);
        $this->trigger($atStart, 'shift_start', ['offset_minutes' => 0]);

        $this->shiftRows = [
            // Tomorrow 08:00 Chicago.
            $this->shift(11, '2026-12-04 14:00', '2026-12-04 22:00'),
            // Released: no instance.
            $this->shift(12, '2026-12-04 14:00', '2026-12-04 22:00', ['assignment_status' => 'released']),
            // The day after tomorrow: not yet.
            $this->shift(13, '2026-12-05 14:00', '2026-12-05 22:00'),
            // Another store's shift is not ours.
            $this->shift(14, '2026-12-04 14:00', '2026-12-04 22:00', ['store_number' => '03795-00099']),
        ];

        $this->generate();

        $due = fn ($template) => $this->instances()->where('template_id', $template->id)->values();
        $this->assertCount(1, $due($early));
        $this->assertSame($this->at('2026-12-04 12:00'), $due($early)[0]->due_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-04 11:30'), $due($early)[0]->appears_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-04 12:15'), $due($early)[0]->late_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-04 13:30'), $due($reminder)[0]->due_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-04 14:00'), $due($atStart)[0]->due_at->toDateTimeString());

        $row = $due($atStart)[0];
        $this->assertSame('shift', $row->source_type);
        $this->assertSame('11', $row->source_ref);
        $this->assertSame('shift:11', $row->occurrence_key);
        $this->assertSame(511, $row->subject_employee_id);
        $this->assertSame('Employee 11', $row->subject_name);
        $this->assertSame('2026-12-04', $row->business_date->toDateString());
        $this->assertSame(0, $row->assignee_key);

        // One call, for every store, in UTC with a trailing Z, with the secret.
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            return str_starts_with($request->url(), 'https://operations.test/api/v1/perfect-day/shifts?')
                && $request->hasHeader('X-Secret-Key', 'test-secret')
                && $request['from'] === '2026-12-03T13:00:00Z'
                && $request['to'] === '2026-12-06T05:59:59Z'
                && ! isset($request['stores']);
        });

        $this->generate();
        $this->assertCount(3, $this->instances());
    }

    public function test_shift_end_is_keyed_apart_from_shift_start(): void
    {
        $template = $this->template();
        $this->trigger($template, 'shift_start');
        $this->trigger($template, 'shift_end', ['offset_minutes' => -15]);
        $this->shiftRows = [$this->shift(11, '2026-12-04 14:00', '2026-12-04 22:00')];

        $this->generate();

        $this->assertSame(['shift:11', 'shift:11:end'], $this->instances()->pluck('occurrence_key')->all());
        $this->assertSame($this->at('2026-12-04 21:45'), $this->instances()->last()->due_at->toDateTimeString());
    }

    public function test_a_shift_covered_by_someone_else_goes_to_the_covering_employee(): void
    {
        $this->trigger($this->template(), 'shift_start');
        $this->shiftRows = [
            $this->shift(11, '2026-12-04 14:00', '2026-12-04 22:00', ['assignment_status' => 'released']),
            $this->shift(21, '2026-12-04 14:00', '2026-12-04 22:00', ['covers_assignment_id' => 11]),
        ];

        $this->generate();

        $this->assertSame(['shift:21'], $this->instances()->pluck('occurrence_key')->all());
        $this->assertSame('Employee 21', $this->instances()[0]->subject_name);
    }

    public function test_a_released_assignment_cancels_its_open_instances(): void
    {
        $this->trigger($this->template(), 'shift_start', ['offset_minutes' => -60]);
        $this->shiftRows = [
            $this->shift(11, '2026-12-04 14:00', '2026-12-04 22:00'),
            $this->shift(12, '2026-12-04 15:00', '2026-12-04 22:00'),
        ];
        $this->generate();
        $this->assertSame(['open', 'open'], $this->instances()->pluck('status')->all());

        // 11 is released; 12 comes back unchanged. A done instance is never cancelled.
        $done = TaskInstance::query()->where('source_ref', '12')->first();
        $this->shiftRows = [
            $this->shift(11, '2026-12-04 14:00', '2026-12-04 22:00', ['assignment_status' => 'released']),
            $this->shift(12, '2026-12-04 15:00', '2026-12-04 22:00'),
        ];
        $this->generate();

        $this->assertSame('cancelled', TaskInstance::query()->where('source_ref', '11')->first()->status);
        $this->assertSame('open', $done->fresh()->status);

        $done->update(['status' => 'done']);
        $this->shiftRows = [$this->shift(12, '2026-12-04 15:00', '2026-12-04 22:00', ['assignment_status' => 'released'])];
        $this->generate();
        $this->assertSame('done', $done->fresh()->status);
    }

    public function test_an_assignment_missing_from_the_feed_is_cancelled_only_inside_the_window(): void
    {
        $template = $this->template();
        $this->trigger($template, 'shift_start', ['offset_minutes' => -60]);
        $this->shiftRows = [$this->shift(11, '2026-12-04 14:00', '2026-12-04 22:00')];
        $this->generate();

        // Older than the 2 h window: the feed could not have returned it, so it stays.
        $old = TaskInstance::factory()->create([
            'template_id' => $template->id, 'source_type' => 'shift', 'source_ref' => '99',
            'occurrence_key' => 'shift:99', 'due_at' => '2026-12-03 07:00:00',
        ]);

        $this->shiftRows = [];
        $this->generate();

        $this->assertSame('cancelled', TaskInstance::query()->where('source_ref', '11')->first()->status);
        $this->assertSame('open', $old->fresh()->status);
    }

    public function test_when_the_feed_fails_nothing_is_created_or_cancelled(): void
    {
        $this->trigger($this->template(), 'shift_start');
        $this->trigger($this->template(), 'calendar');
        $this->shiftRows = [$this->shift(11, '2026-12-04 14:00', '2026-12-04 22:00')];
        $this->generate();
        $before = TaskInstance::query()->where('source_type', 'shift')->first();

        $this->feedsDown = true;
        $this->shiftRows = [];
        Carbon::setTestNow('2026-12-03 15:01:00');
        $this->generate();

        $this->assertSame('open', $before->fresh()->status);
        $this->assertSame(1, TaskInstance::query()->where('source_type', 'shift')->count());
        $this->assertSame(2, TaskInstance::query()->where('source_type', 'calendar')->count(), 'calendar still runs');
    }

    public function test_an_unreachable_or_unconfigured_operations_service_is_skipped_quietly(): void
    {
        $this->trigger($this->template(), 'shift_start');
        $this->trigger($this->template(), 'clock_out');
        config(['services.operations.base_url' => null]);

        $this->generate();

        Http::assertNothingSent();
        $this->assertCount(0, $this->instances());
    }

    public function test_no_http_call_when_no_shift_or_clock_trigger_exists(): void
    {
        $this->trigger($this->template(), 'calendar');

        $this->generate();

        Http::assertNothingSent();
    }

    public function test_clock_outs_make_one_instance_each_for_the_matching_store(): void
    {
        $template = $this->template();
        $this->trigger($template, 'clock_out', ['offset_minutes' => 5, 'late_after_minutes' => 20]);
        $this->clockRows = [
            ['segment_id' => 'seg-9', 'store_number' => '03795-00001', 'employee_id' => 501, 'employee_name' => 'Marco Rossi',
                'starts_at_utc' => '2026-12-03T07:00:00Z', 'ends_at_utc' => '2026-12-03T14:50:00Z'],
            ['segment_id' => 'seg-10', 'store_number' => '03795-00099', 'employee_id' => 502, 'employee_name' => 'Sara Lee',
                'starts_at_utc' => '2026-12-03T07:00:00Z', 'ends_at_utc' => '2026-12-03T14:55:00Z'],
        ];

        $this->generate();

        $rows = $this->instances();
        $this->assertCount(1, $rows);
        $this->assertSame('clock_out', $rows[0]->source_type);
        $this->assertSame('seg-9', $rows[0]->source_ref);
        $this->assertSame('clock:seg-9', $rows[0]->occurrence_key);
        $this->assertSame('Marco Rossi', $rows[0]->subject_name);
        $this->assertSame(501, $rows[0]->subject_employee_id);
        $this->assertSame($this->at('2026-12-03 14:55'), $rows[0]->due_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-03 15:15'), $rows[0]->late_at->toDateTimeString());
        $this->assertSame('2026-12-03', $rows[0]->business_date->toDateString());

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/api/v1/perfect-day/clock-outs?')
            && $request['since'] === '2026-12-03T09:00:00Z'
            && $request->hasHeader('X-Secret-Key', 'test-secret'));

        $this->generate();
        $this->assertCount(1, $this->instances());
    }

    public function test_each_manager_shift_tasks_fan_out_and_busy_days_apply(): void
    {
        $template = $this->template(['fill_mode' => 'each_manager'], ['Store Manager']);
        $this->trigger($template, 'shift_start', ['busy_days' => 'skip']);
        \App\Models\UserStoreRole::query()->create([
            'id' => 1, 'user_id' => 5, 'store_id' => '03795-00001', 'role_name' => 'Store Manager', 'active' => true,
        ]);
        \App\Models\PerfectDay\BusyDay::query()->create(['store_id' => null, 'date' => '2026-12-05', 'label' => 'x']);
        $this->shiftRows = [
            $this->shift(11, '2026-12-04 14:00', '2026-12-04 22:00'),
            $this->shift(12, '2026-12-05 14:00', '2026-12-05 22:00'),
        ];

        $this->generate();

        $rows = $this->instances();
        $this->assertCount(1, $rows);
        $this->assertSame(5, $rows[0]->assignee_key);
        $this->assertSame(5, $rows[0]->assigned_user_id);
        $this->assertSame('Employee 11', $rows[0]->subject_name);
    }

    public function test_a_call_off_closes_the_shift_tasks_answered_ones_done_the_rest_cancelled_with_the_reason(): void
    {
        $template = $this->template();
        $step = \App\Models\PerfectDay\TaskStep::factory()->create(['template_id' => $template->id]);
        $this->trigger($template, 'shift_start', ['offset_minutes' => -60]);
        $this->shiftRows = [
            $this->shift(11, '2026-12-04 14:00', '2026-12-04 22:00'),
            $this->shift(12, '2026-12-04 15:00', '2026-12-04 22:00'),
            $this->shift(13, '2026-12-04 16:00', '2026-12-04 22:00'),
        ];
        $this->generate();

        // The call-off was saved on 11; 12 has only a mistaken (superseded) result; 13 has none.
        $result = fn (string $ref, bool $mistaken) => \App\Models\PerfectDay\TaskStepResult::query()->create([
            'instance_id' => TaskInstance::query()->where('source_ref', $ref)->value('id'),
            'step_id' => $step->id, 'user_id' => 9, 'is_mistaken' => $mistaken,
        ]);
        $result('11', false);
        $result('12', true);

        // The assignment is released (the call-off ran): 11 and 12 and 13 all come back released.
        $this->shiftRows = [
            $this->shift(11, '2026-12-04 14:00', '2026-12-04 22:00', ['assignment_status' => 'released']),
            $this->shift(12, '2026-12-04 15:00', '2026-12-04 22:00', ['assignment_status' => 'released']),
            $this->shift(13, '2026-12-04 16:00', '2026-12-04 22:00', ['assignment_status' => 'released']),
        ];
        $this->generate();

        $status = fn (string $ref) => TaskInstance::query()->where('source_ref', $ref)->value('status');
        // 11 carries the call-off: it is closed as done, by whoever answered it.
        $this->assertSame('done', $status('11'));
        $this->assertSame(9, TaskInstance::query()->where('source_ref', '11')->value('completed_by_user_id'));
        $this->assertSame('cancelled', $status('12'));
        $this->assertSame('cancelled', $status('13'));
        $this->assertSame('Called off: recorded in the schedule.', TaskInstance::query()->where('source_ref', '13')->value('cancel_reason'));

        // Nothing changes when the assignment then drops out of the feed altogether.
        $this->shiftRows = [];
        $this->generate();
        $this->assertSame('done', $status('11'));
    }

    public function test_an_open_shift_task_follows_a_moved_shift(): void
    {
        $template = $this->template();
        $this->trigger($template, 'shift_start', ['offset_minutes' => -60, 'appear_before_minutes' => 30, 'late_after_minutes' => 10]);
        $this->trigger($template, 'shift_end', ['offset_minutes' => 0]);
        $this->shiftRows = [$this->shift(11, '2026-12-04 14:00', '2026-12-04 22:00')];
        $this->generate();

        $start = fn () => TaskInstance::query()->where('occurrence_key', 'shift:11')->firstOrFail();
        $end = fn () => TaskInstance::query()->where('occurrence_key', 'shift:11:end')->firstOrFail();
        $this->assertSame($this->at('2026-12-04 13:00'), $start()->due_at->toDateTimeString());

        // The shift moves two hours later.
        $this->shiftRows = [$this->shift(11, '2026-12-04 16:00', '2026-12-05 00:00')];
        $this->generate();

        $this->assertSame(2, TaskInstance::query()->count(), 'moved, not duplicated');
        $this->assertSame($this->at('2026-12-04 15:00'), $start()->due_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-04 14:30'), $start()->appears_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-04 15:10'), $start()->late_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-05 00:00'), $end()->due_at->toDateTimeString());
        $this->assertSame('2026-12-04', $start()->business_date->toDateString());
        $this->assertSame('2026-12-04', $end()->business_date->toDateString());

        // To a day that is beyond tomorrow: it still follows, and the business date with it.
        $this->shiftRows = [$this->shift(11, '2026-12-05 15:00', '2026-12-05 23:00')];
        $this->generate();

        $this->assertSame(2, TaskInstance::query()->count());
        $this->assertSame($this->at('2026-12-05 14:00'), $start()->due_at->toDateTimeString());
        $this->assertSame('2026-12-05', $start()->business_date->toDateString());

        // A done one is left alone.
        $start()->update(['status' => 'done']);
        $this->shiftRows = [$this->shift(11, '2026-12-05 18:00', '2026-12-06 02:00')];
        $this->generate();
        $this->assertSame($this->at('2026-12-05 14:00'), $start()->due_at->toDateTimeString());
    }

    public function test_the_trigger_is_looked_up_again_when_the_instance_lost_its_trigger_id(): void
    {
        $template = $this->template();
        $old = $this->trigger($template, 'shift_start', ['offset_minutes' => -60]);
        $this->shiftRows = [$this->shift(11, '2026-12-04 14:00', '2026-12-04 22:00')];
        $this->generate();

        // The triggers were replaced (PUT task-templates/{id}/triggers): the id is gone, the offset changed.
        $old->delete();
        $this->trigger($template, 'shift_start', ['offset_minutes' => -90]);
        $instance = TaskInstance::query()->firstOrFail();
        $this->assertNull($instance->trigger_id);

        $this->generate();

        $this->assertSame($this->at('2026-12-04 12:30'), $instance->fresh()->due_at->toDateTimeString());
        $this->assertSame(1, TaskInstance::query()->count());
    }

    public function test_an_undone_call_off_reopens_the_task_the_generator_cancelled(): void
    {
        $template = $this->template();
        $this->trigger($template, 'shift_start', ['offset_minutes' => -60, 'late_after_minutes' => 15]);
        $row = $this->shift(11, '2026-12-04 14:00', '2026-12-04 22:00');
        $this->shiftRows = [$row];
        $this->generate();

        $this->shiftRows = [['assignment_status' => 'released'] + $row];
        $this->generate();
        $instance = TaskInstance::query()->firstOrFail();
        $this->assertSame('cancelled', $instance->status);

        // The call-off is undone, and the shift is also an hour later now.
        $this->shiftRows = [$this->shift(11, '2026-12-04 15:00', '2026-12-04 22:00')];
        $this->generate();

        $instance->refresh();
        $this->assertSame('open', $instance->status);
        $this->assertSame($this->at('2026-12-04 14:00'), $instance->due_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-04 14:15'), $instance->late_at->toDateTimeString());
        $this->assertSame(1, TaskInstance::query()->count());

        // A task that was skipped by a person is not brought back.
        $instance->update(['status' => 'skipped']);
        $this->generate();
        $this->assertSame('skipped', $instance->fresh()->status);
    }

    public function test_a_no_call_no_show_recorded_in_the_schedule_closes_the_shift_tasks_and_their_follow_ups(): void
    {
        $confirm = $this->template(['name' => 'Confirm coming']);
        $arrival = $this->template(['name' => 'Arrived on time']);
        $call = $this->template(['name' => 'Call the employee']);
        $this->trigger($confirm, 'shift_start', ['offset_minutes' => -120]);
        $this->trigger($arrival, 'shift_start', ['offset_minutes' => 0]);
        $this->shiftRows = [
            $this->shift(21, '2026-12-03 17:00', '2026-12-03 23:00'),
            $this->shift(22, '2026-12-03 18:00', '2026-12-03 23:00'),
        ];
        $this->generate();

        // "No reply" on 21's confirmation opened a call task (same shift).
        $parent = TaskInstance::query()->where('template_id', $confirm->id)->where('source_ref', '21')->firstOrFail();
        $followUp = TaskInstance::query()->create([
            'template_id' => $call->id, 'store_id' => '03795-00001', 'business_date' => '2026-12-03', 'source_type' => 'follow_up',
            'source_ref' => '21', 'occurrence_key' => 'fu:'.$parent->id.':1', 'assignee_key' => 0, 'parent_instance_id' => $parent->id,
            'appears_at' => '2026-12-03 15:00:00', 'due_at' => '2026-12-03 16:30:00', 'status' => 'open',
        ]);

        // The manager recorded a no call no show in the scheduling screens: still assigned, with the reason.
        $this->shiftRows = [
            $this->shift(21, '2026-12-03 17:00', '2026-12-03 23:00', ['absence_reason' => 'No call no show']),
            $this->shift(22, '2026-12-03 18:00', '2026-12-03 23:00'),
        ];
        $this->generate();

        $of21 = TaskInstance::query()->where('source_ref', '21')->get();
        $this->assertCount(3, $of21);
        $this->assertSame(['cancelled'], $of21->pluck('status')->unique()->values()->all());
        $this->assertSame(['No call, no show: recorded in the schedule.'], $of21->pluck('cancel_reason')->unique()->values()->all());
        $this->assertSame('cancelled', $followUp->fresh()->status);

        // 22 is untouched, and running again neither revives 21's tasks nor makes new ones.
        $this->assertSame(['open'], TaskInstance::query()->where('source_ref', '22')->pluck('status')->unique()->values()->all());
        $this->generate();
        $this->assertSame(3, TaskInstance::query()->where('source_ref', '21')->count());
        $this->assertSame(['cancelled'], TaskInstance::query()->where('source_ref', '21')->pluck('status')->unique()->values()->all());
    }

    public function test_a_call_off_reason_is_named_and_an_undone_call_off_clears_it(): void
    {
        $this->trigger($this->template(), 'shift_start', ['offset_minutes' => -60]);
        $this->shiftRows = [$this->shift(31, '2026-12-04 14:00', '2026-12-04 22:00')];
        $this->generate();

        $this->shiftRows = [$this->shift(31, '2026-12-04 14:00', '2026-12-04 22:00', ['assignment_status' => 'released', 'absence_reason' => 'Sick'])];
        $this->generate();
        $task = TaskInstance::query()->where('source_ref', '31')->firstOrFail();
        $this->assertSame(['cancelled', 'Called off (Sick): recorded in the schedule.'], [$task->status, $task->cancel_reason]);

        // The call-off was undone: the task is back, without the reason.
        $this->shiftRows = [$this->shift(31, '2026-12-04 14:00', '2026-12-04 22:00')];
        $this->generate();
        $this->assertSame(['open', null], [$task->fresh()->status, $task->fresh()->cancel_reason]);
    }
}
