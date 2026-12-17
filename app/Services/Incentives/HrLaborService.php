<?php

namespace App\Services\Incentives;

use Illuminate\Support\Facades\Http;

/**
 * Weekly Labor % and Overtime hours from the HR project
 * (GET {hr.base_url}/api/v1/labor/weekly?week_start=, secret header), saved in
 * the entered keys "Weekly Labor % (HR)" / "Weekly OT (HR)" dated the week's
 * Tuesday, with no user. A value the specialist entered (it has a user) is
 * never overwritten. The card uses these when incentives.labor_source = hr.
 */
class HrLaborService
{
    public function __construct(
        private readonly EnteredValueService $values,
        private readonly StoreDirectory $stores,
        private readonly AuditLogger $audit,
    ) {
    }

    /** @return array<int, array{store_number: string, labor_percent: ?float, overtime_hours: ?float}> */
    public function fetch(Week $week): array
    {
        $cfg = config('incentives.hr');
        if (($cfg['base_url'] ?? '') === '') {
            throw new \RuntimeException('HR_LABOR_BASE_URL is not set: the HR project address is unknown.');
        }

        $response = Http::acceptJson()
            ->timeout($cfg['timeout'] ?? 20)
            ->withHeaders([$cfg['secret_header'] => (string) $cfg['secret']])
            ->get($cfg['base_url'] . '/api/v1/labor/weekly', ['week_start' => $week->key()]);

        if (!$response->successful()) {
            throw new \RuntimeException("HR answered {$response->status()}: " . mb_substr($response->body(), 0, 300));
        }

        return array_values((array) ($response->json('stores') ?? $response->json('data') ?? []));
    }

    /**
     * Pull and save one week. Returns what happened per store.
     *
     * @return array{week_start: string, saved: int, unchanged: int, kept_specialist: string[], unknown_stores: string[], stores: array}
     */
    public function pull(Week $week): array
    {
        $rows = $this->fetch($week);
        $known = $this->stores->all();
        $keys = ['labor' => $this->values->keyId('labor_hr'), 'overtime' => $this->values->keyId('overtime_hr')];

        $out = ['week_start' => $week->key(), 'saved' => 0, 'unchanged' => 0, 'kept_specialist' => [], 'unknown_stores' => [], 'stores' => []];

        foreach ($rows as $row) {
            $number = (string) ($row['store_number'] ?? $row['store_id'] ?? '');
            $storeId = self::resolveStore($number, $known);
            if ($storeId === null) {
                $out['unknown_stores'][] = $number;
                continue;
            }

            $pairs = ['labor' => $row['labor_percent'] ?? null, 'overtime' => $row['overtime_hours'] ?? null];
            foreach ($pairs as $what => $value) {
                if (!is_numeric($value)) {
                    continue;
                }
                $current = $this->values->currentRow($keys[$what], $storeId, $week->key());
                if ($current && $current->user_id !== null) {
                    $out['kept_specialist'][] = "{$storeId}:{$what}";
                    continue;
                }
                if ($current && abs((float) $current->value_number - (float) $value) < 0.00005) {
                    $out['unchanged']++;
                    continue;
                }
                $this->values->save($keys[$what], $storeId, $week->key(), (float) $value, 'HR weekly labor', null);
                $this->audit->log('labor_hr', "{$storeId}|{$week->key()}", $what, $current?->value_number, $value, 'pulled from HR', null);
                $out['saved']++;
            }
            $out['stores'][] = ['store_id' => $storeId, 'labor_percent' => $pairs['labor'], 'overtime_hours' => $pairs['overtime']];
        }

        return $out;
    }

    /**
     * HR's store number → the Data store id: exact match first, then the
     * number without leading zeros against each id's first segment
     * ("3795" or "03795" → "03795-00001").
     *
     * @param string[] $known
     */
    public static function resolveStore(string $number, array $known): ?string
    {
        $number = trim($number);
        if ($number === '') {
            return null;
        }
        if (in_array($number, $known, true)) {
            return $number;
        }
        $norm = ltrim(explode('-', $number)[0], '0');
        $matches = array_values(array_filter($known, fn ($id) => ltrim(explode('-', (string) $id)[0], '0') === $norm));

        return count($matches) === 1 ? $matches[0] : null;
    }
}
