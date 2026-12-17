<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Models\UserStoreRole;
use App\Services\Incentives\ScoreSources\ScoreSource;
use App\Services\Incentives\Week;
use Illuminate\Support\Facades\Bus;

/**
 * Shared setup for the incentives tests: the real auth middleware with a
 * faked pizzasys, the outbox job faked (no NATS), stores, and a score source
 * whose numbers the test decides.
 */
trait IncentivesTestSetup
{
    use FakesAuthServer;

    /** [week][store] => ['lines' => [metric => [goal, actual, points]], 'closing' => [...], 'missing' => [...]] */
    protected array $source = [];

    protected function setUpIncentives(array $stores = ['S1', 'S2']): void
    {
        $this->fakeAuthServer();
        Bus::fake();

        $owner = User::query()->create(['id' => 500, 'name' => 'Store Owner', 'email' => 'owner@example.test']);
        foreach ($stores as $i => $s) {
            UserStoreRole::query()->create(['id' => 7000 + $i, 'user_id' => $owner->id, 'store_id' => $s, 'role_name' => 'store_manager', 'active' => true]);
        }

        $test = $this;
        $this->app->instance(ScoreSource::class, new class($test) implements ScoreSource {
            public function __construct(private $test)
            {
            }

            public function forStore(string $storeId, Week $week): array
            {
                $row = $this->test->sourceRow($storeId, $week->key());
                $lines = [];
                foreach (array_keys(config('incentives.metrics')) as $m) {
                    $lines[$m] = $row['lines'][$m] ?? ['goal' => null, 'actual' => null, 'points' => null];
                }

                return ['lines' => $lines, 'closing' => $row['closing'] ?? ['online' => 0, 'store' => 0], 'missing' => $row['missing'] ?? []];
            }
        });
    }

    public function sourceRow(string $store, string $week): array
    {
        return $this->source[$week][$store] ?? ['missing' => ['labor: no data']];
    }

    /** Full points except where given: [metric => points]. */
    protected function setScore(string $week, string $store, array $points = [], array $closing = ['online' => 0, 'store' => 0]): void
    {
        $lines = [];
        foreach (config('incentives.metrics') as $m => $def) {
            $lines[$m] = ['goal' => 10, 'actual' => 10, 'points' => (float) ($points[$m] ?? $def['max'])];
        }
        $this->source[$week][$store] = ['lines' => $lines, 'closing' => $closing, 'missing' => []];
    }

    /** Points summing to $score exactly (reduces labor). */
    protected function setTotal(string $week, string $store, float $score): void
    {
        $lose = 100 - $score;
        $points = [];
        foreach (config('incentives.metrics') as $m => $def) {
            $take = min($lose, $def['max']);
            $points[$m] = $def['max'] - $take;
            $lose -= $take;
        }
        $this->setScore($week, $store, $points);
    }

    protected function assign(int $userId, string $week, string $store, int $days = 7): void
    {
        \App\Models\Incentives\IncAssignment::create(['user_id' => $userId, 'week_start' => $week, 'store_id' => $store, 'days' => $days]);
    }

    protected function person(int $userId, string $name, string $position = 'Store Manager', ?int $shift = 3, ?string $start = '2024-01-01'): void
    {
        User::query()->firstOrCreate(['id' => $userId], ['name' => $name, 'email' => "u{$userId}@example.test"]);
        \App\Models\Incentives\IncPerson::create(['user_id' => $userId, 'name' => $name, 'position' => $position, 'shift' => $shift, 'start_date' => $start, 'active' => true]);
    }

    protected function outboxSubjects(): array
    {
        return \App\Models\DataOutboxEvent::query()->orderBy('created_at')->pluck('subject')->all();
    }
}
