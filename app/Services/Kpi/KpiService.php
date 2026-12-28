<?php

namespace App\Services\Kpi;

use App\Http\Controllers\API\ReportsController;
use App\Models\GoerReview;
use App\Models\Kpi\KpiDoubler;
use App\Models\Kpi\KpiFlexDay;
use App\Models\Kpi\KpiPayment;
use App\Models\Kpi\KpiStoreOfMonth;
use App\Models\Kpi\ScoreDispute;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The KPI of a period, always worked out from the current scores, disputes,
 * flex days and picks, so any correction shows at once.
 *
 * Store: the average of its weekly final scores (store score with final labor,
 * plus the points its disputes gave back).
 *
 * Manager: base = the average over the weeks of the store they ran (a week in
 * several stores is the average of those stores). Each day off moves 15% of
 * the absent manager's base to whoever covered. Everyone who ran the store of
 * the month gets its bonus. A store's LC Audit gains or loses dollars, beside
 * the KPI, for everyone who ran it in the period. Weeks that have not ended are listed, not counted.
 */
class KpiService
{
    private const FLEX_SHARE = 0.15;

    /** Percentage points for running the store of the month. */
    private const BONUS_STORE_MANAGER = 50;

    private const BONUS_DOUBLER = 25;

    public function __construct(
        private readonly ReportsController $reports,
        private readonly KpiPeriodService $periods,
        private readonly HiringLaborClient $labor,
    ) {
    }

    /** @return array<string, mixed> */
    public function store(string $store, int $year, int $period): array
    {
        $weeks = $this->periods->weeks($year, $period);
        $stores = $this->storeKpis($weeks, $store);

        return [
            'year' => $year,
            'period' => $period,
            'weeks' => $this->describeWeeks($weeks),
            'final_labor_unavailable' => $this->laborUnavailable($stores),
            'is_store_of_month' => $this->storeOfMonth($year, $period) === $store,
            'store' => ($stores[$store] ?? ['store' => $store, 'kpi' => null, 'weeks' => []])
                + ['lc_audit' => $this->lcAudits($weeks, $store)[$store] ?? null],
        ];
    }

    /** @return array<string, mixed> */
    public function period(int $year, int $period): array
    {
        $weeks = $this->periods->weeks($year, $period);
        $stores = $this->storeKpis($weeks);
        $storeOfMonth = $this->storeOfMonth($year, $period);
        $audits = $this->lcAudits($weeks);
        $doublers = KpiDoubler::query()->where('year', $year)->where('period', $period)->get()->pluck('user_id')->all();

        return [
            'year' => $year,
            'period' => $period,
            'weeks' => $this->describeWeeks($weeks),
            'final_labor_unavailable' => $this->laborUnavailable($stores),
            'store_of_month' => $storeOfMonth,
            'stores' => array_map(fn (array $s): array => $s + ['lc_audit' => $audits[$s['store']] ?? null], array_values($stores)),
            'managers' => $this->managerKpis($weeks, $stores, $storeOfMonth, $doublers, $this->lastPayment($year, $period), $audits, $this->periods->lcAuditAmounts($year, $period)),
        ];
    }

    /**
     * One store-week with its disputes applied. A dispute gives back its share
     * of the points the line is missing NOW, so a line corrected later is never
     * paid twice.
     *
     * @param  array<string, mixed>  $week  as ReportsController::weekStoreScores() has it
     * @param  Collection<int, ScoreDispute>  $disputes  the store-week's
     * @return array<string, mixed>
     */
    public function finalWeek(array $week, Collection $disputes): array
    {
        $byLine = $disputes->keyBy('line');
        $returnedOf = fn (string $line, float $lost): float => $lost * ($byLine->get($line)?->returnedShare() ?? 0.0);

        $total = 0.0;
        $lines = [];
        foreach ($week['details'] as $line) {
            $lost = max(0.0, $line['max'] - $line['score']);
            $returned = $returnedOf($line['key'], $lost);
            $total += $line['score'] + $returned;
            $lines[] = $line + ['lost' => round($lost, 2), 'returned' => round($returned, 2)];
        }

        $penalty = (float) $week['non_negotiable']['penalty'];
        $penaltyReturned = $returnedOf(ScoreDispute::NON_NEGOTIABLE, $penalty);

        return [
            'score' => $week['score'],
            'final_score' => round(max(0.0, $total - $penalty + $penaltyReturned), 2),
            'has_final_labor' => $week['has_final_labor'],
            'final_labor_unavailable' => $week['final_labor_unavailable'],
            'lines' => $lines,
            'non_negotiable' => $week['non_negotiable'] + ['returned' => round($penaltyReturned, 2)],
            'disputes' => $disputes->map(fn (ScoreDispute $d): array => $d->present($this->disputedLine($week, $d->line)))->values()->all(),
        ];
    }

