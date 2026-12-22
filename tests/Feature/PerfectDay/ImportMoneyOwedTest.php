<?php

namespace Tests\Feature\PerfectDay;

use App\Models\Employee;
use App\Models\PerfectDay\TaskApproval;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskStepResult;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTrigger;
use Database\Seeders\PerfectDayCatalogSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\SetsUpPerfectDayCommands;

class ImportMoneyOwedTest extends TestCase
{
    use SetsUpPerfectDayCommands;

    private const A = '03795-00001';

    private const B = '03795-00002';

    /** @var array<string, array<int, array<string, mixed>>> store number => the records the old system answers with */
    private array $records = [];

    private bool $hooksDown = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPerfectDayCommands();
        Carbon::setTestNow('2026-12-17 12:00:00');

        Schema::create('users', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('image_path')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
        $this->user(9, 'Dana Whitfield');
        $this->user(10, 'Greg Group');
        $this->user(11, 'Bianca Ingram');

        $this->store(self::A);
        $this->store(self::B, extra: ['is_active' => false]);

        Employee::query()->create(['id' => 77, 'first_name' => 'Pat', 'last_name' => 'Lee', 'store_id' => self::A, 'active' => true]);
        Employee::query()->create(['id' => 78, 'first_name' => 'Kim', 'middle_name' => 'Ann', 'last_name' => 'Ray', 'store_id' => self::A, 'active' => false]);
        Employee::query()->create(['id' => 79, 'first_name' => 'Sam', 'last_name' => 'Twin', 'store_id' => self::A, 'active' => true]);
        Employee::query()->create(['id' => 80, 'first_name' => 'sam', 'last_name' => 'twin', 'store_id' => self::A, 'active' => false]);
        // Same name at the other store: never a match for store A.
        Employee::query()->create(['id' => 81, 'first_name' => 'Jane', 'last_name' => 'Doe', 'store_id' => self::B, 'active' => true]);

        config(['services.hooks.base_url' => 'https://hooks.test/api', 'services.hooks.secret_key' => 'hooks-secret']);

        $this->seed(PerfectDayCatalogSeeder::class);
        Http::preventStrayRequests();
        $this->fakeHooks();
    }

