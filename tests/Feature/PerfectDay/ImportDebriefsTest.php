<?php

namespace Tests\Feature\PerfectDay;

use App\Models\Employee;
use App\Models\EmployeeDebrief;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskProof;
use App\Models\PerfectDay\TaskStepResult;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTrigger;
use Database\Seeders\PerfectDayCatalogSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\SetsUpPerfectDayCommands;

class ImportDebriefsTest extends TestCase
{
    use SetsUpPerfectDayCommands;

    private const A = '03795-00001';

    private const B = '03795-00002';

    private const URL = 'operations.test/api/v1/perfect-day/absences/import';

    private bool $operationsDown = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPerfectDayCommands();
        $this->createLegacyTables();
        $this->store(self::A);
        $this->store(self::B);

        Employee::query()->create(['id' => 77, 'first_name' => 'Pat', 'last_name' => 'Lee', 'store_id' => self::A, 'active' => true]);
        Employee::query()->create(['id' => 78, 'first_name' => 'Kim', 'last_name' => 'Ray', 'store_id' => self::B, 'active' => true]);

        $this->seed(PerfectDayCatalogSeeder::class);
        Http::preventStrayRequests();
    }

    /** The old debrief tables as they are after all their migrations (minus foreign keys). */
    private function createLegacyTables(): void
    {
        Schema::create('employee_debrief_types', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('label');
            $table->timestamps();
        });
        Schema::create('employee_debriefs', function (Blueprint $table) {
            $table->id();
            $table->string('store_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->unsignedBigInteger('type_id')->nullable();
            $table->text('note');
            $table->date('date');
            $table->timestamps();
        });
        Schema::create('employee_debrief_attachments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_debrief_id');
            $table->string('file_path');
            $table->string('disk')->default('public');
            $table->string('original_name')->nullable();
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->timestamps();
        });

        foreach ([['call_off', 'Call Off'], ['no_call_no_show', 'No Call No Show'], ['late', 'Late'], ['sick', 'Sick']] as [$slug, $label]) {
            DB::table('employee_debrief_types')->insert(['slug' => $slug, 'label' => $label, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function debrief(string $store, ?int $employee, ?string $type, string $note, string $date = '2026-11-30', string $createdAt = '2026-11-30 22:15:00'): EmployeeDebrief
    {
        $typeId = $type ? DB::table('employee_debrief_types')->where('slug', $type)->value('id') : null;

        $debrief = new EmployeeDebrief();
        $debrief->forceFill([
            'store_id' => $store, 'user_id' => 9, 'employee_id' => $employee, 'type_id' => $typeId,
            'note' => $note, 'date' => $date, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ])->save();

        return $debrief;
    }

    private function attach(EmployeeDebrief $debrief, string $path): void
    {
        DB::table('employee_debrief_attachments')->insert([
            'employee_debrief_id' => $debrief->id, 'file_path' => $path, 'disk' => 'public', 'original_name' => basename($path),
            'mime_type' => 'image/png', 'size' => 1234, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Registered once per test (the first matching stub wins), so a test flips $operationsDown instead of re-faking. */
    private function fakeOperations(): void
    {
        Http::fake([self::URL => fn (Request $request) => $this->operationsDown
            ? Http::response(['message' => 'boom'], 500)
            : Http::response(['results' => collect($request['rows'])->map(fn ($row) => [
                'debrief_id' => $row['debrief_id'], 'matched' => $row['debrief_id'] % 2 === 1, 'assignment_id' => 500 + $row['debrief_id'],
            ])->all()])]);
    }

    private function run_(): void
    {
        $this->assertSame(0, Artisan::call('tasks:import-debriefs'));
        $this->assertSame('', Artisan::output());
    }

    /** @return array<int, Request> */
    private function operationsCalls(): array
    {
        return Http::recorded(fn (Request $request) => str_contains($request->url(), 'absences/import'))->map(fn ($pair) => $pair[0])->values()->all();
    }

    public function test_every_debrief_becomes_a_done_employee_note_with_its_type_note_subject_and_files(): void
    {
        $this->fakeOperations();
        $late = $this->debrief(self::A, 77, 'late', 'Ten minutes late', '2026-11-29', '2026-11-29 23:00:00');
        $this->attach($late, 'debriefs/late.png');
        $this->attach($late, 'debriefs/late.pdf');
        // A type the head added after the catalog was seeded has no report type: Other.
        DB::table('employee_debrief_types')->insert(['slug' => 'jewelry', 'label' => 'Jewelry', 'created_at' => now(), 'updated_at' => now()]);
        $this->debrief(self::B, 78, 'jewelry', 'Wore a ring');
        $this->debrief(self::A, 77, null, 'No type');
        $this->debrief(self::A, null, 'late', 'Nobody named');

        $this->run_();

        $this->assertSame(4, TaskInstance::count());
        $template = TaskTemplate::where('slug', 'report-employee-note')->firstOrFail();
        $instance = TaskInstance::where('occurrence_key', 'debrief:'.$late->id)->firstOrFail();

        $this->assertSame($template->id, $instance->template_id);
        $this->assertSame(self::A, $instance->store_id);
        $this->assertSame('2026-11-29', $instance->business_date->toDateString());
        $this->assertSame('done', $instance->status);
        $this->assertSame('report_it', $instance->source_type);
        $this->assertSame(77, $instance->subject_employee_id);
        $this->assertSame('Pat Lee', $instance->subject_name);
        $this->assertSame(9, $instance->completed_by_user_id);
        $this->assertSame('2026-11-29 23:00:00', $instance->completed_at->toDateTimeString());
        $this->assertSame('Late', $instance->reportType->label);
        $this->assertSame(TaskTrigger::where('template_id', $template->id)->where('store_id', self::A)->value('id'), $instance->trigger_id);
        $this->assertNull(TaskInstance::where('occurrence_key', 'debrief:'.$late->id)->first()->approval);

        // The employee step and the note step; the note carries the old files as attachments, not proof.
        $employeeStep = $template->steps()->where('slug', 'employee')->first();
        $noteStep = $template->steps()->where('slug', 'note')->first();
        $this->assertSame(77, TaskStepResult::where('instance_id', $instance->id)->where('step_id', $employeeStep->id)->value('employee_id'));
        $note = TaskStepResult::where('instance_id', $instance->id)->where('step_id', $noteStep->id)->firstOrFail();
        $this->assertSame('Ten minutes late', $note->value_text);
        $this->assertFalse($note->is_mistaken);
        $this->assertSame(['debriefs/late.png', 'debriefs/late.pdf'], $note->attachments()->orderBy('id')->pluck('file_path')->all());
        $this->assertSame(0, $note->proofs()->count());
        $this->assertSame(['attachment'], TaskProof::pluck('kind')->unique()->all());
        $this->assertSame('image/png', $note->attachments()->first()->mime_type);

        // Types: matched by label, an unknown one by Other; nobody named leaves the employee step empty.
        $this->assertSame('Other', TaskInstance::where('subject_employee_id', 78)->first()->reportType->label);
        $this->assertSame('Other', TaskInstance::where('occurrence_key', 'debrief:3')->first()->reportType->label);
        $nobody = TaskInstance::where('occurrence_key', 'debrief:4')->first();
        $this->assertNull($nobody->subject_employee_id);
        $this->assertSame(0, TaskStepResult::where('instance_id', $nobody->id)->where('step_id', $employeeStep->id)->count());

        // None of these is a call off: Operations is not asked.
        $this->assertCount(0, $this->operationsCalls());
    }

    public function test_call_offs_and_no_shows_are_sent_to_operations_and_still_get_their_task(): void
    {
        $this->fakeOperations();
        $callOff = $this->debrief(self::A, 77, 'call_off', 'Sick child', '2026-11-30', '2026-11-30 14:05:00');
        $noShow = $this->debrief(self::B, 78, 'no_call_no_show', 'Never came');
        $this->debrief(self::A, 77, 'late', 'Late, not an absence');
        $this->debrief(self::A, null, 'call_off', 'No employee to match');

        $this->run_();

        $calls = $this->operationsCalls();
        $this->assertCount(1, $calls);
        $this->assertSame('test-secret', $calls[0]->header('X-Secret-Key')[0]);
        $this->assertSame('POST', $calls[0]->method());
        $this->assertSame([
            ['debrief_id' => $callOff->id, 'store_number' => self::A, 'employee_id' => 77, 'date' => '2026-11-30', 'type' => 'call_off', 'note' => 'Sick child', 'created_at' => '2026-11-30T14:05:00Z'],
            ['debrief_id' => $noShow->id, 'store_number' => self::B, 'employee_id' => 78, 'date' => '2026-11-30', 'type' => 'no_call_no_show', 'note' => 'Never came', 'created_at' => '2026-11-30T22:15:00Z'],
        ], $calls[0]['rows']);

        // Matched or not, the history is complete: every debrief has its Employee note.
        $this->assertSame(4, TaskInstance::count());
        $this->assertSame('Call Off', TaskInstance::where('occurrence_key', 'debrief:'.$callOff->id)->first()->reportType->label);
        $this->assertSame('No Call No Show', TaskInstance::where('occurrence_key', 'debrief:'.$noShow->id)->first()->reportType->label);
    }

    public function test_operations_gets_the_rows_in_batches_of_200(): void
    {
        $this->fakeOperations();

        foreach (range(1, 201) as $i) {
            $this->debrief(self::A, 77, 'call_off', "Call off {$i}", '2026-11-30');
        }

        $this->run_();

        $calls = $this->operationsCalls();
        $this->assertSame([200, 1], array_map(fn ($call) => count($call['rows']), $calls));
        $this->assertSame(201, TaskInstance::count());
    }

    public function test_running_again_adds_nothing_and_re_sends_the_absences_for_operations_to_dedupe(): void
    {
        $this->fakeOperations();
        $debrief = $this->debrief(self::A, 77, 'call_off', 'Sick');
        $this->attach($debrief, 'debriefs/a.png');
        $this->debrief(self::B, 78, 'late', 'Late');

        $this->run_();
        $before = [TaskInstance::count(), TaskStepResult::count(), TaskProof::count()];
        $first = TaskInstance::orderBy('id')->get(['id', 'occurrence_key', 'completed_at'])->toArray();

        $this->run_();

        $this->assertSame([2, 4, 1], $before);
        $this->assertSame($before, [TaskInstance::count(), TaskStepResult::count(), TaskProof::count()]);
        $this->assertSame($first, TaskInstance::orderBy('id')->get(['id', 'occurrence_key', 'completed_at'])->toArray());
        $this->assertCount(2, $this->operationsCalls());
    }

    public function test_a_failed_operations_call_throws_and_a_later_run_finishes_the_job(): void
    {
        $this->fakeOperations();
        $this->operationsDown = true;
        $this->debrief(self::A, 77, 'call_off', 'Sick');

        try {
            Artisan::call('tasks:import-debriefs');
            $this->fail('The command should have thrown');
        } catch (\Illuminate\Http\Client\RequestException $e) {
            $this->assertSame(500, $e->response->status());
        }

        $this->assertSame(1, TaskInstance::count());

        $this->operationsDown = false;
        $this->run_();

        $this->assertSame(1, TaskInstance::count());
    }

    public function test_notes_only_makes_the_notes_and_sends_nothing_and_a_later_full_run_sends_them(): void
    {
        $this->fakeOperations();
        $callOff = $this->debrief(self::A, 77, 'call_off', 'Sick');

        Artisan::call('tasks:import-debriefs', ['--notes-only' => true]);

        $this->assertSame(1, TaskInstance::count());
        $this->assertCount(0, $this->operationsCalls());
        // Call off stays as the type of the imported note, switched off for new notes.
        $type = TaskInstance::where('occurrence_key', 'debrief:'.$callOff->id)->first()->reportType;
        $this->assertSame('Call Off', $type->label);
        $this->assertFalse($type->is_active);

        $this->run_();

        $this->assertSame(1, TaskInstance::count());
        $this->assertCount(1, $this->operationsCalls());
    }

    public function test_without_the_catalog_it_says_so(): void
    {
        TaskTemplate::query()->where('slug', 'report-employee-note')->forceDelete();

        $this->expectException(\RuntimeException::class);
        Artisan::call('tasks:import-debriefs');
    }
}
