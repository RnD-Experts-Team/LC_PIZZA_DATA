<?php

namespace App\Services\Kpi;

use App\Models\Kpi\KpiDoubler;
use App\Models\Kpi\KpiLcAuditAmount;
use App\Models\Kpi\KpiManagerWeek;
use App\Models\Kpi\KpiWeekOverride;
use App\Models\Store;
use App\Models\UserStoreRole;
use App\Support\FiscalCalendar;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** What a KPI period is made of: its weeks, its Doublers, and who ran each store in each week. */
class KpiPeriodService
{
    private const MANAGER_ROLE = 'Store Manager';

    private const DAYS_TO_RUN_A_STORE = 3;

    public function __construct(private readonly ScreensShiftsClient $screens)
    {
    }

    /**
     * The Tuesdays of the period's weeks, oldest first: its fiscal weeks, less
     * the ones moved out, plus the ones moved in.
     *
     * @return list<string>
     */
    public function weeks(int $year, int $period): array
    {
        $fiscal = $this->fiscalWeeks($year, $period);
        $moved = KpiWeekOverride::query()->whereIn('week_start', $fiscal)->pluck('week_start')->all();
        $added = KpiWeekOverride::query()->where('year', $year)->where('period', $period)->pluck('week_start')->all();

        $weeks = array_values(array_unique(array_merge(array_diff($fiscal, $moved), $added)));
        sort($weeks);

        return $weeks;
    }

    /** Makes these the period's weeks. A week taken from another period leaves it; one of its own left out counts in none. @param list<string> $weeks */
    public function setWeeks(int $year, int $period, array $weeks): void
    {
        DB::transaction(function () use ($year, $period, $weeks) {
            $fiscal = $this->fiscalWeeks($year, $period);
            $current = $this->weeks($year, $period);

            foreach (array_diff($current, $weeks) as $week) {
                in_array($week, $fiscal, true)
                    ? KpiWeekOverride::query()->updateOrCreate(['week_start' => $week], ['year' => null, 'period' => null])
                    : KpiWeekOverride::query()->where('week_start', $week)->delete();
            }

            foreach (array_diff($weeks, $current) as $week) {
                in_array($week, $fiscal, true)
                    ? KpiWeekOverride::query()->where('week_start', $week)->delete()
                    : KpiWeekOverride::query()->updateOrCreate(['week_start' => $week], ['year' => $year, 'period' => $period]);
            }
        });
    }

    /** @param list<int> $userIds */
    public function setDoublers(int $year, int $period, array $userIds): void
    {
        DB::transaction(function () use ($year, $period, $userIds) {
            KpiDoubler::query()->where('year', $year)->where('period', $period)->delete();

            foreach ($userIds as $userId) {
                KpiDoubler::query()->create(['year' => $year, 'period' => $period, 'user_id' => $userId]);
            }
        });
    }

    /** Sets the LC Audit dollars of these people from this period on; everyone else keeps theirs. @param list<array{user_id: int, amount: float}> $amounts */
    public function setLcAuditAmounts(int $year, int $period, array $amounts): void
    {
        DB::transaction(function () use ($year, $period, $amounts) {
            foreach ($amounts as $row) {
                KpiLcAuditAmount::query()->updateOrCreate(
                    ['year' => $year, 'period' => $period, 'user_id' => $row['user_id']],
                    ['amount' => $row['amount']]
                );
            }
        });
    }

    /** Everyone's LC Audit dollars in the period: the last set in it or before it. @return Collection<int, float> by user id */
    public function lcAuditAmounts(int $year, int $period): Collection
    {
        return KpiLcAuditAmount::query()
            ->where(fn ($q) => $q->where('year', '<', $year)->orWhere(fn ($q) => $q->where('year', $year)->where('period', '<=', $period)))
            ->orderBy('year')->orderBy('period')
            ->pluck('amount', 'user_id');
    }

