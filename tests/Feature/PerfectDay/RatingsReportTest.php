<?php

namespace Tests\Feature\PerfectDay;

use App\Models\Employee;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskStepResult;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\User;
use App\Services\Analytics\EmployeeReportService;
use Carbon\CarbonImmutable;

/**
 * Shift ratings ("Rate the shift" tasks) in the employee report, in Business Reports and on the
 * employee's own ratings list. The template, steps and tasks are built here, not from the catalog.
 */
class RatingsReportTest extends ApiTestCase
{
    private const A = self::STORE;

    private const B = self::OTHER_STORE;

    private const C = '03795-00055';

    private TaskTemplate $ratingTemplate;

    private TaskTemplate $noteTemplate;

    protected function setUp(): void
    {
        parent::setUp();

        User::query()->create(['id' => 7, 'name' => 'Maya Manager', 'email' => 'maya@example.test']);
        User::query()->create(['id' => 8, 'name' => 'Sam Rowe', 'email' => 'sam@example.test']);

        $this->ratingTemplate = TaskTemplate::factory()->create(['slug' => 'shift-rating', 'name' => 'Rate the shift', 'category' => 'people']);
        TaskStep::factory()->create(['template_id' => $this->ratingTemplate->id, 'position' => 1, 'slug' => 'rating', 'answer_type' => 'rating', 'answer_required' => true]);
        TaskStep::factory()->create(['template_id' => $this->ratingTemplate->id, 'position' => 2, 'slug' => 'note', 'answer_type' => 'text']);

        $this->noteTemplate = TaskTemplate::factory()->create(['slug' => 'report-employee-note', 'name' => 'Employee note', 'category' => 'people']);
        TaskStep::factory()->create(['template_id' => $this->noteTemplate->id, 'position' => 1, 'slug' => 'note', 'answer_type' => 'text']);

        Employee::query()->create(['id' => 1, 'first_name' => 'Ann', 'last_name' => 'Able', 'store_id' => self::A, 'active' => true]);
        Employee::query()->create(['id' => 2, 'first_name' => 'Bo', 'last_name' => 'Baker', 'store_id' => self::A, 'active' => true]);
        Employee::query()->create(['id' => 3, 'first_name' => 'Cy', 'last_name' => 'Cole', 'store_id' => self::B, 'active' => true]);
        Employee::query()->create(['id' => 4, 'first_name' => 'Dee', 'last_name' => 'Dunn', 'store_id' => self::B, 'active' => true]);
    }

    // ───────────────────────── helpers ─────────────────────────

    private function answer(TaskInstance $instance, string $step, array $value, array $attributes = []): TaskStepResult
    {
        return TaskStepResult::query()->create($attributes + $value + [
            'instance_id' => $instance->id,
            'step_id' => TaskStep::where('template_id', $instance->template_id)->where('slug', $step)->value('id'),
            'user_id' => 7,
        ]);
    }

    /** One "Rate the shift" task of the employee's shift on the business date, rated at `$at` (UTC) by Maya. */
    private function rate(string $store, string $date, int $employee, ?int $rating, ?string $note = null, string $at = '', string $status = 'done', int $by = 7): TaskInstance
    {
        $instance = TaskInstance::factory()->create([
            'template_id' => $this->ratingTemplate->id,
            'store_id' => $store,
            'business_date' => $date,
            'source_type' => 'shift',
            'subject_employee_id' => $employee,
            'subject_name' => Employee::find($employee)->first_name,
            'status' => $status,
            'completed_by_user_id' => $by,
            'completed_at' => $at !== '' ? $at : $date.' 23:00:00',
        ]);

        if ($rating !== null) {
            $this->answer($instance, 'rating', ['value_number' => $rating]);
        }
        if ($note !== null) {
            $this->answer($instance, 'note', ['value_text' => $note]);
        }

        return $instance;
    }

    private function employeeNote(string $store, string $date, int $employee, string $text, string $at): TaskInstance
    {
        $instance = TaskInstance::factory()->create([
            'template_id' => $this->noteTemplate->id,
            'store_id' => $store,
            'business_date' => $date,
            'source_type' => 'report',
            'subject_employee_id' => $employee,
            'status' => 'done',
            'created_by_user_id' => 7,
            'completed_at' => $at,
        ]);
        $this->answer($instance, 'note', ['value_text' => $text]);

        return $instance;
    }