    /**
     * Disputes of any stores and weeks, each with what its line is missing now.
     *
     * @param  Collection<int, ScoreDispute>  $disputes
     * @return list<array<string, mixed>>
     */
    public function presentDisputes(Collection $disputes): array
    {
        $this->readFinalLabor($disputes->pluck('week_start')->unique()->all());

        $scores = $disputes->groupBy('week_start')->map(function (Collection $ofWeek, string $week): array {
            $stores = $ofWeek->pluck('store_id')->unique();

            return $this->reports->weekStoreScores(CarbonImmutable::parse($week), $stores->count() === 1 ? $stores->first() : null);
        });

        return $disputes->map(fn (ScoreDispute $d): array => $d->present(
            $this->disputedLine($scores[$d->week_start][$d->store_id] ?? null, $d->line)
        ))->values()->all();
    }

    /**
     * What a week is missing on one line, before any dispute; null when it does not have it.
     *
     * @param  array<string, mixed>|null  $week  as ReportsController::weekStoreScores() has it
     * @return array{label: string, lost: float, max: ?float}|null
     */
    public function disputedLine(?array $week, string $key): ?array
    {
        if ($week === null) {
            return null;
        }
        if ($key === ScoreDispute::NON_NEGOTIABLE) {
            return ['label' => 'Non-negotiable', 'lost' => round((float) $week['non_negotiable']['penalty'], 2), 'max' => null];
        }

        $line = collect($week['details'])->firstWhere('key', $key);

        return $line === null ? null : ['label' => $line['label'], 'lost' => round(max(0.0, $line['max'] - $line['score']), 2), 'max' => $line['max']];
    }

    /** One call to Hiring for all these weeks; each week's score then has it cached. @param array<int, string> $weeks */
    private function readFinalLabor(array $weeks): void
    {
        if ($weeks !== []) {
            $this->labor->weeklyFinalLabor(CarbonImmutable::parse(min($weeks)), CarbonImmutable::parse(max($weeks)));
        }
    }

    /**
     * @param  list<string>  $weeks
     * @return array<string, array{store: string, kpi: ?float, weeks: list<array<string, mixed>>}>
     */
    private function storeKpis(array $weeks, ?string $store = null): array
    {
        $disputes = ScoreDispute::query()
            ->whereIn('week_start', $weeks)
            ->when($store !== null, fn ($q) => $q->where('store_id', $store))
            ->with(['files', 'submittedBy', 'decidedBy'])
            ->get()
            ->groupBy(fn (ScoreDispute $d): string => $d->store_id.'|'.$d->week_start);

        $ended = array_filter($weeks, $this->isOver(...));
        $this->readFinalLabor($ended);

        $out = [];
        foreach ($ended as $week) {
            foreach ($this->reports->weekStoreScores(CarbonImmutable::parse($week), $store) as $number => $score) {
                $out[$number] ??= ['store' => $number, 'kpi' => null, 'weeks' => []];
                $out[$number]['weeks'][] = ['week_start' => $week] + $this->finalWeek($score, $disputes->get($number.'|'.$week, collect()));
            }
        }

        foreach ($out as &$row) {
            $row['kpi'] = round(collect($row['weeks'])->avg('final_score'), 2);
        }
        unset($row);
        ksort($out);

        return $out;
    }