    private function user(int $id, string $name): void
    {
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => "u{$id}@example.test", 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Registered once (the first matching stub wins): a test fills $records or flips $hooksDown instead of re-faking. */
    private function fakeHooks(): void
    {
        Http::fake(['hooks.test/*' => function (Request $request) {
            if ($this->hooksDown) {
                return Http::response(['message' => 'boom'], 500);
            }

            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $asked = $query['stores'][0];

            // The answer only carries the numeric suffix of the store number, and a label.
            return Http::response([
                'start_date' => $query['start_date'], 'end_date' => $query['end_date'],
                'stores' => [['store_label' => 'Somewhere - '.(int) substr($asked, -5), 'store_number' => (int) substr($asked, -5), 'feedbacks' => [], 'complaints' => [], 'money_owed' => $this->records[$asked] ?? []]],
            ]);
        }]);
    }

    /** A record as the old API sends it; $over replaces fields. */
    private function record(int $id, array $over = []): array
    {
        return $over + [
            'id' => $id, 'form_id' => "F{$id}", 'store_manager_full_name' => 'Dana Whitfield', 'manager_consulted_full_name' => null,
            'employee_full_name' => 'Pat Lee', 'store_label' => 'Chatterton - 1', 'expense_date' => '2026-11-20', 'week_number' => 47,
            'expense_description' => 'Missed tip on a delivery', 'expenses_amount' => '23.49', 'group_manager_full_name' => 'Greg Group',
            'approve' => 'Yes', 'notes' => null, 'rejection_reason' => null, 'bi_full_name' => 'Bianca Ingram', 'bi_approve' => 'Yes',
            'bi_notes' => null, 'bi_rejection_reason' => null, 'created_at' => '2026-11-21T15:30:00.000000Z', 'updated_at' => '2026-11-24T09:00:00.000000Z',
        ];
    }

    private function run_(array $options = []): string
    {
        $this->assertSame(0, Artisan::call('tasks:import-money-owed', $options));

        return str_replace("\r\n", "\n", Artisan::output());
    }

    private function owed(int $id): TaskInstance
    {
        return TaskInstance::query()->where('occurrence_key', "hooks-money-owed:{$id}")->firstOrFail();
    }

    private function answer(TaskInstance $instance, string $slug): ?TaskStepResult
    {
        $step = TaskTemplate::where('slug', 'report-money-owed')->firstOrFail()->steps()->where('slug', $slug)->firstOrFail();

        return TaskStepResult::where('instance_id', $instance->id)->where('step_id', $step->id)->where('is_mistaken', false)->first();
    }

    public function test_a_record_becomes_a_money_owed_report_with_every_field_in_place(): void
    {
        $this->records[self::A] = [$this->record(5)];

        $out = $this->run_();

        $this->assertSame("money owed: 1 imported, 0 already there\n", $out);

        $instance = $this->owed(5);
        $template = TaskTemplate::where('slug', 'report-money-owed')->firstOrFail();
        $this->assertSame($template->id, $instance->template_id);
        $this->assertSame(self::A, $instance->store_id);
        $this->assertSame(0, $instance->assignee_key);
        $this->assertSame('report_it', $instance->source_type);
        $this->assertSame('F5', $instance->source_ref);
        $this->assertNull($instance->report_type_id);
        $this->assertSame('2026-11-20', $instance->business_date->toDateString());
        $this->assertSame('2026-11-21 15:30:00', $instance->appears_at->toDateTimeString());
        $this->assertSame('2026-11-21 15:30:00', $instance->due_at->toDateTimeString());
        $this->assertSame('2026-11-21 15:30:00', $instance->completed_at->toDateTimeString());
        $this->assertSame('2026-11-21 15:30:00', $instance->created_at->toDateTimeString());
        $this->assertSame('2026-11-24 09:00:00', $instance->updated_at->toDateTimeString());
        $this->assertSame(9, $instance->created_by_user_id);
        $this->assertSame(9, $instance->completed_by_user_id);
        $this->assertSame(TaskTrigger::where('template_id', $template->id)->where('store_id', self::A)->where('type', 'report_it')->value('id'), $instance->trigger_id);

        // Pat Lee is the one employee of store A with that name.
        $this->assertSame(77, $instance->subject_employee_id);
        $this->assertSame('Pat Lee', $instance->subject_name);
        $employee = $this->answer($instance, 'employee');
        $this->assertSame(77, $employee->employee_id);
        $this->assertNull($employee->value_text);
        $this->assertSame(9, $employee->user_id);
        $this->assertSame('2026-11-21 15:30:00', $employee->created_at->toDateTimeString());
        $this->assertSame('23.4900', (string) $this->answer($instance, 'amount')->value_number);
        $this->assertSame('Missed tip on a delivery', $this->answer($instance, 'why')->value_text);
        $this->assertSame('2026-11-20', $this->answer($instance, 'happened_on')->value_date->toDateString());
        $this->assertNull($this->answer($instance, 'receipt'));
        $this->assertSame(4, TaskStepResult::count());
        $this->assertFalse(TaskStepResult::where('is_mistaken', true)->exists());

        $this->assertSame('Old money owed form F5. Group manager: Greg Group: Yes. BI: Bianca Ingram: Yes.', $instance->note);
    }

    public function test_the_two_old_approval_stages_become_one_approval(): void
    {
        $this->records[self::A] = [
            // Yes, Yes: done and approved by BI (the last stage) when the record was last updated.
            $this->record(1),
            // Group said yes, BI has not answered: the group manager was the last to act, so it is approved.
            $this->record(2, ['bi_approve' => null, 'bi_full_name' => null]),
            // Nobody has answered.
            $this->record(3, ['approve' => null, 'bi_approve' => null, 'group_manager_full_name' => null, 'bi_full_name' => null]),
            // The group manager said no; BI never saw it.
            $this->record(4, ['approve' => 'No', 'bi_approve' => null, 'rejection_reason' => 'No receipt', 'notes' => 'ignored: the reason wins']),
            // The group manager said yes and BI said no.
            $this->record(5, ['bi_approve' => 'No', 'bi_rejection_reason' => 'Not company policy']),
            // A no with only notes: they are the reason. A no with nothing at all still has a reason.
            $this->record(6, ['approve' => 'No', 'bi_approve' => null, 'notes' => 'Paid in cash already']),
            $this->record(7, ['approve' => 'Yes', 'bi_approve' => 'No']),
            // BI answered yes and the group manager did not: BI was the last to act.
            $this->record(8, ['approve' => null, 'group_manager_full_name' => null]),
        ];

        $this->run_();

        $expect = [
            1 => ['done', 'approved', 11, '2026-11-24 09:00:00', null],
            2 => ['done', 'approved', 10, '2026-11-24 09:00:00', null],
            3 => ['waiting_approval', 'pending', null, null, null],
            4 => ['rejected', 'rejected', 10, '2026-11-24 09:00:00', 'Group manager Greg Group: No receipt'],
            5 => ['rejected', 'rejected', 11, '2026-11-24 09:00:00', 'BI Bianca Ingram: Not company policy'],
            6 => ['rejected', 'rejected', 10, '2026-11-24 09:00:00', 'Group manager Greg Group: Paid in cash already'],
            7 => ['rejected', 'rejected', 11, '2026-11-24 09:00:00', 'BI Bianca Ingram: (no reason given)'],
            8 => ['done', 'approved', 11, '2026-11-24 09:00:00', null],
        ];

        foreach ($expect as $id => [$status, $approvalStatus, $decidedBy, $decidedAt, $reason]) {
            $instance = $this->owed($id);
            $approval = $instance->approval;

            $this->assertSame($status, $instance->status, "status of {$id}");
            $this->assertSame(['Upper MGMT'], $approval->roles()->pluck('role_name')->all(), "role of {$id}");
            $this->assertSame($approvalStatus, $approval->status, "approval of {$id}");
            $this->assertSame($decidedBy, $approval->decided_by_user_id, "decider of {$id}");
            $this->assertSame($decidedAt, $approval->decided_at?->toDateTimeString(), "decided_at of {$id}");
            $this->assertSame($reason, $approval->reason, "reason of {$id}");
            $this->assertSame('2026-11-21 15:30:00', $approval->requested_at->toDateTimeString(), "requested_at of {$id}");
            $this->assertSame('2026-11-21 15:30:00', $instance->completed_at->toDateTimeString(), "completed_at of {$id}");
        }

        $this->assertSame(8, TaskApproval::count());

        // Nothing the old form said is lost: both stages with their notes and reasons, and who was consulted.
        $this->assertSame('Old money owed form F4. Group manager: Greg Group: No, notes ignored: the reason wins, reason No receipt. BI: Bianca Ingram: not answered.', $this->owed(4)->note);
        $this->assertSame('Old money owed form F3.', $this->owed(3)->note);
        $this->assertSame('Old money owed form F5. Group manager: Greg Group: Yes. BI: Bianca Ingram: No, reason Not company policy.', $this->owed(5)->note);
    }

    public function test_the_employee_is_the_one_matching_name_of_that_store_else_the_typed_name(): void
    {
        $this->records[self::A] = [
            // Case and spacing do not matter; a middle name written or not does not either.
            $this->record(1, ['employee_full_name' => '  pat   LEE ']),
            $this->record(2, ['employee_full_name' => 'Kim Ann Ray']),
            $this->record(3, ['employee_full_name' => 'Kim Ray']),
            // Not an employee of the store (Jane Doe works at the other one).
            $this->record(4, ['employee_full_name' => 'Jane Doe']),
            // Two employees, one inactive, with the same name: never guessed.
            $this->record(5, ['employee_full_name' => 'Sam Twin']),
            $this->record(6, ['employee_full_name' => 'Sam Twin']),
        ];
        $this->records[self::B] = [$this->record(7, ['employee_full_name' => 'Jane Doe'])];

        $out = $this->run_();

        foreach ([1 => [77, 'Pat Lee'], 2 => [78, 'Kim Ray'], 3 => [78, 'Kim Ray'], 7 => [81, 'Jane Doe']] as $id => [$employeeId, $name]) {
            $instance = $this->owed($id);
            $this->assertSame($employeeId, $instance->subject_employee_id, "subject of {$id}");
            $this->assertSame($name, $instance->subject_name);
            $this->assertSame($employeeId, $this->answer($instance, 'employee')->employee_id);
            $this->assertNull($this->answer($instance, 'employee')->value_text);
        }

        foreach ([4 => 'Jane Doe', 5 => 'Sam Twin', 6 => 'Sam Twin'] as $id => $typed) {
            $instance = $this->owed($id);
            $this->assertNull($instance->subject_employee_id, "subject of {$id}");
            $this->assertSame($typed, $instance->subject_name);
            $this->assertNull($this->answer($instance, 'employee')->employee_id);
            $this->assertSame($typed, $this->answer($instance, 'employee')->value_text);
        }

        $this->assertStringContainsString('unmatched employee "Jane Doe" at 03795-00001 (form F4)', $out);
        $this->assertStringContainsString('ambiguous employee "Sam Twin" at 03795-00001 (form F5)', $out);
        $this->assertStringContainsString('ambiguous employee "Sam Twin" at 03795-00001 (form F6)', $out);
        $this->assertSame(3, substr_count($out, 'employee "'));
    }

    public function test_the_store_manager_is_the_one_user_with_that_name_else_nobody(): void
    {
        $this->user(12, 'Twin One');
        $this->user(13, 'twin one');
        $this->records[self::A] = [
            $this->record(1, ['store_manager_full_name' => 'dana  whitfield']),
            $this->record(2, ['store_manager_full_name' => 'Nobody Known', 'manager_consulted_full_name' => 'Greg Group']),
            $this->record(3, ['store_manager_full_name' => 'Twin One']),
            $this->record(4, ['store_manager_full_name' => null]),
        ];

        $out = $this->run_();

        $this->assertSame(9, $this->owed(1)->created_by_user_id);
        $this->assertSame(9, $this->answer($this->owed(1), 'amount')->user_id);

        foreach ([2, 3, 4] as $id) {
            $instance = $this->owed($id);
            $this->assertNull($instance->created_by_user_id);
            $this->assertNull($instance->completed_by_user_id);
            $this->assertSame(0, $this->answer($instance, 'amount')->user_id);
        }

        // The name nobody holds is kept in the note; so is who was consulted.
        $this->assertSame('Old money owed form F2. Reported by: Nobody Known. Manager consulted: Greg Group. Group manager: Greg Group: Yes. BI: Bianca Ingram: Yes.', $this->owed(2)->note);
        $this->assertStringContainsString('unmatched store manager "Nobody Known" at 03795-00001 (form F2)', $out);
        $this->assertStringContainsString('unmatched store manager "Twin One" at 03795-00001 (form F3)', $out);
        $this->assertSame(2, substr_count($out, 'store manager'));
    }

    public function test_an_approver_nobody_matches_is_printed_and_the_decision_has_no_user(): void
    {
        $this->records[self::A] = [
            $this->record(1, ['bi_full_name' => 'Someone Else']),
            // Waiting: nobody decided, so nobody is looked up.
            $this->record(2, ['approve' => null, 'bi_approve' => null, 'group_manager_full_name' => 'Unknown Boss']),
            // The group manager alone approved: he is the decider and nobody matches him.
            $this->record(4, ['bi_approve' => null, 'bi_full_name' => null, 'group_manager_full_name' => 'Lone Boss']),
            $this->record(3, ['approve' => 'No', 'group_manager_full_name' => 'Unknown Boss', 'rejection_reason' => 'Nope']),
        ];

        $out = $this->run_();

        $this->assertNull($this->owed(1)->approval->decided_by_user_id);
        $this->assertSame('approved', $this->owed(1)->approval->status);
        $this->assertSame('Group manager Unknown Boss: Nope', $this->owed(3)->approval->reason);
        $this->assertStringContainsString('unmatched approver "Someone Else" at 03795-00001 (form F1)', $out);
        $this->assertStringContainsString('unmatched approver "Unknown Boss" at 03795-00001 (form F3)', $out);
        $this->assertStringContainsString('unmatched approver "Lone Boss" at 03795-00001 (form F4)', $out);
        $this->assertSame('approved', $this->owed(4)->approval->status);
        $this->assertSame('waiting_approval', $this->owed(2)->status);
        $this->assertSame(3, substr_count($out, 'approver'));
    }

    public function test_a_record_without_an_expense_date_uses_the_day_it_was_made_and_has_no_date_answer(): void
    {
        $this->records[self::A] = [$this->record(1, ['expense_date' => null, 'expense_description' => null])];

        $this->run_();

        $instance = $this->owed(1);
        $this->assertSame('2026-11-21', $instance->business_date->toDateString());
        $this->assertNull($this->answer($instance, 'happened_on'));
        $this->assertSame('(no description)', $this->answer($instance, 'why')->value_text);
        $this->assertSame(3, TaskStepResult::count());
    }

    public function test_running_again_adds_nothing_and_never_overwrites_a_later_decision(): void
    {
        $this->records[self::A] = [$this->record(1, ['bi_approve' => null, 'bi_full_name' => null]), $this->record(2)];
        $this->records[self::B] = [$this->record(3, ['employee_full_name' => 'Jane Doe'])];

        $this->assertSame("money owed: 3 imported, 0 already there\n", $this->run_());

        // The Upper MGMT decides here.
        $decided = $this->owed(1);
        $decided->update(['status' => 'rejected', 'note' => 'edited here']);
        $decided->approval->update(['status' => 'rejected', 'decided_by_user_id' => 9, 'reason' => 'Decided in Perfect Day']);
        $before = [TaskInstance::count(), TaskStepResult::count(), TaskApproval::count()];

        // The old system now says something else about it, and has one more.
        $this->records[self::A][0]['bi_approve'] = 'Yes';
        $this->records[self::A][0]['expenses_amount'] = '99.00';
        $this->records[self::A][] = $this->record(4);

        $out = $this->run_();

        $this->assertSame("money owed: 1 imported, 3 already there\n", $out);
        $this->assertSame([$before[0] + 1, $before[1] + 4, $before[2] + 1], [TaskInstance::count(), TaskStepResult::count(), TaskApproval::count()]);
        $decided = $this->owed(1)->fresh();
        $this->assertSame('rejected', $decided->status);
        $this->assertSame('edited here', $decided->note);
        $this->assertSame('Decided in Perfect Day', $decided->approval->reason);
        $this->assertSame('23.4900', (string) $this->answer($decided, 'amount')->value_number);

        // And once more with nothing new: no output but the count.
        $this->assertSame("money owed: 0 imported, 4 already there\n", $this->run_());
    }

    public function test_it_asks_once_per_store_from_the_given_day_with_the_secret_and_trusts_the_store_it_asked_for(): void
    {
        // The same numeric suffix on two stores of different groups: the answer cannot tell them apart.
        $this->store('04100-00001');
        $this->records[self::A] = [$this->record(1)];
        $this->records['04100-00001'] = [$this->record(2)];

        $this->run_(['--from' => '2025-06-01']);

        $calls = Http::recorded()->map(fn ($pair) => $pair[0])->values();
        $this->assertCount(3, $calls);
        $this->assertSame([self::A, self::B, '04100-00001'], $calls->map(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['stores'][0];
        })->sort()->values()->all());

        foreach ($calls as $call) {
            $this->assertSame('hooks-secret', $call->header('X-Secret-Key')[0]);
            $this->assertSame('GET', $call->method());
            $this->assertStringStartsWith('https://hooks.test/api/reports/wbr/bulk?', $call->url());
            $this->assertStringContainsString('start_date=2025-06-01&end_date=2026-12-17', $call->url());
            $this->assertCount(1, array_filter(explode('&', (string) parse_url($call->url(), PHP_URL_QUERY)), fn ($part) => str_starts_with(urldecode($part), 'stores[]=')));
        }

        $this->assertSame(self::A, $this->owed(1)->store_id);
        $this->assertSame('04100-00001', $this->owed(2)->store_id);
    }