    /**
     * Business week Tue 2026-12-01 to Mon 2026-12-07 is "the week"; the one before is 11-24 to 11-30.
     * Store A: Ann 5, 2 and Bo 1 in the week, Ann 4 and Bo 2 the week before, Bo 2 the week after.
     * Store B: Cy 4 and 3, Dee 1. Left out: an open one, a cancelled one, one of long ago, no answer.
     */
    private function seedRatings(): void
    {
        $this->rate(self::A, '2026-12-02', 1, 5, 'Great', '2026-12-02 23:00:00');
        $this->employeeNote(self::A, '2026-12-03', 1, 'Came in late', '2026-12-03 20:00:00');
        $this->rate(self::A, '2026-12-03', 2, 1, 'Left early', '2026-12-04 03:00:00', by: 8);
        $this->rate(self::A, '2026-12-05', 1, 2, 'Slow', '2026-12-06 04:00:00');
        $this->rate(self::A, '2026-11-25', 1, 4, null, '2026-11-26 03:00:00');
        $this->rate(self::A, '2026-11-27', 2, 2, null, '2026-11-28 03:00:00');
        $this->rate(self::A, '2026-12-09', 2, 2, null, '2026-12-10 03:00:00');

        $this->rate(self::A, '2026-12-04', 2, 5, status: 'open');
        $this->rate(self::A, '2026-12-04', 2, 5, status: 'cancelled');
        $this->rate(self::A, '2026-12-04', 2, null);
        $this->rate(self::A, '2026-11-10', 1, 1);

        $this->rate(self::B, '2026-12-02', 3, 4);
        $this->rate(self::B, '2026-12-03', 3, 3);
        $this->rate(self::B, '2026-12-04', 4, 1);
    }

    // ───────────────────────── the employee report ─────────────────────────

    public function test_the_employee_report_has_the_weeks_ratings_per_employee_trend_and_notes(): void
    {
        $this->seedRatings();

        $report = app(EmployeeReportService::class)->getEmployeeReport(self::A, '2026-12-02', 2);
        $ratings = $report['ratings'];

        $this->assertSame(['average', 'count', 'low_count', 'by_employee', 'trend', 'notes'], array_keys($ratings));
        $this->assertSame(2.67, $ratings['average']);
        $this->assertSame(3, $ratings['count']);
        $this->assertSame(2, $ratings['low_count']);

        $this->assertSame([
            ['employee_id' => 1, 'name' => 'Ann Able', 'average' => 3.5, 'count' => 2, 'last_rating' => 2, 'last_at' => '2026-12-06T04:00:00Z'],
            ['employee_id' => 2, 'name' => 'Bo Baker', 'average' => 1.0, 'count' => 1, 'last_rating' => 1, 'last_at' => '2026-12-04T03:00:00Z'],
        ], $ratings['by_employee']);

        $this->assertSame([
            ['week_start' => '2026-11-24', 'average' => 3.0, 'count' => 2],
            ['week_start' => '2026-12-01', 'average' => 2.67, 'count' => 3],
        ], $ratings['trend']);

        $this->assertSame([
            ['at' => '2026-12-06T04:00:00Z', 'employee_id' => 1, 'name' => 'Ann Able', 'rating' => 2, 'note' => 'Slow', 'kind' => 'rating', 'by' => 'Maya Manager'],
            ['at' => '2026-12-04T03:00:00Z', 'employee_id' => 2, 'name' => 'Bo Baker', 'rating' => 1, 'note' => 'Left early', 'kind' => 'rating', 'by' => 'Sam Rowe'],
            ['at' => '2026-12-03T20:00:00Z', 'employee_id' => 1, 'name' => 'Ann Able', 'rating' => null, 'note' => 'Came in late', 'kind' => 'employee_note', 'by' => 'Maya Manager'],
            ['at' => '2026-12-02T23:00:00Z', 'employee_id' => 1, 'name' => 'Ann Able', 'rating' => 5, 'note' => 'Great', 'kind' => 'rating', 'by' => 'Maya Manager'],
        ], $ratings['notes']);

        // The old debrief keys are still there.
        $this->assertArrayHasKey('debriefs', $report);
        $this->assertSame(1, $report['debriefs']['total_count']);
    }

