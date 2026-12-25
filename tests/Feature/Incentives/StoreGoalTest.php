<?php

namespace Tests\Feature\Incentives;

use App\Models\GoalMetric;
use Tests\Concerns\IncentivesTestSetup;
use Tests\IncentivesTestCase as TestCase;

/** Goals of one store: /stores/{store_id}/goals. The dashboard needs `metric` in every goal. */
class StoreGoalTest extends TestCase
{
    use IncentivesTestSetup;

    private int $labor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIncentives();
        $this->labor = GoalMetric::create(['name' => 'Labor'])->id;
    }

    public function test_create_list_and_update_all_return_the_metric(): void
    {
        $id = $this->postJson('/api/stores/S1/goals', [
            'goal_metric_id' => $this->labor,
            'week_start_date' => '2027-01-05',
            'week_end_date' => '2027-01-11',
            'goal' => 25.4,
        ], $this->headers())
            ->assertCreated()
            ->assertJsonPath('store_id', 'S1')
            ->assertJsonPath('metric.id', $this->labor)
            ->assertJsonPath('metric.name', 'Labor')
            ->json('id');

        $this->getJson('/api/stores/S1/goals', $this->headers())
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.metric.id', $this->labor);

        $this->getJson('/api/stores/S2/goals', $this->headers())
            ->assertOk()
            ->assertJsonPath('total', 0);

        $this->putJson("/api/stores/S1/goals/{$id}", ['goal' => 26], $this->headers())
            ->assertOk()
            ->assertJsonPath('metric.id', $this->labor);
    }
}
