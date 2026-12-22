<?php

namespace Tests\Feature\PerfectDay;

use App\Models\Employee;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskReportType;
use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskStepResult;
use App\Models\PerfectDay\TaskTemplate;
use App\Reports\Contract\DatasetQueryCompiler;
use App\Reports\Datasets\EmployeeDebriefsDataset;
use App\Services\Analytics\EmployeeReportService;
use Carbon\CarbonImmutable;
use Database\Seeders\PerfectDayCatalogSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MigratesPerfectDay;

/** The employee report and the notes dataset read the "Employee note" reports (the old debriefs). */
class EmployeeReportFromNotesTest extends TestCase
{
    use MigratesPerfectDay;

    private const A = '03795-00001';

    private const B = '03795-00002';

    private TaskTemplate $template;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migratePerfectDay();
        Schema::create('users', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('image_path')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
        DB::table('users')->insert(['id' => 7, 'name' => 'Maya Manager', 'email' => 'maya@example.test', 'created_at' => now(), 'updated_at' => now()]);

        $this->seed(PerfectDayCatalogSeeder::class);
        $this->template = TaskTemplate::where('slug', 'report-employee-note')->firstOrFail();

        Employee::query()->create(['id' => 1, 'first_name' => 'Ann', 'last_name' => 'Able', 'store_id' => self::A, 'active' => true]);
        Employee::query()->create(['id' => 2, 'first_name' => 'Bo', 'last_name' => 'Baker', 'store_id' => self::A, 'active' => true]);
        Employee::query()->create(['id' => 3, 'first_name' => 'Cy', 'last_name' => 'Cole', 'store_id' => self::B, 'active' => false]);
    }

    private function type(string $label): TaskReportType
    {
        return $this->template->reportTypes()->where('label', $label)->firstOrFail();
    }

    /** One Employee note; `$text` is the answer of its `note` step (null = none, the instance note stays). */
    private function note(string $store, string $date, ?string $type, ?int $employee, string $status = 'done', ?string $text = null, ?string $fallback = null): TaskInstance
    {
        $instance = TaskInstance::query()->create([
            'template_id' => $this->template->id,
            'store_id' => $store,
            'business_date' => $date,
            'report_type_id' => $type ? $this->type($type)->id : null,
            'subject_employee_id' => $employee,
            'source_type' => 'report',
            'appears_at' => $date.' 05:00:00',
            'due_at' => $date.' 23:59:00',
            'occurrence_key' => 'note:'.++$this->seq,
            'assignee_key' => 0,
            'note' => $fallback,
            'status' => $status,
            'created_by_user_id' => 7,
        ]);

        if ($text !== null) {
            TaskStepResult::query()->create([
                'instance_id' => $instance->id,
                'step_id' => TaskStep::where('template_id', $this->template->id)->where('slug', 'note')->value('id'),
                'user_id' => 7,
                'value_text' => $text,
            ]);
        }

        return $instance;
    }

    private function counts(array $byType): array
    {
        return collect($byType)->mapWithKeys(fn (array $row) => [$row['type']['slug'] => $row['count']])->all();
    }

    public function test_the_types_are_the_templates_by_label_with_the_old_slugs_even_when_inactive(): void
    {
        $this->type('Late')->update(['is_active' => false]);

        $report = app(EmployeeReportService::class)->getEmployeeReport(self::A, '2026-12-02');

        $this->assertSame(
            [
                ['id' => $this->type('Call off')->id, 'slug' => 'call_off', 'label' => 'Call off'],
                ['id' => $this->type('Late')->id, 'slug' => 'late', 'label' => 'Late'],
                ['id' => $this->type('No call no show')->id, 'slug' => 'no_call_no_show', 'label' => 'No call no show'],
                ['id' => $this->type('Other')->id, 'slug' => 'other', 'label' => 'Other'],
            ],
            $report['debrief_types'],
        );
    }

