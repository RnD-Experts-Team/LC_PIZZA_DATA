<?php

namespace Tests\Feature\Incentives;

use App\Models\Incentives\IncWeek;
use App\Services\Incentives\ScoreSources\FixtureScoreSource;
use App\Services\Incentives\ScoreSources\ScoreSource;
use Database\Seeders\IncentivesDemoSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesAuthServer;
use Tests\IncentivesTestCase as TestCase;

/** The demo world the test page uses is consistent, and November is ready to close. */
class DemoSeederTest extends TestCase
{
    use FakesAuthServer;

    public function test_demo_data_can_be_seeded_and_the_month_can_be_closed(): void
    {
        Storage::fake('local');
        Bus::fake();
        $this->fakeAuthServer();

        $this->seed(IncentivesDemoSeeder::class);
        config(['incentives.only_stores' => IncentivesDemoSeeder::STORES]);
        $this->app->instance(ScoreSource::class, new FixtureScoreSource());

        $this->assertSame(5, IncWeek::query()->where('status', 'published')->count());

        // 99002 week 11-10: 13/20 HNR+ with 50% → 16.5
        $card = $this->getJson('/api/stores/99002/incentives/weeks/2026-11-10', $this->headers())->assertOk()->json();
        $this->assertEquals(16.5, collect($card['lines'])->firstWhere('metric', 'hnr')['points']);

        // December week 2 is blocked by 99004's missing HNR+ until the specialist fills it.
        $this->postJson('/api/incentives/weeks/2026-12-08/publish', [], $this->headers())->assertStatus(422);
        $this->postJson('/api/incentives/weeks/2026-12-08/overrides', ['store_id' => '99004', 'reason' => 'HNR+ from email',
            'changes' => [['metric' => 'hnr', 'field' => 'points', 'value' => 17]]], $this->headers())->assertOk();
        $this->postJson('/api/incentives/weeks/2026-12-08/publish', [], $this->headers())->assertOk();

        // November: missing LC for 99004 and no store of the month yet.
        $m = '/api/incentives/months/2026-11';
        $this->postJson("{$m}/lock", [], $this->headers())->assertOk();
        $blockers = $this->getJson("{$m}/kpi/preview", $this->headers())->assertOk()->json('blockers');
        $this->assertContains('LC audit missing for: 99004.', $blockers);

        $this->putJson("{$m}/lc-audit", ['stores' => [['store_id' => '99004', 'percent' => 92]]], $this->headers())->assertOk();
        $this->putJson("{$m}/store-of-month", ['store_id' => '99001'], $this->headers())->assertOk();
        $people = collect($this->postJson("{$m}/finalize", [], $this->headers())->assertOk()->json('people'))->keyBy('user_id');

        $this->assertNotNull($people[90001]['final_percent']);
        $this->assertGreaterThan(0, $people[90001]['store_of_month']);
        $this->assertGreaterThan(0, $people[90002]['coverage']);
    }
}
