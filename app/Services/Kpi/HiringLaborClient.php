<?php

namespace App\Services\Kpi;

use App\Support\FiscalCalendar;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/** HiringPizza's final labor, the labor figure of the store score (shared secret). */
class HiringLaborClient
{
    /** Each week is kept for every store at once: Hiring allows few calls. */
    private const CACHE_SECONDS = 300;

    private const RETRY_SECONDS = 60;

    /**
     * Final labor % of every store for each business week overlapping the range.
     * A store-week Hiring has no labor for yet is absent. Null when Hiring could
     * not be read: the score then keeps Data's own estimate and says so.
     *
     * @return array<string, array<string, float>>|null store number => week_start => percent
     */
    public function weeklyFinalLabor(CarbonInterface $from, CarbonInterface $to): ?array
    {
        $weeks = [];
        for ($week = FiscalCalendar::weekStart($from); $week->lte($to); $week = $week->addWeek()) {
            $weeks[$week->toDateString()] = 'kpi:final-labor:'.$week->toDateString();
        }

        $known = Cache::many(array_values($weeks));
        $missing = array_keys(array_filter($weeks, fn (string $key): bool => $known[$key] === null));

        if ($missing !== []) {
            $read = $this->read($missing[0], CarbonImmutable::parse(end($missing))->addDays(6)->toDateString());
            if ($read === null) {
                return null;
            }

            $fresh = [];
            foreach ($missing as $week) {
                $fresh[$weeks[$week]] = array_filter(array_map(fn (array $byWeek): ?float => isset($byWeek[$week]) ? (float) $byWeek[$week] : null, $read), fn (?float $p): bool => $p !== null);
            }
            Cache::putMany($fresh, self::CACHE_SECONDS);
            $known = $fresh + $known;
        }

        $byStore = [];
        foreach ($weeks as $week => $key) {
            foreach ($known[$key] as $store => $percent) {
                $byStore[$store][$week] = $percent;
            }
        }

        return $byStore;
    }

    /** @return array<string, array<string, float>>|null */
    private function read(string $from, string $to): ?array
    {
        if (Cache::has('kpi:final-labor:failed')) {
            return null;
        }

        try {
            $base = rtrim((string) config('services.hiring.base_url'), '/');
            if ($base === '') {
                throw new RuntimeException('HIRING_API_URL is not set');
            }

            $stores = Http::withHeaders(['X-Secret-Key' => config('services.hiring.secret_key')])
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(20)
                ->get($base.'/api/v1/labor/weekly', ['start_date' => $from, 'end_date' => $to])
                ->throw()
                ->json('by_store');

            return is_array($stores) ? $stores : throw new RuntimeException('Hiring labor/weekly returned no by_store object');
        } catch (Throwable $e) {
            report($e);
            Cache::put('kpi:final-labor:failed', true, self::RETRY_SECONDS);

            return null;
        }
    }
}
