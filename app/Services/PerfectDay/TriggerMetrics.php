<?php

namespace App\Services\PerfectDay;

use App\Models\Aggregation\DailyStoreSummary;
use App\Models\Operational\WasteHot;

/**
 * The numbers a `pos_limit` trigger checks ("Yesterday's number missed its limit"), for one store and
 * day: the catalog the setup screen lists, each metric's value, and whether a value missed its limit.
 * A day counts as landed once its daily store summary exists, as for `pos_ready`.
 */
class TriggerMetrics
{
    public const COMPARISONS = ['above', 'below', 'either_way'];

    /** key => label, unit (money, percent, count), description, suggested comparison and limit. */
    public const CATALOG = [
        'over_short' => ['Over/short', 'money', 'Cash over or short for the day, from the daily store summary.', 'either_way', 5],
        'waste_cost' => ['Waste', 'money', 'The cost of the day\'s waste (item cost × quantity).', 'above', 50],
        'waste_percent' => ['Waste % of sales', 'percent', 'The waste cost as a percent of the day\'s net sales. Nothing when there were no sales.', 'above', 2],
        'cancelled_orders' => ['Cancelled orders', 'count', 'Orders cancelled that day.', 'above', 3],
        'refunded_orders' => ['Refunded orders', 'count', 'Orders refunded that day.', 'above', 3],
        'portal_on_time_rate' => ['Portal on time', 'percent', 'Portal orders put in before the promise time, as a percent of portal orders. Nothing when the portal was not used.', 'below', 90],
    ];

    /** @return array<int, array{key: string, label: string, unit: string, description: string, suggested: array{comparison: string, limit: float}}> */
    public function catalog(): array
    {
        return collect(self::CATALOG)->map(fn (array $m, string $key) => [
            'key' => $key,
            'label' => $m[0],
            'unit' => $m[1],
            'description' => $m[2],
            'suggested' => ['comparison' => $m[3], 'limit' => (float) $m[4]],
        ])->values()->all();
    }

    public static function label(string $metric): string
    {
        return self::CATALOG[$metric][0] ?? $metric;
    }

    public static function unit(string $metric): string
    {
        return self::CATALOG[$metric][1] ?? 'count';
    }

    /**
     * The metric for each day that has landed: day => value, or null when the data is in but says nothing
     * (no sales for a percent of sales, no portal orders). A day not in the answer has not landed yet.
     *
     * @param  array<int, string>  $dates  Y-m-d
     * @return array<string, ?float>
     */
    public function values(string $store, string $metric, array $dates): array
    {
        $summaries = DailyStoreSummary::query()
            ->where('franchise_store', $store)
            ->whereIn('business_date', $dates)
            ->get()
            ->keyBy(fn ($row) => substr((string) $row->getRawOriginal('business_date'), 0, 10));

        if ($summaries->isEmpty()) {
            return [];
        }

        $waste = in_array($metric, ['waste_cost', 'waste_percent'], true)
            ? WasteHot::query()
                ->where('franchise_store', $store)
                ->whereIn('business_date', $summaries->keys()->all())
                ->groupBy('business_date')
                ->selectRaw('business_date, SUM(COALESCE(item_cost, 0) * COALESCE(quantity, 0)) AS cost')
                ->get()
                ->mapWithKeys(fn ($row) => [substr((string) $row->getRawOriginal('business_date'), 0, 10) => (float) $row->cost])
            : collect();

        return $summaries->map(function ($row, string $date) use ($metric, $waste) {
            $wasteCost = round($waste->get($date, 0.0), 2);

            return match ($metric) {
                'over_short' => (float) $row->over_short,
                'cancelled_orders' => (float) $row->cancelled_orders,
                'refunded_orders' => (float) $row->refunded_orders,
                'portal_on_time_rate' => (int) $row->portal_used_orders > 0 ? (float) $row->portal_on_time_rate : null,
                'waste_cost' => $wasteCost,
                'waste_percent' => (float) $row->net_sales > 0 ? round($wasteCost / (float) $row->net_sales * 100, 2) : null,
                default => null,
            };
        })->all();
    }

    /** Whether the value is outside the limit. either_way: its absolute value is above the limit. */
    public static function missed(float $value, string $comparison, float $limit): bool
    {
        return match ($comparison) {
            'above' => $value > $limit,
            'below' => $value < $limit,
            'either_way' => abs($value) > $limit,
            default => false,
        };
    }
}
