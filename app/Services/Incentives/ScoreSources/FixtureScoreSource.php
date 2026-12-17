<?php

namespace App\Services\Incentives\ScoreSources;

use App\Services\Incentives\Week;
use Illuminate\Support\Facades\Storage;

/**
 * LOCAL TESTING ONLY (INCENTIVES_SCORE_SOURCE=fixture). Reads the numbers
 * IncentivesDemoSeeder wrote to storage/app/incentives/fixture-lines.json,
 * so the whole flow can be tried without importing real sales data.
 */
class FixtureScoreSource implements ScoreSource
{
    public const PATH = 'incentives/fixture-lines.json';

    private ?array $data = null;

    public function forStore(string $storeId, Week $week): array
    {
        $this->data ??= Storage::disk('local')->exists(self::PATH)
            ? (json_decode(Storage::disk('local')->get(self::PATH), true) ?: [])
            : [];

        $row = $this->data[$week->key()][$storeId] ?? null;

        $lines = [];
        $missing = [];
        foreach (array_keys(config('incentives.metrics')) as $metric) {
            $line = $row['lines'][$metric] ?? null;
            $lines[$metric] = [
                'goal' => $line['goal'] ?? null,
                'actual' => $line['actual'] ?? null,
                'points' => isset($line['points']) ? (float) $line['points'] : null,
            ];
            if ($line === null) {
                $missing[] = "{$metric}: no data";
            }
        }

        return [
            'lines' => $lines,
            'closing' => ['online' => (int) ($row['closing']['online'] ?? 0), 'store' => (int) ($row['closing']['store'] ?? 0)],
            'missing' => $missing,
        ];
    }
}
