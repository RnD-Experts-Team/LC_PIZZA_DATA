<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskTrigger;
use Carbon\Carbon;
use Database\Seeders\PerfectDayCatalogSeeder;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SetsUpPerfectDayCommands;

/** "Rate the shift": one task per worked shift, about that employee, from the catalog's shift_end trigger. */
class GenerateShiftRatingTasksTest extends TestCase
{
    use SetsUpPerfectDayCommands;

    private array $shiftRows = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPerfectDayCommands();
        $this->store();
        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->seed(PerfectDayCatalogSeeder::class);
        // Only the catalog's shift-rating trigger runs here (the others read feeds this test has no tables for).
        TaskTrigger::query()->whereHas('template', fn ($q) => $q->where('slug', '!=', 'shift-rating'))->update(['is_active' => false]);

        Http::fake(fn (Request $request) => Http::response(['data' => str_contains($request->url(), 'shift') && ! str_contains($request->url(), 'clock') ? $this->shiftRows : []]));
    }

    private function shift(int $assignment, string $start, string $end, string $status = 'assigned'): array
    {
        return [
            'shift_id' => 100 + $assignment, 'assignment_id' => $assignment, 'assignment_status' => $status,
            'covers_assignment_id' => null, 'store_number' => '03795-00001', 'employee_id' => 500 + $assignment,
            'employee_name' => "Employee {$assignment}", 'position' => 'Cashier',
            'starts_at_utc' => Carbon::parse($start, 'UTC')->format('Y-m-d\TH:i:s\Z'),
            'ends_at_utc' => Carbon::parse($end, 'UTC')->format('Y-m-d\TH:i:s\Z'),
            'absence_reason' => null, 'has_unpublished_changes' => false,
        ];
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, TaskInstance> */
    private function ratings(): \Illuminate\Database\Eloquent\Collection
    {
        return TaskInstance::query()->whereHas('template', fn ($q) => $q->where('slug', 'shift-rating'))->orderBy('occurrence_key')->get();
    }

    public function test_one_rating_task_per_shift_about_its_employee(): void
    {
        $this->shiftRows = [
            $this->shift(11, '2026-12-04 14:00', '2026-12-04 22:00'),
            $this->shift(12, '2026-12-04 16:00', '2026-12-05 00:00'),
            $this->shift(13, '2026-12-04 16:00', '2026-12-05 00:00', 'released'),
        ];

        $this->artisan('tasks:generate')->assertSuccessful();
        $this->artisan('tasks:generate')->assertSuccessful();

        $ratings = $this->ratings();
        $this->assertSame(['shift:11:end', 'shift:12:end'], $ratings->pluck('occurrence_key')->all());
        $this->assertSame([511, 512], $ratings->pluck('subject_employee_id')->all());
        $this->assertSame('Employee 11', $ratings[0]->subject_name);

        // Shows at the shift end, due an hour later, late at three hours.
        $this->assertSame('2026-12-04 22:00:00', $ratings[0]->appears_at->toDateTimeString());
        $this->assertSame('2026-12-04 23:00:00', $ratings[0]->due_at->toDateTimeString());
        $this->assertSame('2026-12-05 01:00:00', $ratings[0]->late_at->toDateTimeString());

        $this->assertSame(['rating', 'note'], $ratings[0]->steps->pluck('slug')->all());
        $this->assertSame(['rating', 'text'], $ratings[0]->steps->pluck('answer_type')->all());
        $this->assertTrue((bool) $ratings[0]->steps[0]->answer_required);
    }
}
