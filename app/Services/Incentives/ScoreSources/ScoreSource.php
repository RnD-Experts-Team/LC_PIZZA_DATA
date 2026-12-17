<?php

namespace App\Services\Incentives\ScoreSources;

use App\Services\Incentives\Week;

/**
 * Where a store's weekly goal / actual / points per metric come from,
 * before anything the specialist or a dispute changes.
 */
interface ScoreSource
{
    /**
     * @return array{
     *   lines: array<string, array{goal: mixed, actual: mixed, points: float|null}>,
     *   closing: array{online: int, store: int},
     *   missing: string[]
     * }  lines keyed by metric key of config('incentives.metrics'); points null = no data
     */
    public function forStore(string $storeId, Week $week): array;
}