    public function test_the_trend_follows_the_requested_trailing_weeks_and_a_week_without_ratings_has_no_average(): void
    {
        $this->seedRatings();

        $trend = app(EmployeeReportService::class)->getEmployeeReport(self::A, '2026-12-02', 3)['ratings']['trend'];

        $this->assertSame(['2026-11-17', '2026-11-24', '2026-12-01'], array_column($trend, 'week_start'));
        $this->assertSame([null, 3.0, 2.67], array_column($trend, 'average'));
        $this->assertSame([0, 2, 3], array_column($trend, 'count'));
    }

    public function test_a_week_without_ratings_has_a_null_average_and_a_zero_count(): void
    {
        $this->seedRatings();

        $ratings = app(EmployeeReportService::class)->getEmployeeReport(self::A, '2026-12-30', 1)['ratings'];

        $this->assertNull($ratings['average']);
        $this->assertSame(0, $ratings['count']);
        $this->assertSame(0, $ratings['low_count']);
        $this->assertSame([], $ratings['by_employee']);
        $this->assertSame([], $ratings['notes']);
        $this->assertSame([['week_start' => '2026-12-29', 'average' => null, 'count' => 0]], $ratings['trend']);
    }

    public function test_a_corrected_answer_counts_once_with_its_current_value(): void
    {
        $instance = $this->rate(self::A, '2026-12-02', 1, null, null, '2026-12-02 23:00:00');
        $oldRating = $this->answer($instance, 'rating', ['value_number' => 1], ['is_mistaken' => true, 'superseded_at' => now()]);
        $this->answer($instance, 'rating', ['value_number' => 4], ['corrected_from_id' => $oldRating->id]);
        $oldNote = $this->answer($instance, 'note', ['value_text' => 'Typo'], ['is_mistaken' => true, 'superseded_at' => now()]);
        $this->answer($instance, 'note', ['value_text' => 'Good shift'], ['corrected_from_id' => $oldNote->id]);

        $ratings = app(EmployeeReportService::class)->getEmployeeReport(self::A, '2026-12-02', 1)['ratings'];

        $this->assertSame(4.0, $ratings['average']);
        $this->assertSame(1, $ratings['count']);
        $this->assertSame(0, $ratings['low_count']);
        $this->assertCount(1, $ratings['notes']);
        $this->assertSame([4, 'Good shift'], [$ratings['notes'][0]['rating'], $ratings['notes'][0]['note']]);

        $this->getApi('stores/'.self::A.'/employees/1/ratings')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('average', 4)
            ->assertJsonPath('items.0.rating', 4);
    }

    // ───────────────────────── Business Reports ─────────────────────────

    public function test_the_business_debriefs_have_ratings_per_store_and_in_total_with_the_lowest_employees(): void
    {
        $this->seedRatings();

        $report = app(EmployeeReportService::class)->getMultiStoreReport(
            [self::A, self::B, self::C],
            CarbonImmutable::parse('2026-12-01'),
            CarbonImmutable::parse('2026-12-14'),
        );

        $this->assertArrayHasKey('summary', $report);
        $this->assertArrayHasKey('weeks', $report);

        $total = $report['ratings'];
        $this->assertSame(['average', 'count', 'low_count', 'lowest', 'trend', 'by_store'], array_keys($total));
        $this->assertSame(2.57, $total['average']);
        $this->assertSame(7, $total['count']);
        $this->assertSame(4, $total['low_count']);
        // Dee has one rating: left out. Ann and Cy tie on 3.5: by name.
        $this->assertSame([
            ['employee_id' => 2, 'name' => 'Bo Baker', 'average' => 1.5, 'count' => 2],
            ['employee_id' => 1, 'name' => 'Ann Able', 'average' => 3.5, 'count' => 2],
            ['employee_id' => 3, 'name' => 'Cy Cole', 'average' => 3.5, 'count' => 2],
        ], $total['lowest']);
        $this->assertSame([
            ['week_start' => '2026-12-01', 'average' => 2.67, 'count' => 6],
            ['week_start' => '2026-12-08', 'average' => 2.0, 'count' => 1],
        ], $total['trend']);

        $a = $report['ratings']['by_store'][self::A];
        $this->assertSame([2.5, 4, 3], [$a['average'], $a['count'], $a['low_count']]);
        $this->assertSame([2, 1], array_column($a['lowest'], 'employee_id'));
        // One trend, for all the stores together; none per store.
        $this->assertSame(['average', 'count', 'low_count', 'lowest'], array_keys($a));
        $this->assertArrayNotHasKey('ratings', $report['by_store'][self::A]);

        $b = $report['ratings']['by_store'][self::B];
        $this->assertSame([2.67, 3, 1], [$b['average'], $b['count'], $b['low_count']]);
        $this->assertSame([3], array_column($b['lowest'], 'employee_id'));

        $c = $report['ratings']['by_store'][self::C];
        $this->assertNull($c['average']);
        $this->assertSame([0, 0], [$c['count'], $c['low_count']]);
        $this->assertSame([], $c['lowest']);
    }

