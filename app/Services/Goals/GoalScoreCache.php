<?php

namespace App\Services\Goals;

use App\Support\FiscalCalendar;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Store scores are remembered (the KPI 5 minutes, Business Reports up to a day),
 * and they read the goals. When goals change, this forgets the KPI weeks that
 * were touched and gives Business Reports a new goals version for its keys.
 */
final class GoalScoreCache
{
    private const VERSION_KEY = 'goals:version';

    /** The key the KPI remembers one week's store scores under ($store null = every store). */
    public static function weekScoresKey(string $weekStart, ?string $store = null): string
    {
        return "kpi:week-scores:{$weekStart}:".($store ?? 'all');
    }

    /** Changes every time goals are saved; part of the Business Reports cache key. */
    public static function version(): string
    {
        return (string) Cache::get(self::VERSION_KEY, '0');
    }

    /**
     * @param  array<int, string>  $stores
     * @param  array<int, string>  $weekStarts  Tuesdays, Y-m-d
     */
    public static function forget(array $stores, array $weekStarts): void
    {
        foreach (array_unique($weekStarts) as $week) {
            Cache::forget(self::weekScoresKey($week));
            foreach (array_unique($stores) as $store) {
                Cache::forget(self::weekScoresKey($week, $store));
            }
        }

        Cache::forever(self::VERSION_KEY, (string) Str::ulid());
    }

    /** Forget every business week a goal from $start to $end touches. */
    public static function forgetRange(string $store, CarbonInterface $start, CarbonInterface $end): void
    {
        $weeks = [];
        for ($week = FiscalCalendar::weekStart($start); $week->lte($end); $week = $week->addWeek()) {
            $weeks[] = $week->toDateString();
        }

        self::forget([$store], $weeks);
    }

    public static function forgetGoal(string $store, mixed $start, mixed $end): void
    {
        if ($store === '' || $start === null || $end === null) {
            return;
        }

        self::forgetRange($store, CarbonImmutable::parse($start), CarbonImmutable::parse($end));
    }
}