    /**
     * Who ran each store in each of the weeks; today's Store Managers where a
     * store-week is not saved yet.
     *
     * @param  list<string>  $weeks
     * @return Collection<int, array{week_start: string, store_id: string, user_id: int}>
     */
    public function managers(array $weeks): Collection
    {
        $saved = KpiManagerWeek::query()->whereIn('week_start', $weeks)->orderBy('store_id')->orderBy('user_id')
            ->get(['week_start', 'store_id', 'user_id'])
            ->toBase()
            ->map(fn (KpiManagerWeek $m): array => $m->only(['week_start', 'store_id', 'user_id']));
        $isSaved = $saved->mapWithKeys(fn (array $m): array => [$m['week_start'].$m['store_id'] => true]);
        $current = $this->currentManagers();

        return $saved->concat(collect($weeks)->flatMap(
            fn (string $week) => $current->map(fn (array $m): array => ['week_start' => $week] + $m)
        )->reject(fn (array $m): bool => $isSaved->has($m['week_start'].$m['store_id'])))->whereNotNull('user_id')->values();
    }

    /**
     * Saves who ran each store in an ended week: whoever worked there most of
     * their week by Screens, and its Store Managers unless they worked elsewhere
     * (one on holiday all week still runs the store). A store already saved, or
     * set by hand, is left as it is. False while the week is not final in Screens.
     */
    public function saveManagers(string $weekStart): bool
    {
        $shifts = $this->screens->week($weekStart);
        if ($shifts === null) {
            return false;
        }

        $ran = collect($shifts)->groupBy(fn (array $s): string => $s['store_id'].'|'.$s['user_id'])
            ->filter(fn (Collection $s): bool => $s->count() >= self::DAYS_TO_RUN_A_STORE)
            ->map(fn (Collection $s): array => ['store_id' => $s[0]['store_id'], 'user_id' => $s[0]['user_id']])->values();
        $ran = $ran->concat($this->currentManagers()->whereNotIn('user_id', $ran->pluck('user_id')))->groupBy('store_id');

        $saved = KpiManagerWeek::query()->where('week_start', $weekStart)->pluck('store_id');
        $stores = Store::query()->where('is_active', true)->whereNotIn('store_number', $saved)->pluck('store_number');

        DB::transaction(function () use ($weekStart, $stores, $ran) {
            foreach ($stores as $store) {
                $this->writeManagers($weekStart, $store, $ran->get($store, collect())->pluck('user_id')->all());
            }
        });

        return true;
    }

    /** @param list<int> $userIds who ran the store that week, instead of whoever it had */
    public function setManagers(string $weekStart, string $store, array $userIds): void
    {
        DB::transaction(function () use ($weekStart, $store, $userIds) {
            KpiManagerWeek::query()->where('week_start', $weekStart)->where('store_id', $store)->delete();
            $this->writeManagers($weekStart, $store, $userIds);
        });
    }

    /** @param list<int> $userIds none = nobody ran it, kept as a row so the roles do not fill it in */
    private function writeManagers(string $weekStart, string $store, array $userIds): void
    {
        foreach ($userIds ?: [null] as $userId) {
            KpiManagerWeek::query()->create(['week_start' => $weekStart, 'store_id' => $store, 'user_id' => $userId]);
        }
    }

    /** The Store Manager role held at a store (a role held for all stores runs none of them). */
    private function currentManagers(): Collection
    {
        return UserStoreRole::query()
            ->where('role_name', self::MANAGER_ROLE)
            ->where('active', true)
            ->whereIn('store_id', Store::query()->where('is_active', true)->select('store_number'))
            ->orderBy('store_id')->orderBy('user_id')
            ->get(['store_id', 'user_id'])
            ->toBase()
            ->map(fn (UserStoreRole $r): array => ['store_id' => $r->store_id, 'user_id' => (int) $r->user_id]);
    }

    /** @return list<string> */
    private function fiscalWeeks(int $year, int $period): array
    {
        [$start, $end] = FiscalCalendar::periodRange($year, $period);
        $weeks = [];
        for ($week = $start; $week->lte($end); $week = $week->addWeek()) {
            $weeks[] = $week->toDateString();
        }

        return $weeks;
    }
}