    /**
     * @param  list<string>  $weeks
     * @param  array<string, array<string, mixed>>  $stores
     * @param  list<int>  $doublers
     * @param  Collection<int, KpiPayment>  $paid  by user id
     * @param  array<string, array<string, mixed>>  $audits  by store number
     * @param  Collection<int, float>  $auditAmounts  by user id
     * @return list<array<string, mixed>>
     */
    private function managerKpis(array $weeks, array $stores, ?string $storeOfMonth, array $doublers, Collection $paid, array $audits, Collection $auditAmounts): array
    {
        $scores = [];
        foreach ($stores as $number => $store) {
            $scores[$number] = array_column($store['weeks'], 'final_score', 'week_start');
        }

        $flexDays = $this->flexDays($weeks);
        $byUser = $this->periods->managers($weeks)->groupBy('user_id');
        $userIds = $byUser->keys()->concat($flexDays->pluck('absent_user_id'))->concat($flexDays->pluck('covering_user_id'))
            ->concat($doublers)->concat($paid->keys())->unique()->values();
        $names = User::query()->whereIn('id', $userIds)->pluck('name', 'id');

        $ran = [];
        $base = [];
        foreach ($userIds as $userId) {
            $ran[$userId] = $byUser->get($userId, collect())->groupBy('week_start')->sortKeys()
                ->map(function (Collection $rows, string $week) use ($scores): array {
                    $ranStores = $rows->map(fn (array $m): array => ['store' => $m['store_id'], 'final_score' => $scores[$m['store_id']][$week] ?? null])->values();

                    // avg() leaves out the nulls, and is null when there is nothing else.
                    return ['week_start' => $week, 'score' => $ranStores->avg('final_score'), 'stores' => $ranStores->all()];
                })->values();
            $base[$userId] = $ran[$userId]->avg('score');
        }

        $points = fn (KpiFlexDay $day): float => self::FLEX_SHARE * ($base[$day->absent_user_id] ?? 0.0);

        return $userIds->map(function (int $userId) use ($ran, $base, $flexDays, $points, $names, $storeOfMonth, $doublers, $paid, $audits, $auditAmounts): array {
            $daysOff = $flexDays->where('absent_user_id', $userId);
            $covered = $flexDays->where('covering_user_id', $userId);
            $lost = $daysOff->sum($points);
            $gained = $covered->sum($points);

            $isDoubler = in_array($userId, $doublers, true);
            $ranStores = $ran[$userId]->pluck('stores')->flatten(1)->pluck('store')->unique();
            $ranStoreOfMonth = $storeOfMonth !== null && $ranStores->contains($storeOfMonth);
            $bonus = $ranStoreOfMonth ? ($isDoubler ? self::BONUS_DOUBLER : self::BONUS_STORE_MANAGER) : 0;

            $day = fn (KpiFlexDay $d, int $other, float $change): array => [
                'id' => $d->id, 'date' => $d->date, 'user_id' => $other, 'name' => $names[$other] ?? null, 'points' => round($change, 2),
            ];

            // Someone who only covered, and ran no store, still gets what they covered for.
            $kpi = $base[$userId] === null && $covered->isEmpty() ? null : round(($base[$userId] ?? 0.0) - $lost + $gained + $bonus, 2);
            $payment = $paid->get($userId);

            return [
                'user_id' => $userId,
                'name' => $names[$userId] ?? null,
                'position' => $isDoubler ? 'Doubler' : 'Store Manager',
                'base' => $base[$userId] === null ? null : round($base[$userId], 2),
                'flex' => round($gained - $lost, 2),
                'bonus' => $bonus,
                'kpi' => $kpi,
                // The latest payment; difference = what the KPI moved by since.
                'lc_audit' => $this->managerLcAudit($ranStores->map(fn (string $s): ?array => $audits[$s] ?? null)->filter(), $auditAmounts->get($userId)),
                'paid' => $payment === null ? null : $payment->only(['version', 'base', 'flex', 'bonus', 'kpi', 'lc_audit'])
                    + ['saved_at' => $payment->created_at, 'difference' => round(($kpi ?? 0.0) - $payment->kpi, 2)],
                'weeks' => $ran[$userId]->map(fn (array $w): array => ['score' => $w['score'] === null ? null : round($w['score'], 2)] + $w)->all(),
                'days_off' => $daysOff->map(fn (KpiFlexDay $d): array => $day($d, $d->covering_user_id, -$points($d)))->values()->all(),
                'days_covered' => $covered->map(fn (KpiFlexDay $d): array => $day($d, $d->absent_user_id, $points($d)))->values()->all(),
            ];
        })->sortBy('name')->values()->all();
    }

