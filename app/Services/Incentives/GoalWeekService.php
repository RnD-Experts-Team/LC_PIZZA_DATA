<?php

namespace App\Services\Incentives;

use App\Models\Goal;
use App\Models\GoalMetric;
use App\Models\Incentives\IncAuditLog;
use App\Observers\GoalObserver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Goals of all stores for one week, in the existing `goals` table. */
class GoalWeekService
{
    public function __construct(
        private readonly StoreDirectory $stores,
        private readonly TargetsService $targets,
    ) {
    }

    public function grid(Week $week): array
    {
        $metrics = GoalMetric::query()->orderBy('id')->get(['id', 'name']);
        $goals = Goal::query()->whereDate('week_start_date', $week->key())->get()
            ->groupBy('store_id')
            ->map(fn ($g) => $g->mapWithKeys(fn ($goal) => [$goal->goal_metric_id => (float) $goal->goal]));

        return [
            'week_start' => $week->key(),
            'week_end' => $week->end()->toDateString(),
            'started' => CarbonImmutable::today()->greaterThanOrEqualTo($week->start),
            'metrics' => $metrics,
            'stores' => collect($this->stores->all())->map(fn ($s) => [
                'store_id' => $s,
                'goals' => (object) ($goals[$s] ?? collect())->all(),
            ])->values(),
        ];
    }

    /**
     * Save many goals at once: all or nothing. value null = delete the goal.
     * After the week has started a reason is required.
     *
     * @param array<int, array{store_id: string, goal_metric_id: int, goal: ?float}> $rows
     */
    public function save(Week $week, array $rows, ?string $reason): array
    {
        if (CarbonImmutable::today()->greaterThanOrEqualTo($week->start) && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => 'The week has started: a reason is required.']);
        }

        $metricIds = GoalMetric::query()->pluck('id')->all();
        $known = $this->stores->all();
        foreach ($rows as $i => $r) {
            if (!in_array((int) $r['goal_metric_id'], $metricIds, true)) {
                throw ValidationException::withMessages(["goals.$i.goal_metric_id" => "Unknown metric {$r['goal_metric_id']}."]);
            }
            if ($known !== [] && !in_array((string) $r['store_id'], $known, true)) {
                throw ValidationException::withMessages(["goals.$i.store_id" => "Store {$r['store_id']} does not exist."]);
            }
        }

        $changed = 0;
        $changedStores = [];
        GoalObserver::$reason = $reason;
        try {
            DB::transaction(function () use ($week, $rows, $reason, &$changed, &$changedStores) {
                foreach ($rows as $r) {
                    $goal = Goal::query()->where(['goal_metric_id' => $r['goal_metric_id'], 'store_id' => (string) $r['store_id']])
                        ->whereDate('week_start_date', $week->key())->first();

                    if ($r['goal'] === null || $r['goal'] === '') {
                        if ($goal) {
                            $goal->delete();
                            $changed++;
                            $changedStores[] = (string) $r['store_id'];
                        }
                        continue;
                    }

                    if ($goal) {
                        $goal->goal = (float) $r['goal'];
                        if ($goal->isDirty('goal')) {
                            $goal->save();
                            $changed++;
                            $changedStores[] = (string) $r['store_id'];
                        }
                    } else {
                        Goal::create([
                            'goal_metric_id' => (int) $r['goal_metric_id'],
                            'store_id' => (string) $r['store_id'],
                            'week_start_date' => $week->key(),
                            'week_end_date' => $week->end()->toDateString(),
                            'goal' => (float) $r['goal'],
                        ]);
                        $changed++;
                        $changedStores[] = (string) $r['store_id'];
                    }
                }

                // Each store's people hear once per save (sent after commit).
                $this->targets->notifySaved($week, $changedStores, $reason);
            });
        } finally {
            GoalObserver::$reason = null;
        }

        return ['changed' => $changed] + $this->grid($week);
    }

    /** Copy every goal of one week to another (only where the target has none). */
    public function copy(Week $from, Week $to, ?string $reason): array
    {
        $rows = Goal::query()->whereDate('week_start_date', $from->key())->get()
            ->map(fn ($g) => ['store_id' => $g->store_id, 'goal_metric_id' => $g->goal_metric_id, 'goal' => (float) $g->goal]);
        $existing = Goal::query()->whereDate('week_start_date', $to->key())->get()
            ->map(fn ($g) => $g->store_id . '|' . $g->goal_metric_id)->all();
        $rows = $rows->reject(fn ($r) => in_array($r['store_id'] . '|' . $r['goal_metric_id'], $existing, true))->values()->all();

        return $this->save($to, $rows, $reason ?? "copied from {$from->key()}");
    }

    public function changes(Week $week)
    {
        return IncAuditLog::query()->where('subject', 'goal')->where('subject_id', 'like', '%|' . $week->key())
            ->orderByDesc('id')->limit(500)->get();
    }
}
