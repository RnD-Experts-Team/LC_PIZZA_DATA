<?php

namespace App\Services\Incentives;

use App\Models\Goal;
use App\Models\GoalMetric;

/**
 * Goals of a week as CSV: one row per store, one column per goal metric
 * (by name). Import = preview (dry run) then save, all or nothing.
 * An empty cell leaves that goal as it is.
 */
class GoalImportService
{
    public function __construct(
        private readonly GoalWeekService $goals,
        private readonly StoreDirectory $stores,
    ) {
    }

    /** CSV text (UTF-8 with BOM, so Excel opens it) filled with the week's current goals. */
    public function template(Week $week): string
    {
        $grid = $this->goals->grid($week);
        $metrics = collect($grid['metrics']);
        $lines = [array_merge(['store_id'], $metrics->pluck('name')->all())];
        foreach ($grid['stores'] as $s) {
            $goals = (array) $s['goals'];
            $lines[] = array_merge([$s['store_id']], $metrics->map(fn ($m) => isset($goals[$m->id]) ? $this->fmt($goals[$m->id]) : '')->all());
        }

        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($lines as $line) {
            fputcsv($out, $line);
        }
        rewind($out);

        return stream_get_contents($out);
    }

    /**
     * @param array<int, array<string, mixed>> $rows each: store_id + metric name => value
     * @return array{ok: bool, saved: bool, rows: int, errors: array, changes: array}
     */
    public function import(Week $week, array $rows, ?string $reason, bool $dryRun): array
    {
        $metrics = GoalMetric::query()->get(['id', 'name'])->keyBy(fn ($m) => mb_strtolower(trim($m->name)));
        $known = $this->stores->all();
        $current = Goal::query()->whereDate('week_start_date', $week->key())->get()
            ->mapWithKeys(fn ($g) => [$g->store_id . '|' . $g->goal_metric_id => (float) $g->goal]);

        $errors = [];
        $changes = [];
        $seen = [];

        foreach ($rows as $i => $row) {
            $n = $i + 2; // spreadsheet row (header is row 1)
            $row = array_change_key_case(array_map(fn ($v) => is_string($v) ? trim($v) : $v, (array) $row), CASE_LOWER);
            $store = (string) ($row['store_id'] ?? '');

            if ($store === '') {
                $errors[] = ['row' => $n, 'column' => 'store_id', 'message' => 'store_id is empty.'];
                continue;
            }
            if (!in_array($store, $known, true)) {
                $errors[] = ['row' => $n, 'column' => 'store_id', 'message' => "Store {$store} does not exist."];
                continue;
            }
            if (isset($seen[$store])) {
                $errors[] = ['row' => $n, 'column' => 'store_id', 'message' => "Store {$store} is already on row {$seen[$store]}."];
                continue;
            }
            $seen[$store] = $n;

            $values = [];
            foreach ($row as $col => $value) {
                if ($col === 'store_id' || $value === null || $value === '') {
                    continue;
                }
                $metric = $metrics[mb_strtolower(trim($col))] ?? null;
                if (!$metric) {
                    $errors[] = ['row' => $n, 'column' => $col, 'message' => "Unknown goal metric \"{$col}\"."];
                    continue;
                }
                $clean = str_replace(['%', ','], '', (string) $value);
                if (!is_numeric($clean)) {
                    $errors[] = ['row' => $n, 'column' => $metric->name, 'message' => "\"{$value}\" is not a number."];
                    continue;
                }
                $values[$metric->id] = ['name' => $metric->name, 'value' => (float) $clean];
            }

            // Labor floor must not be above the ceiling (after this file).
            $floorId = $metrics['labor floor %']->id ?? null;
            $ceilId = $metrics['labor ceil %']->id ?? null;
            if ($floorId && $ceilId) {
                $floor = $values[$floorId]['value'] ?? $current["{$store}|{$floorId}"] ?? null;
                $ceil = $values[$ceilId]['value'] ?? $current["{$store}|{$ceilId}"] ?? null;
                if ($floor !== null && $ceil !== null && $floor > $ceil) {
                    $errors[] = ['row' => $n, 'column' => 'Labor Floor %', 'message' => "Labor floor {$floor} is above the ceiling {$ceil}."];
                }
            }

            foreach ($values as $metricId => $v) {
                $before = $current["{$store}|{$metricId}"] ?? null;
                if ($before === null || abs($before - $v['value']) > 0.00005) {
                    $changes[] = ['store_id' => $store, 'goal_metric_id' => $metricId, 'metric' => $v['name'], 'before' => $before, 'after' => $v['value']];
                }
            }
        }

        $result = ['ok' => $errors === [], 'saved' => false, 'rows' => count($rows), 'errors' => $errors, 'changes' => $changes];

        if ($dryRun || $errors !== [] || $changes === []) {
            return $result;
        }

        $this->goals->save($week, array_map(fn ($c) => [
            'store_id' => $c['store_id'], 'goal_metric_id' => $c['goal_metric_id'], 'goal' => $c['after'],
        ], $changes), $reason ?? 'CSV import');

        return ['saved' => true] + $result;
    }

    private function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
    }
}