    public function test_the_lowest_list_holds_five_employees_at_most(): void
    {
        foreach (range(10, 16) as $id) {
            Employee::query()->create(['id' => $id, 'first_name' => 'E'.$id, 'last_name' => 'Test', 'store_id' => self::A, 'active' => true]);
            $this->rate(self::A, '2026-12-02', $id, $id - 9);
            $this->rate(self::A, '2026-12-03', $id, $id - 9);
        }

        $report = app(EmployeeReportService::class)->getMultiStoreReport([self::A], CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-07'));

        $this->assertSame([10, 11, 12, 13, 14], array_column($report['ratings']['lowest'], 'employee_id'));
    }

    // ───────────────────────── one employee ─────────────────────────

    public function test_the_employee_endpoint_lists_the_ratings_and_notes_newest_first_within_from_and_to(): void
    {
        $this->seedRatings();

        $json = $this->getApi('stores/'.self::A.'/employees/1/ratings?from=2026-12-01&to=2026-12-07')->assertOk()->json();

        $this->assertSame(['average', 'count', 'items'], array_keys($json));
        $this->assertEquals(3.5, $json['average']);
        $this->assertSame(2, $json['count']);
        $this->assertSame(['at', 'rating', 'note', 'kind', 'by', 'task_id'], array_keys($json['items'][0]));
        $this->assertSame(['rating', 'employee_note', 'rating'], array_column($json['items'], 'kind'));
        $this->assertSame([2, null, 5], array_column($json['items'], 'rating'));
        $this->assertSame(['Slow', 'Came in late', 'Great'], array_column($json['items'], 'note'));
        $this->assertSame(['2026-12-06T04:00:00Z', '2026-12-03T20:00:00Z', '2026-12-02T23:00:00Z'], array_column($json['items'], 'at'));
        $this->assertSame(['Maya Manager', 'Maya Manager', 'Maya Manager'], array_column($json['items'], 'by'));
        $this->assertSame(
            TaskInstance::where('template_id', $this->ratingTemplate->id)->where('subject_employee_id', 1)->whereDate('business_date', '2026-12-05')->value('id'),
            $json['items'][0]['task_id'],
        );
    }

    public function test_the_employee_endpoint_without_a_range_has_everything_of_that_store_and_employee(): void
    {
        $this->seedRatings();

        $json = $this->getApi('stores/'.self::A.'/employees/1/ratings')->assertOk()->json();

        // Ann: 5, 2, 4 and the old 1 (11-10); the note; the other store's and the other employee's are not hers.
        $this->assertSame(4, $json['count']);
        $this->assertEquals(3.0, $json['average']);
        $this->assertSame([2, null, 5, 4, 1], array_column($json['items'], 'rating'));
        $this->assertSame(['rating', 'employee_note', 'rating', 'rating', 'rating'], array_column($json['items'], 'kind'));

        $other = $this->getApi('stores/'.self::B.'/employees/1/ratings')->assertOk()->json();
        $this->assertSame(['average' => null, 'count' => 0, 'items' => []], $other);
    }

    public function test_the_employee_endpoint_checks_from_and_to(): void
    {
        $this->getApi('stores/'.self::A.'/employees/1/ratings?from=soon')->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->getApi('stores/'.self::A.'/employees/1/ratings?from=2026-12-05&to=2026-12-01')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getApi('stores/'.self::A.'/employees/1/ratings?to=2026-12-01')->assertOk();
    }
}
