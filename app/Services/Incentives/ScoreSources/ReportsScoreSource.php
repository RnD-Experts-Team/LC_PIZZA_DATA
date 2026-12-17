<?php

namespace App\Services\Incentives\ScoreSources;

use App\Http\Controllers\API\ReportsController;
use App\Services\Incentives\Week;

/**
 * Production source: the existing store score (ReportsController), so there
 * is only one formula. Closing defaults come from its non-negotiable count:
 * Downtime = online closing (−25), anything else = store closing (−35).
 */
class ReportsScoreSource implements ScoreSource
{
    public function forStore(string $storeId, Week $week): array
    {
        $score = app(ReportsController::class)->weeklyStoreScore($storeId, $week->start);

        $byKey = [];
        foreach ($score['details'] ?? [] as $detail) {
            $byKey[$detail['key'] ?? ''] = $detail;
        }

        $lines = [];
        $missing = [];
        foreach (config('incentives.metrics') as $metric => $def) {
            $detail = null;
            foreach ($def['source_keys'] as $key) {
                if (isset($byKey[$key])) {
                    $detail = $byKey[$key];
                    break;
                }
            }

            if ($detail === null) {
                $lines[$metric] = ['goal' => null, 'actual' => null, 'points' => null];
                $missing[] = "{$metric}: no data";
                continue;
            }

            $goal = $this->goal($detail);
            if ($goal === null && !in_array($metric, ['transfer_in', 'items_turned_off'], true)) {
                $missing[] = "{$metric}: no goal";
            }

            $lines[$metric] = [
                'goal' => $goal,
                'actual' => $this->actual($detail),
                'points' => isset($detail['score']) ? (float) $detail['score'] : null,
            ];
        }

        $nn = $score['non_negotiable'] ?? [];

        return [
            'lines' => $lines,
            'closing' => ['online' => (int) ($nn['downtime'] ?? 0), 'store' => (int) ($nn['other'] ?? 0)],
            'missing' => $missing,
        ];
    }

    private function goal(array $d): mixed
    {
        if (isset($d['weekly_goal_floor'], $d['weekly_goal_ceil'])) {
            return $d['weekly_goal_floor'] . '–' . $d['weekly_goal_ceil'];
        }

        return $d['goal_percent'] ?? $d['weekly_goal'] ?? $d['goal'] ?? null;
    }

    private function actual(array $d): mixed
    {
        foreach (['actual_percent', 'actual_overtime_hours', 'actual_hours', 'count', 'transfer_in_count', 'actual'] as $key) {
            if (array_key_exists($key, $d)) {
                return $d[$key];
            }
        }

        return null;
    }
}