    /**
     * Each store's latest LC Audit in the weeks. A pass gains, a score of 0 (a
     * serious failed answer) loses, any other fail does neither.
     *
     * @param  list<string>  $weeks
     * @return array<string, array<string, mixed>> by store number
     */
    private function lcAudits(array $weeks, ?string $store = null): array
    {
        if ($weeks === []) {
            return [];
        }

        return GoerReview::query()
            ->where('review_type', '!=', GoerReview::SELF_ASSESSMENT)
            ->when($store !== null, fn ($q) => $q->where('store_number', $store))
            ->where(function ($q) use ($weeks) {
                foreach ($weeks as $week) {
                    $q->orWhereBetween('review_date', [$week, $this->weekEnd($week)]);
                }
            })
            ->orderBy('review_date')->orderBy('report_number')
            ->get(['report_number', 'store_number', 'review_date', 'score', 'rating'])
            ->toBase()
            ->mapWithKeys(fn (GoerReview $r): array => [$r->store_number => [
                'store' => $r->store_number,
                'report_number' => $r->report_number,
                'date' => $r->review_date->toDateString(),
                'score' => $r->score,
                'rating' => $r->rating,
                'result' => match (true) {
                    $r->score <= 0.0 => 'loss',
                    str_starts_with($r->rating, 'FAIL') => 'none',
                    default => 'gain',
                },
            ]])
            ->all();
    }

    /**
     * What the audits of the stores someone ran are worth to them, in dollars.
     * Several audited stores are averaged, like their scores, so nobody gains or
     * loses more than their amount. `earned` is null while their amount is not set.
     *
     * @param  Collection<int, array<string, mixed>>  $audits
     * @return array{amount: ?float, earned: ?float, stores: list<array<string, mixed>>}
     */
    private function managerLcAudit(Collection $audits, ?float $amount): array
    {
        $share = $audits->avg(fn (array $a): int => ['gain' => 1, 'none' => 0, 'loss' => -1][$a['result']]) ?? 0;

        return [
            'amount' => $amount,
            'earned' => $share == 0 ? 0.0 : ($amount === null ? null : round($amount * $share, 2)),
            'stores' => $audits->values()->all(),
        ];
    }

    /** Whether any of the scores is on Data's labor estimate because Hiring could not be read. */
    private function laborUnavailable(array $stores): bool
    {
        return collect($stores)->pluck('weeks')->flatten(1)->contains('final_labor_unavailable', true);
    }

    /** The flex days that fall in the weeks. @param list<string> $weeks */
    private function flexDays(array $weeks): Collection
    {
        if ($weeks === []) {
            return collect();
        }

        return KpiFlexDay::query()
            ->where(function ($q) use ($weeks) {
                foreach ($weeks as $week) {
                    $q->orWhereBetween('date', [$week, $this->weekEnd($week)]);
                }
            })
            ->orderBy('date')
            ->get();
    }

    /** @return Collection<int, KpiPayment> by user id; someone left out of a later version keeps their last one */
    private function lastPayment(int $year, int $period): Collection
    {
        return KpiPayment::query()->where('year', $year)->where('period', $period)->orderBy('version')->get()->keyBy('user_id')->toBase();
    }

    private function storeOfMonth(int $year, int $period): ?string
    {
        return KpiStoreOfMonth::query()->where('year', $year)->where('period', $period)->value('store_id');
    }

    /** @param list<string> $weeks */
    private function describeWeeks(array $weeks): array
    {
        return array_map(fn (string $week): array => [
            'week_start' => $week,
            'week_end' => $this->weekEnd($week),
            'is_over' => $this->isOver($week),
        ], $weeks);
    }

    private function weekEnd(string $week): string
    {
        return CarbonImmutable::parse($week)->addDays(6)->toDateString();
    }

    private function isOver(string $week): bool
    {
        return $this->weekEnd($week) < CarbonImmutable::today()->toDateString();
    }
}
