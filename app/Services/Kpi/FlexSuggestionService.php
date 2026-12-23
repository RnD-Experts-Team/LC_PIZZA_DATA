<?php

namespace App\Services\Kpi;

use App\Models\Kpi\KpiFlexDay;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Days that look like flex: a manager was off more than their normal weekly
 * days and somebody else came in. Only a list to pick from: Screens cannot
 * tell which of the days off was the extra one, nor why they were off.
 */
class FlexSuggestionService
{
    private const NORMAL_DAYS_OFF = 2;

    public function __construct(
        private readonly KpiPeriodService $periods,
        private readonly ScreensShiftsClient $screens,
    ) {
    }

    /**
     * One row per manager and week with extra days off not recorded yet:
     * `extra_days` of the listed `days` are probably flex.
     *
     * @return list<array<string, mixed>>
     */
    public function period(int $year, int $period): array
    {
        $weeks = $this->periods->weeks($year, $period);
        $managers = $this->periods->managers($weeks)->groupBy('week_start');

        $rows = collect($weeks)
            ->filter(fn (string $week): bool => CarbonImmutable::parse($week)->addWeek()->lte(CarbonImmutable::today()))
            ->flatMap(fn (string $week): array => $this->week($week, $managers->get($week, collect())));

        $names = User::query()
            ->whereIn('id', $rows->pluck('user_id')->concat($rows->pluck('days')->flatten(1)->pluck('covered_by')->flatten())->unique())
            ->pluck('name', 'id');
        $person = fn (int $id): array => ['user_id' => $id, 'name' => $names[$id] ?? null];

        return $rows->map(fn (array $row): array => [
            'name' => $names[$row['user_id']] ?? null,
            'days' => array_map(fn (array $day): array => ['covered_by' => array_map($person, $day['covered_by'])] + $day, $row['days']),
        ] + $row)->values()->all();
    }

    /** @param Collection<int, array{week_start: string, store_id: string, user_id: int}> $managers the week's */
    private function week(string $week, Collection $managers): array
    {
        $shifts = collect($this->screens->week($week));
        // A day nobody worked anywhere (a holiday) is no one's day off.
        $openDays = $shifts->pluck('date')->unique()->sort()->values();
        $worked = $shifts->groupBy('user_id')->map(fn (Collection $s) => $s->pluck('date')->unique());
        $recorded = KpiFlexDay::query()->whereBetween('date', [$week, CarbonImmutable::parse($week)->addDays(6)->toDateString()])
            ->get()->groupBy('absent_user_id')->map(fn (Collection $d) => $d->pluck('date'));

        $rows = [];
        foreach ($managers->groupBy('user_id') as $userId => $ran) {
            $flex = $recorded->get($userId, collect());
            $off = $openDays->diff($worked->get($userId, collect()));
            $extra = $off->count() - self::NORMAL_DAYS_OFF - $flex->count();

            $stores = $ran->pluck('store_id');
            $own = $managers->whereIn('store_id', $stores)->pluck('user_id');
            $days = $off->diff($flex)->map(fn (string $date): array => [
                'date' => $date,
                'covered_by' => $shifts->where('date', $date)->whereIn('store_id', $stores)
                    ->pluck('user_id')->diff($own)->unique()->values()->all(),
            ])->filter(fn (array $day): bool => $day['covered_by'] !== [])->values()->all();

            if ($extra > 0 && $days !== []) {
                $rows[] = [
                    'week_start' => $week, 'user_id' => (int) $userId, 'stores' => $stores->values()->all(),
                    'days_off' => $off->count(), 'extra_days' => min($extra, count($days)), 'days' => $days,
                ];
            }
        }

        return $rows;
    }
}
