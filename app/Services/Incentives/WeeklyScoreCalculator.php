<?php

namespace App\Services\Incentives;

use App\Models\Incentives\Dispute;
use App\Models\Incentives\DisputeItem;
use App\Models\Incentives\IncScoreOverride;
use App\Models\Incentives\IncWeekScore;
use App\Services\Incentives\ScoreSources\ScoreSource;

/**
 * A store's weekly card, in the order of BACKEND_DESIGN.md section 8:
 *   1. goal / actual / points per metric from the ScoreSource
 *   2. closing counts (specialist entry, else the source's count)
 *   3. the specialist's overrides (latest per field wins)
 *   4. accepted disputes: points + lost × percent (official card only)
 *   5. closing penalty: online × 25 + store × 35
 *   6. score = max(0, points − penalty), unless the total itself was overridden
 */
class WeeklyScoreCalculator
{
    /**
     * Metrics whose points we can recompute from goal + actual. Labor and
     * Overtime use the store score's own formulas (ReportsController) on the
     * full week. HNR+ is tiered on several numbers, so it is not here: change
     * its points directly.
     */
    public const RECALCULABLE = ['labor', 'overtime_hours', 'portal', 'orders_vs_sales', 'transfer_in', 'items_turned_off'];

    /** Metrics the HR project can supply (labor_source = hr), with their entered key. */
    private const HR_KEYS = ['labor' => 'labor_hr', 'overtime_hours' => 'overtime_hr'];

    public function __construct(
        private readonly ScoreSource $source,
        private readonly EnteredValueService $values,
    ) {
    }

    /** The live card: source + closing entry + overrides. What the specialist sees before publishing. */
    public function live(string $storeId, Week $week): array
    {
        $base = $this->source->forStore($storeId, $week);
        $overrides = $this->overrides($storeId, $week);

        $hr = [];
        if (config('incentives.labor_source') === 'hr') {
            foreach (self::HR_KEYS as $metric => $key) {
                $hr[$metric] = $this->values->current($this->values->keyId($key), $storeId, $week->key());
            }
        }
        $missing = $base['missing'];

        $closingOnline = $this->values->current($this->values->keyId('closing_online'), $storeId, $week->key());
        $closingStore = $this->values->current($this->values->keyId('closing_store'), $storeId, $week->key());

        $lines = [];
        foreach (config('incentives.metrics') as $metric => $def) {
            $b = $base['lines'][$metric] ?? ['goal' => null, 'actual' => null, 'points' => null];
            $ov = $overrides[$metric] ?? [];
            $max = (float) $def['max'];

            $goal = array_key_exists('goal', $ov) ? $this->num($ov['goal']) : $b['goal'];
            $actual = $b['actual'];
            $calculated = $b['points'];
            $actualSource = 'reports';

            // HR numbers replace the report's Labor / Overtime when configured.
            if (array_key_exists($metric, $hr)) {
                $missing = array_values(array_filter($missing, fn (string $m) => strtok($m, ':') !== $metric));
                if ($hr[$metric] === null) {
                    $missing[] = "{$metric}: no HR data";
                    $actual = null;
                    $calculated = null;
                } else {
                    $actual = $hr[$metric];
                    $actualSource = 'hr';
                    $calculated = self::pointsFor($metric, $goal, $actual, $max);
                    if ($calculated === null) {
                        $missing[] = "{$metric}: no goal";
                    }
                }
            }

            if (array_key_exists('actual', $ov)) {
                $actual = $this->num($ov['actual']);
                $actualSource = 'specialist';
            }

            if (array_key_exists('points', $ov)) {
                $points = (float) $ov['points'];
            } elseif (array_key_exists('actual', $ov) || array_key_exists('goal', $ov)) {
                $points = self::pointsFor($metric, $goal, $actual, $max) ?? $calculated;
            } else {
                $points = $calculated;
            }

            $lines[] = $this->line($metric, $def['label'], $goal, $actual, $points, $max) + [
                'calculated_points' => $calculated,
                'overridden' => array_keys($ov),
                'actual_source' => $actualSource,
            ];
        }

        // A missing number the specialist supplied (points, or an actual/goal that recalculates) is no longer missing.
        $fixed = [];
        foreach ($lines as $l) {
            if ($l['points'] !== null && array_intersect(['points', 'actual', 'goal'], $l['overridden']) !== []) {
                $fixed[$l['metric']] = true;
            }
        }

        $online = array_key_exists('closing_online', $overrides['_card'] ?? [])
            ? (int) $overrides['_card']['closing_online']
            : (int) ($closingOnline ?? $base['closing']['online']);
        $store = array_key_exists('closing_store', $overrides['_card'] ?? [])
            ? (int) $overrides['_card']['closing_store']
            : (int) ($closingStore ?? $base['closing']['store']);

        $total = $overrides['_card']['total'] ?? null;

        return $this->finish([
            'store_id' => $storeId,
            'week_start' => $week->key(),
            'lines' => $lines,
            'closing' => [
                'online' => $online,
                'store' => $store,
                'source' => $closingOnline !== null || $closingStore !== null ? 'specialist' : 'reports',
            ],
            'total_override' => $total === null ? null : (float) $total,
            // A missing number the specialist filled in by hand is no longer missing.
            'missing' => array_values(array_filter(
                $missing,
                fn (string $m) => !isset($fixed[strtok($m, ':')]) && !isset($overrides['_card']['total']),
            )),
        ]);
    }

