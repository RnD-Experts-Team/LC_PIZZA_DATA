<?php

namespace App\Services\Goals;

use App\Models\Goal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Goals of many stores at once: read a date range, and save many goals in one
 * transaction (a number adds or changes a goal, null removes it).
 * A goal is one store, one metric and one Tuesday-to-Monday week.
 */
class GoalBulkService
{
    /** Rows per upsert. */
    private const CHUNK = 500;

    /** Keys per delete query: each is an OR group, and SQLite allows only so deep an expression. */
    private const DELETE_CHUNK = 200;

    /**
     * Every goal of $stores that touches $from..$to, also one that runs over
     * several weeks and started before $from (the store score uses those too).
     *
     * @param  array<int, string>  $stores
     * @return list<array<string, mixed>>
     */
    public function read(array $stores, string $from, string $to): array
    {
        return Goal::query()->without('metric')
            ->whereIn('store_id', $stores)
            ->where('week_start_date', '<=', $to)
            ->where('week_end_date', '>=', $from)
            ->orderBy('store_id')->orderBy('week_start_date')->orderBy('goal_metric_id')
            ->get()
            ->map(fn (Goal $g): array => self::present($g))
            ->all();
    }

    /**
     * @param  list<array{store_id: string, goal_metric_id: int|string, week_start_date: string, goal: mixed}>  $rows  checked by SaveGoalsBulkRequest
     * @return list<array<string, mixed>> the goals of those rows as they are now (removed ones are not in it)
     */
    public function save(array $rows): array
    {
        $set = [];
        $remove = [];

        foreach ($rows as $row) {
            $week = CarbonImmutable::parse($row['week_start_date']);
            $key = [
                'goal_metric_id' => (int) $row['goal_metric_id'],
                'store_id' => (string) $row['store_id'],
                'week_start_date' => $week->toDateString(),
            ];

            if ($row['goal'] === null) {
                $remove[] = $key;
            } else {
                $set[] = $key + ['week_end_date' => $week->addDays(6)->toDateString(), 'goal' => (string) $row['goal']];
            }
        }

        DB::transaction(function () use ($set, $remove) {
            foreach (array_chunk($set, self::CHUNK) as $chunk) {
                Goal::query()->upsert($chunk, ['goal_metric_id', 'store_id', 'week_start_date'], ['week_end_date', 'goal']);
            }
            foreach (array_chunk($remove, self::DELETE_CHUNK) as $chunk) {
                $this->matching($chunk)->delete();
            }
        });

        GoalScoreCache::forget(array_column($rows, 'store_id'), array_column(array_merge($set, $remove), 'week_start_date'));

        $asked = [];
        foreach (array_merge($set, $remove) as $key) {
            $asked[self::key($key['store_id'], $key['goal_metric_id'], $key['week_start_date'])] = true;
        }

        return Goal::query()->without('metric')
            ->whereIn('store_id', array_unique(array_column($rows, 'store_id')))
            ->whereIn('goal_metric_id', array_unique(array_map('intval', array_column($rows, 'goal_metric_id'))))
            ->whereIn('week_start_date', array_unique(array_column(array_merge($set, $remove), 'week_start_date')))
            ->orderBy('store_id')->orderBy('week_start_date')->orderBy('goal_metric_id')
            ->get()
            ->filter(fn (Goal $g): bool => isset($asked[self::key($g->store_id, (int) $g->goal_metric_id, $g->week_start_date->toDateString())]))
            ->map(fn (Goal $g): array => self::present($g))
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    public static function present(Goal $goal): array
    {
        return [
            'id' => $goal->id,
            'store_id' => $goal->store_id,
            'goal_metric_id' => (int) $goal->goal_metric_id,
            'week_start_date' => $goal->week_start_date->toDateString(),
            'week_end_date' => $goal->week_end_date->toDateString(),
            'goal' => $goal->goal,
        ];
    }

    public static function key(string $store, int $metricId, string $weekStart): string
    {
        return "{$store}|{$metricId}|{$weekStart}";
    }

    /** @param  array<int, array{goal_metric_id: int, store_id: string, week_start_date: string}>  $keys */
    private function matching(array $keys): Builder
    {
        return Goal::query()->where(function (Builder $q) use ($keys) {
            foreach ($keys as $key) {
                $q->orWhere(fn (Builder $w) => $w->where('goal_metric_id', $key['goal_metric_id'])
                    ->where('store_id', $key['store_id'])
                    ->where('week_start_date', $key['week_start_date']));
            }
        });
    }
}
