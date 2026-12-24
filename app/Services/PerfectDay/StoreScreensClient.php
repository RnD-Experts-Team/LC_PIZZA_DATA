<?php

namespace App\Services\PerfectDay;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/** The screens a store has, from ScreensPizza's station list, without its drive through. */
class StoreScreensClient
{
    private const FRESH_SECONDS = 3600;

    /** The last list read is used while Screens cannot be reached. */
    private const KEEP_SECONDS = 604800;

    /** After a failure nothing is asked for this long, so a task list never waits on it store after store. */
    private const PAUSE_SECONDS = 60;

    private const PAUSE_KEY = 'perfect-day:screens:pause';

    /**
     * Empty when the list was never read: the step then asks for one screenshot, like any camera step.
     *
     * @return list<array{room: string, name: string}>
     */
    public function screens(string $store): array
    {
        $key = "perfect-day:screens:{$store}";
        $known = Cache::get($key);

        if (($known !== null && $known['read_at'] > now()->timestamp - self::FRESH_SECONDS) || Cache::has(self::PAUSE_KEY)) {
            return $known['screens'] ?? [];
        }

        $base = rtrim((string) config('services.screens.base_url'), '/');

        if ($base === '') {
            return [];
        }

        try {
            $screens = Http::acceptJson()->timeout(4)->get("{$base}/api/{$store}/stations")->throw()->collect()
                ->reject(fn (array $station) => ($station['type'] ?? null) === 'drive_through')
                ->map(fn (array $station) => ['room' => $station['room_name'], 'name' => $station['name']])
                ->values()->all();
        } catch (Throwable $e) {
            report($e);
            Cache::put(self::PAUSE_KEY, true, self::PAUSE_SECONDS);

            return $known['screens'] ?? [];
        }

        Cache::put($key, ['screens' => $screens, 'read_at' => now()->timestamp], self::KEEP_SECONDS);

        return $screens;
    }
}
