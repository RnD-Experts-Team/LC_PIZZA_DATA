<?php

namespace App\Services\Incentives;

use App\Models\Goal;
use App\Models\Incentives\IncAssignment;
use App\Models\UserStoreRole;

/**
 * Which stores exist / take part in a week. The Data project has no stores
 * table, so a store "exists" when it has goals or a role in user_store_roles.
 */
class StoreDirectory
{
    /** @return string[] */
    public function all(): array
    {
        return collect(Goal::query()->distinct()->pluck('store_id'))
            ->merge(UserStoreRole::query()->whereNotNull('store_id')->distinct()->pluck('store_id'))
            ->map(fn ($s) => (string) $s)->unique()->sort()->values()
            ->pipe(fn ($c) => $this->limit($c->all()));
    }

    public function exists(string $storeId): bool
    {
        return in_array($storeId, $this->all(), true);
    }

    /** Stores scored in a week: those with goals that week, or someone assigned there. @return string[] */
    public function forWeek(Week $week): array
    {
        return collect(Goal::query()->whereDate('week_start_date', $week->key())->distinct()->pluck('store_id'))
            ->merge(IncAssignment::query()->where('week_start', $week->key())->where('store_id', '!=', 'ALL')->distinct()->pluck('store_id'))
            ->map(fn ($s) => (string) $s)->unique()->sort()->values()
            ->pipe(fn ($c) => $this->limit($c->all()));
    }

    /** @param string[] $stores @return string[] */
    private function limit(array $stores): array
    {
        $only = config('incentives.only_stores', []);

        return $only === [] ? $stores : array_values(array_intersect($stores, $only));
    }
}
