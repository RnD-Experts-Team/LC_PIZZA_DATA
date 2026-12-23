<?php

namespace App\Services\Kpi;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** HiringPizza's final labor, the labor figure of the store score (shared secret). */
class HiringLaborClient
{
    /**
     * Final labor % of every store for each business week overlapping the range.
     * A store-week Hiring has no labor for yet is absent. When Hiring does not
     * answer the request fails (503): a score with the estimate instead would
     * look final and not be.
     *
     * @return array<string, array<string, float>> store number => week_start => percent
     */
    public function weeklyFinalLabor(CarbonInterface $from, CarbonInterface $to): array
    {
        $base = rtrim((string) config('services.hiring.base_url'), '/');

        if ($base === '') {
            throw new RuntimeException('HIRING_API_URL is not set');
        }

        try {
            $stores = Http::withHeaders(['X-Secret-Key' => config('services.hiring.secret_key')])
                ->acceptJson()
                ->timeout(20)
                ->get($base.'/api/v1/labor/weekly', ['start_date' => $from->toDateString(), 'end_date' => $to->toDateString()])
                ->throw()
                ->json('by_store');
        } catch (ConnectionException|RequestException $e) {
            report($e);
            abort(503, 'Final labor could not be read from Hiring. Try again in a moment.');
        }

        if (! is_array($stores)) {
            throw new RuntimeException('Hiring labor/weekly returned no by_store object');
        }

        return array_map(fn (array $weeks): array => array_map('floatval', $weeks), $stores);
    }
}