    public function test_the_default_start_is_the_first_of_2020(): void
    {
        $this->run_();

        $this->assertStringContainsString('start_date=2020-01-01&end_date=2026-12-17', Http::recorded()->first()[0]->url());
    }

    public function test_it_logs_what_it_printed(): void
    {
        Log::spy();
        $this->records[self::A] = [$this->record(1, ['employee_full_name' => 'Ghost Person'])];

        $this->run_();

        Log::shouldHaveReceived('info')->with('unmatched employee "Ghost Person" at 03795-00001 (form F1)')->once();
        Log::shouldHaveReceived('info')->with('money owed: 1 imported, 0 already there')->once();
    }

    public function test_a_failed_call_throws_and_a_later_run_finishes_the_job(): void
    {
        $this->records[self::A] = [$this->record(1)];
        $this->hooksDown = true;

        try {
            Artisan::call('tasks:import-money-owed');
            $this->fail('The command should have thrown');
        } catch (\Illuminate\Http\Client\RequestException $e) {
            $this->assertSame(500, $e->response->status());
        }

        $this->assertSame(0, TaskInstance::count());

        $this->hooksDown = false;
        $this->assertSame("money owed: 1 imported, 0 already there\n", $this->run_());
        $this->assertSame(1, TaskInstance::count());
    }

    public function test_without_the_catalog_or_the_settings_it_says_so(): void
    {
        config(['services.hooks.secret_key' => null]);

        try {
            Artisan::call('tasks:import-money-owed');
            $this->fail('The command should have thrown');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('HOOKS_API_URL', $e->getMessage());
        }

        config(['services.hooks.secret_key' => 'hooks-secret']);
        TaskTemplate::query()->where('slug', 'report-money-owed')->forceDelete();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Money owed');
        Artisan::call('tasks:import-money-owed');
    }
}
