<?php

namespace App\Services\Incentives;

use App\Models\Goal;
use App\Models\GoalMetric;
use App\Models\Incentives\IncAssignment;
use App\Models\UserStoreRole;

/**
 * Who hears about targets:
 *  - store managers, when their store's targets for a week are saved;
 *  - the specialist, when targets for the coming week are still missing.
 */
class TargetsService
{
    public function __construct(
        private readonly StoreDirectory $stores,
        private readonly IncentiveEvents $events,
    ) {
    }

    /** People of a store for a week: its store managers + whoever is assigned there that week. @return int[] */
    public function storePeople(string $storeId, Week $week): array
    {
        return UserStoreRole::query()
            ->where('store_id', $storeId)
            ->where('role_name', config('incentives.store_manager_role'))
            ->where('active', true)
            ->pluck('user_id')
            ->merge(IncAssignment::query()->where(['week_start' => $week->key(), 'store_id' => $storeId])->pluck('user_id'))
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** @param string[] $storeIds */
    public function notifySaved(Week $week, array $storeIds, ?string $reason): void
    {
        foreach (array_unique($storeIds) as $storeId) {
            $this->events->notify(
                $this->storePeople($storeId, $week),
                'incentive_targets_saved',
                'Your targets are ready',
                "Targets for store {$storeId}, week of {$week->key()}, were saved" . ($reason ? ": {$reason}" : '.'),
                "/stores/{$storeId}/goals?week={$week->key()}",
            );
        }
    }

    /**
     * Stores missing one of the required goal metrics in a week.
     *
     * @return array<string, string[]> store_id => missing metric names
     */
    public function missing(Week $week): array
    {
        $required = GoalMetric::query()->whereIn('name', config('incentives.required_goal_metrics'))->pluck('name', 'id');
        $have = Goal::query()->whereDate('week_start_date', $week->key())->get(['store_id', 'goal_metric_id'])
            ->groupBy('store_id')->map(fn ($g) => $g->pluck('goal_metric_id')->all());

        $out = [];
        foreach ($this->stores->all() as $storeId) {
            $lack = $required->except($have[$storeId] ?? [])->values()->all();
            if ($lack !== []) {
                $out[$storeId] = $lack;
            }
        }

        return $out;
    }

    /** Tell the specialist which stores still lack targets. Returns the missing list. */
    public function remind(Week $week): array
    {
        $missing = $this->missing($week);
        if ($missing !== []) {
            $this->events->notify(
                config('incentives.specialist_user_ids', []),
                'incentive_targets_missing',
                'Targets missing',
                count($missing) . " store(s) have no complete targets for the week of {$week->key()}: " . implode(', ', array_keys($missing)) . '.',
                "/incentives/goals?week={$week->key()}",
            );
        }

        return $missing;
    }
}