    public function test_the_store_report_counts_the_week_by_type_with_an_untyped_bucket_and_leaves_out_cancelled_and_rejected(): void
    {
        // Business week Tue 2026-12-01 to Mon 2026-12-07.
        $this->note(self::A, '2026-12-01', 'Call off', 1, text: 'Sick child');
        $this->note(self::A, '2026-12-02', 'Call off', 2);
        $this->note(self::A, '2026-12-03', 'Late', 1);
        $this->note(self::A, '2026-12-04', null, 2, fallback: 'No type chosen');
        $this->note(self::A, '2026-12-04', 'Late', 1, status: 'cancelled');
        $this->note(self::A, '2026-12-05', 'Late', 1, status: 'rejected');
        $this->note(self::A, '2026-12-08', 'Late', 1); // next week
        $this->note(self::B, '2026-12-02', 'Late', 3);   // other store

        $report = app(EmployeeReportService::class)->getEmployeeReport(self::A, '2026-12-02');

        $this->assertSame('2026-12-01', $report['week_start']);
        $this->assertSame('2026-12-07', $report['week_end']);
        $this->assertSame(4, $report['debriefs']['total_count']);
        $this->assertSame(
            ['call_off' => 2, 'late' => 1, 'untyped' => 1, 'no_call_no_show' => 0, 'other' => 0],
            $this->counts($report['debriefs']['by_type']),
        );
        $untyped = collect($report['debriefs']['by_type'])->firstWhere('type.slug', 'untyped');
        $this->assertSame(['id' => null, 'slug' => 'untyped', 'label' => 'Untyped (no type specified)'], $untyped['type']);
        $this->assertSame(4, $report['summary']['total_debriefs_this_week']);
        $this->assertSame('call_off', $report['summary']['most_common_type_this_week']['slug']);

        $employees = collect($report['employees'])->keyBy('name');
        $this->assertSame(2, $employees['Ann Able']['debriefs_this_week']['total_count']);
        $this->assertSame(2, $employees['Bo Baker']['debriefs_this_week']['total_count']);
        $this->assertCount(2, $report['employees']);
    }

    public function test_events_keep_the_old_shape_with_the_note_from_the_note_step_the_fallback_and_the_author(): void
    {
        $withStep = $this->note(self::A, '2026-12-02', 'Call off', 1, text: 'Called at 6am', fallback: 'old');
        $fallback = $this->note(self::A, '2026-12-01', null, null, fallback: 'Instance note only');
        // A corrected answer: only the current one counts.
        $corrected = $this->note(self::A, '2026-12-03', 'Late', 2, text: 'Wrong');
        TaskStepResult::where('instance_id', $corrected->id)->update(['is_mistaken' => true, 'superseded_at' => now()]);
        TaskStepResult::query()->create([
            'instance_id' => $corrected->id,
            'step_id' => TaskStep::where('template_id', $this->template->id)->where('slug', 'note')->value('id'),
            'user_id' => 7,
            'value_text' => 'Right',
        ]);

        $events = collect(app(EmployeeReportService::class)->getEmployeeReport(self::A, '2026-12-02')['debriefs']['events'])->keyBy('debrief_id');

        $this->assertSame([$corrected->id, $withStep->id, $fallback->id], $events->keys()->all()); // newest date first
        $this->assertSame([
            'debrief_id' => $withStep->id,
            'employee_id' => 1,
            'employee_name' => 'Ann Able',
            'type' => ['id' => $this->type('Call off')->id, 'slug' => 'call_off', 'label' => 'Call off'],
            'date' => '2026-12-02',
            'note' => 'Called at 6am',
            'author' => 'Maya Manager',
        ], $events[$withStep->id]);
        $this->assertSame('Instance note only', $events[$fallback->id]['note']);
        $this->assertNull($events[$fallback->id]['type']);
        $this->assertNull($events[$fallback->id]['employee_name']);
        $this->assertSame('Right', $events[$corrected->id]['note']);
    }

    public function test_the_trend_counts_each_trailing_week(): void
    {
        $this->note(self::A, '2026-12-02', 'Late', 1);
        $this->note(self::A, '2026-11-25', 'Late', 1);
        $this->note(self::A, '2026-11-26', 'Call off', 2);
        $this->note(self::A, '2026-11-27', 'Late', 2, status: 'cancelled');

        $trend = app(EmployeeReportService::class)->getEmployeeReport(self::A, '2026-12-02', 2)['trend'];

        $this->assertSame(['2026-11-24', '2026-12-01'], array_column($trend['weeks'], 'week_start'));
        $this->assertSame([2, 1], array_column($trend['weeks'], 'total_count'));
        $this->assertSame(1.5, $trend['averages']['total_count']);
        $this->assertSame(
            ['call_off' => 0.5, 'late' => 1.0, 'no_call_no_show' => 0.0, 'other' => 0.0],
            collect($trend['averages']['by_type'])->mapWithKeys(fn (array $r) => [$r['type']['slug'] => $r['average_count']])->all(),
        );
    }

