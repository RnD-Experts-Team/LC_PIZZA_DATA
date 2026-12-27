<?php

namespace App\Support;

/**
 * The goal metrics the weekly store score reads, by id (ReportsController,
 * the KPI and Business Reports find a goal by these ids, not by name).
 */
final class ScoreGoalMetrics
{
    public const IDS = [
        'sales' => 4,
        'normal_hours' => 9,
        'normal_hours_floor' => 17,
        'normal_hours_ceil' => 18,
        'overtime_hours' => 10,
        'portal' => 11,
        'hnr' => 12,
        'orders_vs_sales' => 15,
        'labor_floor' => 19,
        'labor_ceil' => 20,
    ];

    /** Goals that are a percent, so 0 to 100. */
    public const PERCENT = [11, 12, 15, 19, 20];

    public static function isUsedByTheScore(int $metricId): bool
    {
        return in_array($metricId, self::IDS, true);
    }

    public static function isPercent(int $metricId): bool
    {
        return in_array($metricId, self::PERCENT, true);
    }
}
