<?php

namespace Tests\Feature\Incentives;

use App\Models\Incentives\IncCoverage;
use App\Models\Incentives\IncMonth;
use App\Services\EventConsume\EventRouter;
use App\Services\EventConsume\Handlers\IncentiveCoverageDeletedHandler;
use App\Services\EventConsume\Handlers\IncentiveCoverageRecordedHandler;
use Tests\Concerns\IncentivesTestSetup;
use Tests\IncentivesTestCase as TestCase;

/** Coverages are written in the Toolbox; Data keeps a copy from the events. */
class CoverageEventsTest extends TestCase
{
    use IncentivesTestSetup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIncentives(['S1']);
        $this->person(101, 'Rebecca Moore');
        $this->person(102, 'Nadia Hassan');
    }

    private function recorded(int $id = 1, string $date = '2026-12-03'): void
    {
        app(IncentiveCoverageRecordedHandler::class)->handle(['data' => [
            'coverage_id' => $id, 'date' => $date, 'absent_user_id' => 101, 'covered_by_user_id' => 102, 'note' => null,
        ]]);
    }

    public function test_the_router_knows_the_toolbox_subjects(): void
    {
        $router = new EventRouter();
        $this->assertSame(IncentiveCoverageRecordedHandler::class, $router->resolve('toolbox.v1.incentive.coverage.recorded'));
        $this->assertSame(IncentiveCoverageDeletedHandler::class, $router->resolve('toolbox.v1.incentive.coverage.deleted'));
    }

    public function test_recorded_is_idempotent_and_deleted_keeps_the_row(): void
    {
        $this->recorded();
        $this->recorded();
        $this->assertSame(1, IncCoverage::query()->count());

        app(IncentiveCoverageDeletedHandler::class)->handle(['data' => ['coverage_id' => 1, 'reason' => 'wrong day', 'deleted_by_user_id' => 9]]);
        $c = IncCoverage::query()->first();
        $this->assertNotNull($c->deleted_at);
        $this->assertSame('wrong day', $c->deleted_reason);
    }

    public function test_the_specialist_list_warns_when_the_absent_person_was_not_assigned(): void
    {
        IncMonth::create(['month' => '2026-12', 'status' => 'open', 'weeks' => ['2026-12-01', '2026-12-08', '2026-12-15', '2026-12-22']]);
        $this->recorded(1, '2026-12-03');
        $this->recorded(2, '2026-12-10');
        $this->assign(101, '2026-12-01', 'S1');

        $rows = collect($this->getJson('/api/incentives/coverages?month=2026-12', $this->headers())->assertOk()->json('coverages'))->keyBy('toolbox_coverage_id');
        $this->assertSame([], $rows[1]['warnings']);
        $this->assertCount(1, $rows[2]['warnings']);
        $this->assertSame('Nadia Hassan', $rows[1]['covered_by_name']);
    }
}