    /**
     * The official card: the latest published snapshot, plus decided disputes.
     * Null when the week was never published for this store.
     */
    public function official(string $storeId, Week $week): ?array
    {
        $snap = IncWeekScore::query()
            ->where(['store_id' => $storeId, 'week_start' => $week->key()])
            ->orderByDesc('version')
            ->first();

        if (!$snap) {
            return null;
        }

        $returned = $this->returnedPoints($storeId, $week);

        $lines = [];
        foreach ($snap->lines as $line) {
            $back = $returned[$line['metric']] ?? 0.0;
            $points = min((float) $line['max'], (float) $line['points'] + $back);
            $lines[] = $this->line($line['metric'], $line['label'], $line['goal'], $line['actual'], $points, (float) $line['max'])
                + ['original_points' => (float) $line['points'], 'returned' => round($back, 2)];
        }

        $card = $this->finish([
            'store_id' => $storeId,
            'week_start' => $week->key(),
            'lines' => $lines,
            'closing' => [
                'online' => (int) ($snap->closing['online'] ?? 0),
                'store' => (int) ($snap->closing['store'] ?? 0),
                'returned' => round($returned['closing'] ?? 0.0, 2),
            ],
            'total_override' => $snap->total_overridden ? $snap->score : null,
            'missing' => [],
        ]);

        return $card + [
            'version' => $snap->version,
            'published_at' => $snap->created_at?->toIso8601String(),
            'original_score' => $snap->score,
        ];
    }

    /** Points for a metric from goal and actual, for the metrics with a simple rule; null otherwise. */
    public static function pointsFor(string $metric, mixed $goal, mixed $actual, float $max): ?float
    {
        if (!is_numeric($actual)) {
            return null;
        }
        $actual = (float) $actual;

        return match ($metric) {
            'labor' => ($range = self::range($goal)) === null ? null
                : \App\Http\Controllers\API\ReportsController::laborScore($range[0], $range[1], $actual, $max)[0],
            'overtime_hours' => is_numeric($goal)
                ? \App\Http\Controllers\API\ReportsController::overtimeHoursScoreNew((float) $goal, $actual, $max) : null,
            'portal' => is_numeric($goal) ? max(0.0, $max - max(0.0, (float) $goal - $actual)) : null,
            'orders_vs_sales' => is_numeric($goal) ? max(0.0, $max - abs($actual - (float) $goal)) : null,
            'transfer_in' => $actual > 0 ? 0.0 : $max,
            'items_turned_off' => $actual <= 0 ? $max : ($actual < 2 ? $max - 3.5 : 0.0),
            default => null,
        };
    }

    /** Labor's goal is a floor–ceil range ("18–21", "18-21" or [18, 21]). */
    private static function range(mixed $goal): ?array
    {
        if (is_array($goal) && count($goal) === 2 && is_numeric($goal[0]) && is_numeric($goal[1])) {
            return [(float) $goal[0], (float) $goal[1]];
        }
        if (is_string($goal) && preg_match('/^\s*(-?[\d.]+)\s*[–-]\s*(-?[\d.]+)\s*$/u', $goal, $m)) {
            return [(float) $m[1], (float) $m[2]];
        }

        return null;
    }

    public static function label(float $score): string
    {
        foreach (config('incentives.labels') as $threshold => $label) {
            if ($score >= $threshold) {
                return $label;
            }
        }

        return 'Poor';
    }

    public static function penalty(int $online, int $store): float
    {
        return $online * (float) config('incentives.closing.online_penalty')
            + $store * (float) config('incentives.closing.store_penalty');
    }

    private function finish(array $card): array
    {
        $pointsTotal = round(array_sum(array_map(fn ($l) => (float) ($l['points'] ?? 0), $card['lines'])), 2);
        $penalty = self::penalty($card['closing']['online'], $card['closing']['store']) - ($card['closing']['returned'] ?? 0.0);
        $penalty = round(max(0.0, $penalty), 2);
        $calculated = round(max(0.0, $pointsTotal - $penalty), 2);
        $score = $card['total_override'] ?? $calculated;

        $card['closing']['penalty'] = $penalty;

        return $card + [
            'points_total' => $pointsTotal,
            'calculated_score' => $calculated,
            'score' => round((float) $score, 2),
            'label' => self::label((float) $score),
        ];
    }

    private function line(string $metric, string $label, mixed $goal, mixed $actual, ?float $points, float $max): array
    {
        $points = $points === null ? null : round(min($max, max(0.0, $points)), 2);

        return [
            'metric' => $metric,
            'label' => $label,
            'goal' => $goal,
            'actual' => $actual,
            'points' => $points,
            'max' => $max,
            'lost' => $points === null ? $max : round($max - $points, 2),
        ];
    }

    /** Latest override per field: [metric => [field => value], '_card' => [field => value]]. A null value = removed. */
    private function overrides(string $storeId, Week $week): array
    {
        $out = [];
        IncScoreOverride::query()
            ->where(['store_id' => $storeId, 'week_start' => $week->key()])
            ->orderBy('id')
            ->get()
            ->each(function (IncScoreOverride $o) use (&$out) {
                $bucket = $o->metric ?? '_card';
                if ($o->new_value === null) {
                    unset($out[$bucket][$o->field]);
                } else {
                    $out[$bucket][$o->field] = $o->new_value;
                }
            });

        return $out;
    }

    /** Points given back by decided disputes, per metric ('closing' = penalty reduction). */
    private function returnedPoints(string $storeId, Week $week): array
    {
        $out = [];
        DisputeItem::query()
            ->whereIn('dispute_id', Dispute::query()->where(['store_id' => $storeId, 'week_start' => $week->key()])->select('id'))
            ->with('latestDecision')
            ->get()
            ->each(function (DisputeItem $item) use (&$out) {
                if ($item->latestDecision) {
                    $out[$item->metric] = ($out[$item->metric] ?? 0.0) + (float) $item->latestDecision->points_returned;
                }
            });

        return $out;
    }

    private function num(mixed $v): mixed
    {
        return is_numeric($v) ? (float) $v : $v;
    }
}
