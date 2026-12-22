<?php

namespace Tests\Feature\PerfectDay;

use App\Http\Controllers\API\CalendarFeedController;
use App\Http\Controllers\API\ReportsController;
use App\Reports\Contract\DatasetQueryCompiler;
use App\Reports\Datasets\TaskResultsDataset;
use App\Reports\ReportDatasets;
use App\Services\DoughSauce\DoughSaucePlanService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\PerfectDayCatalogSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MigratesPerfectDay;

/**
 * Everything that used to read the old data-entry answers (entered_key_values) now
 * reads Perfect Day results. The results are seeded through the new tables only,
 * on the real catalog, so a template or step slug that does not exist fails here.
 */
class ReadersTest extends TestCase
{
    use MigratesPerfectDay;

    private const A = '03795-00001';

    private const B = '03795-00002';

    private int $resultId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migratePerfectDay();
        $this->seed(PerfectDayCatalogSeeder::class);
        $this->travelTo('2026-12-04 03:00:00');
    }

    // ───────────────────────── helpers ─────────────────────────

    private function taskInstance(string $template, string $store, string $date, int $assignee = 0, string $status = 'done', ?string $dueAt = null): int
    {
        $templateId = (int) DB::table('task_templates')->where('slug', $template)->value('id');
        $key = ['template_id' => $templateId, 'store_id' => $store, 'occurrence_key' => 'cal:'.$date, 'assignee_key' => $assignee];

        $existing = DB::table('task_instances')->where($key)->value('id');

        return $existing ?? DB::table('task_instances')->insertGetId($key + [
            'business_date' => $date,
            'source_type' => 'calendar',
            'appears_at' => $date.' 05:00:00',
            'due_at' => $dueAt ?? $date.' 23:59:00',
            'status' => $status,
            'created_at' => $date.' 05:00:00',
            'updated_at' => $date.' 05:00:00',
        ]);
    }

    /**
     * One result of a step, as the new tables hold it. `value` is a number, a bool or a string.
     * A manager's answer (`user`) is on their own instance, as for an each_manager task.
     */
    private function answer(string $template, string $step, string $store, string $date, int|float|bool|string|null $value, int $user = 1, bool $mistaken = false): int
    {
        $stepId = (int) DB::table('task_steps')
            ->join('task_templates', 'task_templates.id', '=', 'task_steps.template_id')
            ->where('task_templates.slug', $template)->where('task_steps.slug', $step)->value('task_steps.id');
        $this->assertGreaterThan(0, $stepId, "{$template}/{$step} is not in the catalog");

        return DB::table('task_step_results')->insertGetId([
            'instance_id' => $this->taskInstance($template, $store, $date, $user),
            'step_id' => $stepId,
            'user_id' => $user,
            'value_number' => is_int($value) || is_float($value) ? $value : null,
            'value_boolean' => is_bool($value) ? $value : null,
            'value_text' => is_string($value) ? $value : null,
            'is_mistaken' => $mistaken,
            'created_at' => $date.' 21:00:00',
            'updated_at' => $date.' 21:00:00',
        ]);
    }

    private function callPrivate(object $target, string $method, array $args): mixed
    {
        $m = new \ReflectionMethod($target, $method);
        $m->setAccessible(true);

        return $m->invoke($target, ...$args);
    }

    private function reports(): ReportsController
    {
        return (new \ReflectionClass(ReportsController::class))->newInstanceWithoutConstructor();
    }

    private function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date);
    }

    // ───────────────────────── ReportsController ─────────────────────────

    /** An "Item turned off" report on a store day. */
    private function itemOffReport(string $store, string $date, string $status = 'done'): void
    {
        DB::table('task_instances')->insert([
            'template_id' => (int) DB::table('task_templates')->where('slug', 'report-item-turned-off')->value('id'),
            'store_id' => $store, 'business_date' => $date, 'source_type' => 'report_it', 'occurrence_key' => 'rep:'.uniqid('', true),
            'assignee_key' => 0, 'appears_at' => $date.' 15:00:00', 'due_at' => $date.' 15:00:00', 'status' => $status,
            'created_at' => $date.' 15:00:00', 'updated_at' => $date.' 15:00:00',
        ]);
    }

    public function test_items_turned_off_counts_the_reports_and_the_old_daily_answers_on_days_without_any(): void
    {
        $answer = ['money-owed-turned-off', 'items_turned_off'];

        // 2026-11-30: two managers; the newer result is the one that counts.
        $this->answer($answer[0], $answer[1], self::A, '2026-11-30', 5, 1);
        $this->answer($answer[0], $answer[1], self::A, '2026-11-30', 1, 2);
        // 2026-12-01: the current answer replaced a mistaken one.
        $this->answer($answer[0], $answer[1], self::A, '2026-12-01', 9, 1, true);
        $this->answer($answer[0], $answer[1], self::A, '2026-12-01', 2, 1);
        // Out of the range and other store: ignored.
        $this->answer($answer[0], $answer[1], self::A, '2026-12-02', 40, 1);
        $this->answer($answer[0], $answer[1], self::B, '2026-12-01', 70, 1);
        // Same step name in another template does not leak in.
        $this->answer('labor-and-hours', 'normal_hours', self::A, '2026-12-01', 99.5, 1);

        $sum = $this->callPrivate($this->reports(), 'itemsTurnedOffForRange', [self::A, $this->day('2026-11-30'), $this->day('2026-12-01')]);

        $this->assertSame(3.0, $sum); // 1 (newest on the 30th) + 2
        $this->assertSame(0.0, $this->callPrivate($this->reports(), 'itemsTurnedOffForRange', [self::A, $this->day('2026-10-01'), $this->day('2026-10-31')]));

        // The score category reads the same sum.
        $score = $this->callPrivate($this->reports(), 'scoreItemsTurnedOff', [self::A, $this->day('2026-11-30'), $this->day('2026-12-01')]);
        $this->assertSame(0.0, (float) $score['score']);
        $this->assertSame(3.0, (float) $score['count']);

        // Since the reports: each report is one item. A day with reports counts them (not the old answer);
        // a cancelled or rejected report does not count; other stores never do.
        $this->itemOffReport(self::A, '2026-12-01');
        $this->itemOffReport(self::A, '2026-12-03');
        $this->itemOffReport(self::A, '2026-12-03');
        $this->itemOffReport(self::A, '2026-12-03', 'cancelled');
        $this->itemOffReport(self::A, '2026-12-03', 'rejected');
        $this->itemOffReport(self::B, '2026-12-03');

        // 30th: old answer 1 · 1st: one report (not the old 2) · 2nd: old answer 40 · 3rd: two reports.
        $this->assertSame(1.0 + 1.0 + 40.0 + 2.0, $this->callPrivate($this->reports(), 'itemsTurnedOffForRange', [self::A, $this->day('2026-11-30'), $this->day('2026-12-03')]));
    }

    public function test_hours_read_the_latest_answer_of_the_week(): void
    {
        $this->answer('labor-and-hours', 'normal_hours', self::A, '2026-12-01', 20.5);
        $this->answer('labor-and-hours', 'normal_hours', self::A, '2026-12-02', 31.25, 1);
        $this->answer('labor-and-hours', 'normal_hours', self::A, '2026-12-02', 33.75, 2); // same day, newer result
        $this->answer('labor-and-hours', 'normal_hours', self::A, '2026-12-03', 99, 1, true); // mistaken
        $this->answer('labor-and-hours', 'overtime_hours', self::A, '2026-12-01', 1.5);
        $this->answer('labor-and-hours', 'normal_hours', self::B, '2026-12-03', 77);

        $reports = $this->reports();
        $week = [$this->day('2026-12-01'), $this->day('2026-12-03')];

        $this->assertSame(33.75, $this->callPrivate($reports, 'taskAnswerLatest', [self::A, ['labor-and-hours', 'normal_hours'], ...$week]));
        $this->assertSame(1.5, $this->callPrivate($reports, 'taskAnswerLatest', [self::A, ['labor-and-hours', 'overtime_hours'], ...$week]));
        $this->assertSame(0.0, $this->callPrivate($reports, 'taskAnswerLatest', [self::A, ['labor-and-hours', 'overtime_hours'], $this->day('2026-12-02'), $this->day('2026-12-03')]));
    }

    public function test_labor_reads_todays_cost_before_the_cutoff_and_yesterdays_cost_after_it(): void
    {
        $labor = 'labor-and-hours';

        // Before 2026-07-07: `todays_labor_cost` of the date itself.
        $this->answer($labor, 'todays_labor_cost', self::A, '2026-07-01', 100.0);
        $this->answer($labor, 'todays_labor_cost', self::A, '2026-07-02', 150.0, 1);
        $this->answer($labor, 'todays_labor_cost', self::A, '2026-07-02', 160.0, 2); // newest of the day wins
        // From 2026-07-07: `yesterdays_labor_cost` of the next day's task.
        $this->answer($labor, 'yesterdays_labor_cost', self::A, '2026-07-08', 200.0); // labor of 07-07
        $this->answer($labor, 'yesterdays_labor_cost', self::A, '2026-07-09', 210.0, 1, true); // mistaken
        $this->answer($labor, 'yesterdays_labor_cost', self::A, '2026-07-09', 220.0); // labor of 07-08
        // A `todays_labor_cost` answer after the cutoff is not read, nor another store's.
        $this->answer($labor, 'todays_labor_cost', self::A, '2026-07-08', 999.0);
        $this->answer($labor, 'todays_labor_cost', self::B, '2026-07-01', 555.0);

        $reports = $this->reports();
        $sum = fn (string $from, string $to) => $this->callPrivate($reports, 'laborValueSumForRange', [self::A, $this->day($from), $this->day($to)]);

        $this->assertSame(100.0, $sum('2026-07-01', '2026-07-01'));
        $this->assertSame(260.0, $sum('2026-07-01', '2026-07-02')); // 100 + 160
        $this->assertSame(200.0, $sum('2026-07-07', '2026-07-07'));
        $this->assertSame(420.0, $sum('2026-07-07', '2026-07-08'));
        $this->assertSame(680.0, $sum('2026-07-01', '2026-07-08')); // 100 + 160 + 200 + 220
        $this->assertSame(0.0, $sum('2026-07-03', '2026-07-06'));

        $byDay = $this->callPrivate($reports, 'laborByDayForRange', [self::A, $this->day('2026-07-07'), $this->day('2026-07-08'), ['2026-07-07' => 1000.0, '2026-07-08' => 2200.0]]);
        $this->assertSame(['value' => 200.0, 'percent' => 20.0], $byDay['2026-07-07']);
        $this->assertSame(['value' => 220.0, 'percent' => 10.0], $byDay['2026-07-08']);
    }

    public function test_business_labor_by_store_and_date_moves_yesterdays_cost_back_one_day(): void
    {
        $labor = 'labor-and-hours';

        $this->answer($labor, 'todays_labor_cost', self::A, '2026-07-02', 160.0);
        $this->answer($labor, 'yesterdays_labor_cost', self::A, '2026-07-08', 200.0);
        $this->answer($labor, 'yesterdays_labor_cost', self::A, '2026-07-09', 220.0, 1);
        $this->answer($labor, 'yesterdays_labor_cost', self::A, '2026-07-09', 230.0, 2); // newest of the day wins
        $this->answer($labor, 'todays_labor_cost', self::B, '2026-07-02', 300.0);
        $this->answer($labor, 'yesterdays_labor_cost', self::B, '2026-07-10', 310.0, 1, true); // mistaken

        $out = $this->callPrivate($this->reports(), 'businessLaborByStoreDate', [[self::A, self::B], $this->day('2026-07-01'), $this->day('2026-07-09')]);

        $this->assertSame([
            self::A => ['2026-07-02' => 160.0, '2026-07-07' => 200.0, '2026-07-08' => 230.0],
            self::B => ['2026-07-02' => 300.0],
        ], $out);
    }

    // ───────────────────────── Dough & Sauce ─────────────────────────

    public function test_dough_and_sauce_morning_count_reads_the_three_steps(): void
    {
        $t = 'dough-and-sauce-counts';
        $this->answer($t, 'dough_18oz', self::A, '2026-12-02', 12.0);
        $this->answer($t, 'dough_10oz', self::A, '2026-12-02', 30.5);
        $this->answer($t, 'sauce', self::A, '2026-12-02', 4.0, 1);
        $this->answer($t, 'sauce', self::A, '2026-12-02', 6.0, 2); // newest wins, never a sum
        $this->answer($t, 'dough_18oz', self::A, '2026-12-03', 99.0, 1, true); // mistaken: no answer
        $this->answer($t, 'dough_10oz', self::B, '2026-12-02', 8.0);
        $this->answer('labor-and-hours', 'normal_hours', self::A, '2026-12-03', 40.0); // another template

        $out = (new DoughSaucePlanService())->morningCount([self::A, self::B], ['2026-12-02', '2026-12-03']);

        $this->assertSame(['dough_18oz' => 12.0, 'dough_10oz' => 30.5, 'sauce' => 6.0], $out[self::A]['2026-12-02']);
        $this->assertSame(['dough_18oz' => null, 'dough_10oz' => null, 'sauce' => null], $out[self::A]['2026-12-03']);
        $this->assertSame(['dough_18oz' => null, 'dough_10oz' => 8.0, 'sauce' => null], $out[self::B]['2026-12-02']);
        $this->assertSame([], (new DoughSaucePlanService())->morningCount([], ['2026-12-02']));
    }

    public function test_dough_and_sauce_morning_count_reads_the_checklist_and_falls_back_to_the_old_task(): void
    {
        // Before the switch: the old "Dough and sauce counts" task.
        $this->answer('dough-and-sauce-counts', 'dough_18oz', self::A, '2026-12-01', 10.0);
        $this->answer('dough-and-sauce-counts', 'sauce', self::A, '2026-12-01', 3.0);

        // After: the checklist's "On hand" rows (a mistaken version is ignored; a row without a count is not an answer).
        $old = $this->answer('ds-daily-checklist', 'dough_sauce_on_hand', self::A, '2026-12-02', null, 1, true);
        DB::table('task_result_items')->insert(['result_id' => $old, 'ref_key' => 'dough_18oz', 'label' => '18 oz', 'value' => 99, 'flagged' => false]);
        $current = $this->answer('ds-daily-checklist', 'dough_sauce_on_hand', self::A, '2026-12-02', null, 2);
        DB::table('task_result_items')->insert([
            ['result_id' => $current, 'ref_key' => 'dough_18oz', 'label' => '18 oz', 'value' => 14, 'flagged' => false],
            ['result_id' => $current, 'ref_key' => 'dough_10oz', 'label' => '10 oz', 'value' => 22.5, 'flagged' => false],
            ['result_id' => $current, 'ref_key' => 'sauce', 'label' => 'Sauce', 'value' => null, 'flagged' => false],
        ]);

        $out = (new DoughSaucePlanService())->morningCount([self::A], ['2026-12-01', '2026-12-02']);

        $this->assertSame(['dough_18oz' => 10.0, 'dough_10oz' => null, 'sauce' => 3.0], $out[self::A]['2026-12-01']);
        $this->assertSame(['dough_18oz' => 14.0, 'dough_10oz' => 22.5, 'sauce' => null], $out[self::A]['2026-12-02']);
    }

    // ───────────────────────── Calendar feed ─────────────────────────

    public function test_the_calendar_entries_layer_counts_done_pending_overdue_and_missed_tasks(): void
    {
        $t = 'inventory-daily';

        // 2026-12-03 (before "now", 2026-12-04 03:00 UTC): one of each status.
        $this->taskInstance($t, self::A, '2026-12-03', 1, 'done');
        $this->taskInstance($t, self::A, '2026-12-03', 2, 'open', '2026-12-03 23:59:00'); // due time passed
        $this->taskInstance($t, self::A, '2026-12-03', 3, 'open', '2026-12-04 23:59:00'); // not yet due
        $this->taskInstance($t, self::A, '2026-12-03', 4, 'missed');
        $this->taskInstance($t, self::A, '2026-12-03', 5, 'skipped');
        $this->taskInstance($t, self::A, '2026-12-03', 6, 'cancelled');
        // A fully done day, another store's day and a day out of the range.
        $this->taskInstance($t, self::A, '2026-12-02', 1, 'done');
        $this->taskInstance($t, self::A, '2026-12-02', 2, 'done');
        $this->taskInstance($t, self::B, '2026-12-03', 1, 'done');
        $this->taskInstance($t, self::A, '2026-11-20', 1, 'done');

        $events = $this->callPrivate(new CalendarFeedController(), 'entries', [[self::A], Carbon::parse('2026-12-01', 'UTC'), Carbon::parse('2026-12-04', 'UTC')]);

        $byDate = array_column($events, null, 'date');
        $this->assertSame(['2026-12-02', '2026-12-03'], array_keys($byDate));

        $busy = $byDate['2026-12-03'];
        $this->assertSame('data:entry_day_summary:'.self::A.':2026-12-03', $busy['id']);
        $this->assertSame('entry_day_summary', $busy['type']);
        $this->assertSame('data', $busy['layer']);
        $this->assertSame(self::A, $busy['store']);
        $this->assertSame('overdue', $busy['status']);
        $this->assertSame(['done' => 1, 'pending' => 1, 'overdue' => 1, 'missed' => 1, 'total' => 4], $busy['counts']);
        $this->assertSame('Your Perfect Day 1/4 · 1 overdue · 1 missed', $busy['title']);

        $done = $byDate['2026-12-02'];
        $this->assertSame('done', $done['status']);
        $this->assertSame(['done' => 2, 'pending' => 0, 'overdue' => 0, 'missed' => 0, 'total' => 2], $done['counts']);
        $this->assertSame('Your Perfect Day 2/2', $done['title']);
    }

    // ───────────────────────── Report builder dataset ─────────────────────────

    public function test_the_task_results_dataset_keeps_its_key_and_lists_only_current_answers(): void
    {
        $this->assertContains(TaskResultsDataset::class, ReportDatasets::DATASETS);
        $this->assertSame('data.key_values', ReportDatasets::make('data.key_values')::KEY);

        $dataset = new TaskResultsDataset();
        // `key` (the old key label column) stays, as the step title, so saved definitions that use it still run.
        $this->assertSame(['store', 'date', 'template', 'step', 'key', 'value', 'text', 'yes_no', 'user'], array_column($dataset->toArray()['columns'], 'key'));
        $this->assertSame(['store', 'date'], $dataset->grain());

        $this->answer('money-owed-turned-off', 'items_turned_off', self::A, '2026-12-01', 2, 1);
        $this->answer('money-owed-turned-off', 'items_turned_off', self::A, '2026-12-01', 3, 2);
        $this->answer('money-owed-turned-off', 'items_turned_off', self::A, '2026-12-01', 50, 3, true); // mistaken
        $this->answer('money-owed-turned-off', 'money_owed_ticket_submitted', self::A, '2026-12-01', true, 1);
        $this->answer('shift-notes', 'shift_notes', self::A, '2026-12-01', 'Oven was slow', 1);
        $this->answer('money-owed-turned-off', 'items_turned_off', self::B, '2026-12-01', 8, 1);
        $this->answer('money-owed-turned-off', 'items_turned_off', self::A, '2026-12-05', 8, 1); // after the period

        $run = fn (array $q) => app(DatasetQueryCompiler::class)->run($dataset, $q + [
            'stores' => [self::A],
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-03',
            'filters' => [],
        ]);

        $totals = $run([
            'columns' => ['template', 'step'],
            'aggregates' => [
                ['column' => 'value', 'fn' => 'sum', 'alias' => 'total'],
                ['column' => 'user', 'fn' => 'count_distinct', 'alias' => 'people'],
            ],
        ]);
        $this->assertSame([
            ['Money owed and items turned off', 'Any money owed? Did you submit a money owed ticket for all of it?', 1.0, 1],
            ['Money owed and items turned off', 'How many items did you turn off today?', 5.0, 2],
            ['Shift notes', 'What other things do you want to say about your shift?', null, 1],
        ], $totals['rows']);

        $notes = $run([
            'columns' => ['date', 'text'],
            'aggregates' => [],
            'filters' => [['column' => 'text', 'op' => 'not_null']],
        ]);
        $this->assertSame([['2026-12-01', 'Oven was slow']], $notes['rows']);

        $byKey = $run([
            'columns' => ['key'],
            'aggregates' => [['column' => 'value', 'fn' => 'sum', 'alias' => 'total']],
            'filters' => [['column' => 'key', 'op' => 'eq', 'value' => 'How many items did you turn off today?']],
        ]);
        $this->assertSame([['How many items did you turn off today?', 5.0]], $byKey['rows']);

        // count counts answers with a value: 2 + 1; the written note has none, the mistaken and late rows are out.
        $both = $run(['stores' => [self::A, self::B], 'columns' => ['store'], 'aggregates' => [['column' => 'value', 'fn' => 'count', 'alias' => 'n']]]);
        $this->assertSame([[self::A, 3], [self::B, 1]], $both['rows']);
    }

    // ───────────────────────── Same numbers after the import ─────────────────────────

    public function test_readers_give_the_old_numbers_once_the_old_answers_are_imported(): void
    {
        Schema::create('key_store_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('key_id');
            $table->string('store_id');
            $table->string('fill_mode')->default('role_each');
            $table->text('role_names')->nullable();
            $table->string('frequency_type');
            $table->unsignedInteger('interval')->default(1);
            $table->text('week_days')->nullable();
            $table->unsignedTinyInteger('month_day')->nullable();
            $table->integer('week_of_month')->nullable();
            $table->unsignedTinyInteger('week_day')->nullable();
            $table->unsignedTinyInteger('year_month')->nullable();
            $table->time('due_time')->nullable();
            $table->timestamp('last_notified_at')->nullable();
            $table->date('starts_at');
            $table->date('ends_at')->nullable();
            $table->timestamps();
        });
        Schema::create('entered_key_values', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('key_id');
            $table->string('store_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->date('entry_date');
            $table->text('value_text')->nullable();
            $table->decimal('value_number', 15, 4)->nullable();
            $table->boolean('value_boolean')->nullable();
            $table->text('value_json')->nullable();
            $table->text('note')->nullable();
            $table->boolean('is_mistaken')->default(false);
            $table->timestamp('superseded_at')->nullable();
            $table->unsignedBigInteger('corrected_from_id')->nullable();
            $table->timestamps();
        });
        Schema::create('entered_key_value_attachments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('entered_key_value_id');
            $table->string('file_path');
            $table->string('disk')->default('public');
            $table->string('original_name')->nullable();
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->timestamps();
        });
        DB::table('stores')->insert(['id' => 1, 'store_number' => self::A, 'name' => 'A', 'timezone' => 'America/New_York', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $old = fn (int $key, string $date, int $user, array $o = []) => DB::table('entered_key_values')->insert($o + [
            'key_id' => $key, 'store_id' => self::A, 'user_id' => $user, 'entry_date' => $date, 'is_mistaken' => false,
            'created_at' => "{$date} 21:00:00", 'updated_at' => "{$date} 21:00:00",
        ]);

        // Items turned off (27): two managers on the 30th, a corrected answer on the 1st.
        $old(27, '2026-11-30', 1, ['value_number' => 5]);
        $old(27, '2026-11-30', 2, ['value_number' => 1]);
        $old(27, '2026-12-01', 1, ['value_number' => 9, 'is_mistaken' => true]);
        $old(27, '2026-12-01', 1, ['value_number' => 2, 'created_at' => '2026-12-01 21:30:00', 'updated_at' => '2026-12-01 22:00:00']);
        // Hours (25, 26) and labor before and after the cutoff (23, 28).
        $old(25, '2026-12-02', 1, ['value_number' => 31.25]);
        $old(25, '2026-12-02', 2, ['value_number' => 33.75]);
        $old(26, '2026-12-01', 1, ['value_number' => 1.5]);
        $old(23, '2026-07-02', 1, ['value_number' => 160]);
        $old(28, '2026-07-08', 1, ['value_number' => 200]);
        // Dough and sauce counts (34, 35, 36).
        $old(34, '2026-12-02', 1, ['value_number' => 6]);
        $old(35, '2026-12-02', 1, ['value_number' => 30.5]);
        $old(36, '2026-12-02', 1, ['value_number' => 12]);

        $this->assertSame(0, Artisan::call('tasks:import-keys'));
        // The importer saves the date through a model: sqlite keeps it with a time, MySQL's DATE column does not.
        DB::table('task_instances')->update(['business_date' => DB::raw('substr(business_date, 1, 10)')]);

        $reports = $this->reports();
        $day = fn (string $date) => $this->day($date);

        $this->assertSame(3.0, $this->callPrivate($reports, 'itemsTurnedOffForRange', [self::A, $day('2026-11-30'), $day('2026-12-01')]));
        $this->assertSame(33.75, $this->callPrivate($reports, 'taskAnswerLatest', [self::A, ['labor-and-hours', 'normal_hours'], $day('2026-12-01'), $day('2026-12-03')]));
        $this->assertSame(1.5, $this->callPrivate($reports, 'taskAnswerLatest', [self::A, ['labor-and-hours', 'overtime_hours'], $day('2026-12-01'), $day('2026-12-03')]));
        $this->assertSame(160.0, $this->callPrivate($reports, 'laborValueSumForRange', [self::A, $day('2026-07-02'), $day('2026-07-02')]));
        $this->assertSame(200.0, $this->callPrivate($reports, 'laborValueSumForRange', [self::A, $day('2026-07-07'), $day('2026-07-07')]));
        $this->assertSame(
            [self::A => ['2026-07-02' => 160.0, '2026-07-07' => 200.0]],
            $this->callPrivate($reports, 'businessLaborByStoreDate', [[self::A], $day('2026-07-01'), $day('2026-07-08')]),
        );
        $this->assertSame(
            ['dough_18oz' => 12.0, 'dough_10oz' => 30.5, 'sauce' => 6.0],
            (new DoughSaucePlanService())->morningCount([self::A], ['2026-12-02'])[self::A]['2026-12-02'],
        );
    }
}
