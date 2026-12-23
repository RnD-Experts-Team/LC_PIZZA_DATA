<?php

namespace App\Services\Kpi;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/** Who worked at which store on which day, from ScreensPizza's daily totals (shared secret). */
class ScreensShiftsClient
{
    /** Hours connected to a store's screens that make a shift there; less is someone looking in. */
    private const SHIFT_HOURS = 3;

    /** Screens rebuilds its last final days once a day, so a week is not kept longer than this. */
    private const CACHE_SECONDS = 3600;

    /**
     * Every shift of the business week, or null while its last day may still be going on.
     *
     * @return list<array{date: string, store_id: string, user_id: int}>|null
     */
    public function week(string $weekStart): ?array
    {
        $key = "kpi:screens-shifts:{$weekStart}";
        $shifts = Cache::get($key) ?? $this->read($weekStart);

        if ($shifts !== null) {
            Cache::put($key, $shifts, self::CACHE_SECONDS);
        }

        return $shifts;
    }

    private function read(string $weekStart): ?array
    {
        $base = rtrim((string) config('services.screens.base_url'), '/');

        if ($base === '') {
            throw new RuntimeException('SCREENS_API_URL is not set');
        }

        $dates = array_map(fn (int $i): string => CarbonImmutable::parse($weekStart)->addDays($i)->toDateString(), range(0, 6));
        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn (string $date) => $pool->as($date)
                ->withHeaders(['X-Secret-Key' => config('services.screens.secret_key')])
                ->acceptJson()
                ->timeout(20)
                ->get($base.'/api/usage/export/daily', ['date' => $date]),
            $dates
        ));

        $shifts = [];
        foreach ($dates as $date) {
            $response = $responses[$date];

            if (! $response instanceof Response || $response->failed()) {
                report($response instanceof Throwable ? $response : $response->toException());
                abort(503, 'Work days could not be read from Screens. Try again in a moment.');
            }
            if (! $response->json('final')) {
                return null;
            }

            foreach ($response->json('managers') as $manager) {
                foreach (collect($manager['stations'])->groupBy('store') as $store => $stations) {
                    if ($stations->sum('connected_hours') >= self::SHIFT_HOURS) {
                        $shifts[] = ['date' => $date, 'store_id' => (string) $store, 'user_id' => (int) $manager['user_id']];
                    }
                }
            }
        }

        return $shifts;
    }
}