    public function test_the_multi_store_report_counts_per_type_week_store_and_employee(): void
    {
        $this->note(self::A, '2026-12-01', 'Call off', 1, text: 'One');
        $this->note(self::A, '2026-12-03', 'Late', 2);
        $this->note(self::B, '2026-12-09', 'Late', 3);
        $this->note(self::B, '2026-12-09', null, 3);
        $this->note(self::B, '2026-12-10', 'Late', 3, status: 'cancelled');
        $this->note(self::B, '2026-12-10', 'Late', 3, status: 'rejected');
        $this->note(self::B, '2026-12-20', 'Late', 3); // outside the range

        $report = app(EmployeeReportService::class)->getMultiStoreReport(
            [self::A, self::B],
            CarbonImmutable::parse('2026-12-01'),
            CarbonImmutable::parse('2026-12-14'),
        );

        $this->assertSame(['call_off', 'late', 'no_call_no_show', 'other'], array_column($report['debrief_types'], 'slug'));
        $this->assertSame(4, $report['summary']['total_debriefs']);
        $this->assertSame(['late' => 2, 'call_off' => 1, 'untyped' => 1, 'no_call_no_show' => 0, 'other' => 0], $this->counts($report['by_type']));
        $this->assertSame(2, $report['summary']['active_employees']);
        $this->assertSame(1, $report['summary']['inactive_employees']);

        $this->assertSame(['2026-12-01', '2026-12-08'], array_column($report['weeks'], 'week_start'));
        $this->assertSame([2, 2], array_column($report['weeks'], 'total_count'));
        $this->assertSame(2.0, $report['summary']['avg_weekly_debriefs']);

        $this->assertSame(2, $report['by_store'][self::A]['total_count']);
        $this->assertSame(2, $report['by_store'][self::B]['total_count']);
        $this->assertSame(['late' => 1, 'untyped' => 1], array_filter($this->counts($report['by_store'][self::B]['by_type'])));

        $this->assertSame([self::B, self::B, self::A, self::A], array_column($report['events'], 'store'));
        $this->assertSame('One', collect($report['events'])->firstWhere('employee_id', 1)['note']);

        $employees = collect($report['employees'])->keyBy('employee_id');
        $this->assertSame(1, $employees[1]['debriefs']['total_count']);
        $this->assertSame(2, $employees[3]['debriefs']['total_count']);
    }

    public function test_the_notes_dataset_counts_only_live_notes_and_groups_and_filters_by_the_type_label(): void
    {
        $this->note(self::A, '2026-12-01', 'Call off', 1);
        $this->note(self::A, '2026-12-02', 'Call off', 2);
        $this->note(self::A, '2026-12-02', 'No call no show', 1);
        $this->note(self::A, '2026-12-02', null, 1);
        $this->note(self::A, '2026-12-03', 'Call off', 1, status: 'cancelled');
        $this->note(self::A, '2026-12-03', 'Call off', 1, status: 'rejected');
        $this->note(self::B, '2026-12-02', 'Call off', 3);
        // Another template's instance is not a note.
        TaskInstance::query()->create([
            'template_id' => TaskTemplate::where('slug', '!=', 'report-employee-note')->value('id'),
            'store_id' => self::A, 'business_date' => '2026-12-02', 'source_type' => 'calendar',
            'appears_at' => '2026-12-02 05:00:00', 'due_at' => '2026-12-02 23:59:00',
            'occurrence_key' => 'other', 'assignee_key' => 0, 'status' => 'done',
        ]);

        $dataset = new EmployeeDebriefsDataset();
        $this->assertSame('Employee notes', $dataset->label());
        $type = collect($dataset->toArray()['columns'])->firstWhere('key', 'type');
        $this->assertSame('enum', $type['type']);
        $this->assertSame(
            [['value' => 'Call off', 'label' => 'Call off'], ['value' => 'Late', 'label' => 'Late'], ['value' => 'No call no show', 'label' => 'No call no show'], ['value' => 'Other', 'label' => 'Other']],
            $type['options'],
        );

        $run = fn (array $q) => app(DatasetQueryCompiler::class)->run($dataset, $q + [
            'stores' => [self::A],
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-07',
            'filters' => [],
        ]);

        $byType = $run(['columns' => ['type'], 'aggregates' => [['column' => 'count', 'fn' => 'count', 'alias' => 'n']]]);
        $this->assertEqualsCanonicalizing([['Call off', 2], ['No call no show', 1], [null, 1]], $byType['rows']);

        $filtered = $run([
            'columns' => ['employee'],
            'filters' => [['column' => 'type', 'op' => 'eq', 'value' => 'Call off']],
            'aggregates' => [['column' => 'count', 'fn' => 'count', 'alias' => 'n']],
        ]);
        $this->assertEqualsCanonicalizing([[1, 1], [2, 1]], $filtered['rows']);
    }
}
