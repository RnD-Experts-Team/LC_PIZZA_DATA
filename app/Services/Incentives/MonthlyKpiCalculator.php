<?php

namespace App\Services\Incentives;

use App\Models\Incentives\IncAssignment;
use App\Models\Incentives\IncCoverage;
use App\Models\Incentives\IncPerson;
use Carbon\CarbonImmutable;

/**
 * Monthly KPI per person (BACKEND_DESIGN.md section 8):
 *   1. first month → excluded
 *   2. each week: Senior = average of all stores; one store = its score;
 *      several = the store with most days; not assigned = week skipped
 *   3. average of those weeks
 *   4. − 15% × own average per day absent
 *   5. + 15% × absent person's average ÷ coverers of that day, per coverage
 *   6. + store of the month bonus (Store Manager 50, Doubler 25)
 *   7. final % = 3 − 4 + 5 + 6 (no cap)
 *   8. LC audit $ (separate): ≥ 80% → +amount, exactly 0% → −amount, else 0;
 *      a Doubler gets amount ÷ number of stores, per store.
 * Weekly scores are the official ones: published snapshot + disputes.
 */
class MonthlyKpiCalculator
{
    private array $officialCache = [];

    public function __construct(
        private readonly WeeklyScoreCalculator $weekly,
        private readonly MonthService $months,
        private readonly StoreDirectory $stores,
        private readonly EnteredValueService $values,
    ) {
    }

    public function compute(string $month): array
    {
        $row = $this->months->row($month);
        $weeks = $row->weeks ?? [];
        $monthStart = MonthService::parseMonth($month);
        $cfg = config('incentives.kpi');

        $people = IncPerson::query()->where('active', true)->orderBy('user_id')->get();
        $coverages = $this->coverages($weeks);

        // Pass 1: weekly averages (coverage needs the absent person's average).
        $base = [];
        foreach ($people as $person) {
            $base[$person->user_id] = $this->average($person, $weeks);
        }

        $sotmCandidates = $this->months->storeOfMonthCandidates($row);
        $sotmPeople = $row->store_of_month_people ?? $sotmCandidates;
        $lc = $this->values->currentForStores($this->values->keyId('lc_audit'), $monthStart->toDateString());

        $out = [];
        foreach ($people as $person) {
            $uid = (int) $person->user_id;
            [$average, $weekLines] = $base[$uid];
            $excluded = null;

            if ($person->start_date && CarbonImmutable::parse($person->start_date)->greaterThanOrEqualTo($monthStart)) {
                $excluded = 'First month';
            } elseif ($average === null) {
                $excluded = 'Not assigned in any week of the month';
            }

            // 4. absence: distinct days this person was covered for
            $absentDays = $coverages->where('absent_user_id', $uid)->pluck('date')->unique()->values();
            $absence = $average === null ? 0.0 : $absentDays->count() * $cfg['absence_percent'] / 100 * $average;

            // 5. coverage: each coverage this person did
            $coverageLines = [];
            $coverage = 0.0;
            foreach ($coverages->where('covered_by_user_id', $uid) as $c) {
                $absentAvg = $base[(int) $c->absent_user_id][0] ?? null;
                $sharers = $coverages->where('absent_user_id', $c->absent_user_id)->where('date', $c->date)->count();
                $amount = $absentAvg === null ? 0.0 : $cfg['coverage_percent'] / 100 * $absentAvg / max(1, $sharers);
                $coverage += $amount;
                $coverageLines[] = ['date' => $c->date, 'absent_user_id' => (int) $c->absent_user_id, 'absent_average' => $absentAvg, 'shared_with' => $sharers, 'amount' => round($amount, 2)];
            }

            // 6. store of the month
            $sotm = in_array($uid, array_map('intval', $sotmPeople), true)
                ? (float) ($cfg['store_of_month_bonus'][$person->position] ?? 0)
                : 0.0;

            // 8. LC audit
            [$lcAmount, $lcLines] = $this->lcAudit($person, $weeks, $lc, $cfg['lc_audit']);

            $final = $excluded ? null : round($average - $absence + $coverage + $sotm, 2);

            $out[] = [
                'user_id' => $uid,
                'name' => $person->name,
                'position' => $person->position,
                'shift' => $person->shift,
                'average' => $average === null ? null : round($average, 2),
                'absence' => round($absence, 2),
                'coverage' => round($coverage, 2),
                'store_of_month' => $sotm,
                'final_percent' => $final,
                'lc_amount' => $excluded ? 0.0 : round($lcAmount, 2),
                'excluded_reason' => $excluded,
                'lines' => [
                    'weeks' => $weekLines,
                    'absent_days' => $absentDays->all(),
                    'coverages' => $coverageLines,
                    'lc' => $lcLines,
                ],
            ];
        }

        return [
            'month' => $month,
            'status' => $row->status,
            'weeks' => $weeks,
            'blockers' => $this->months->blockers($month),
            'people' => $out,
        ];
    }

    /** @return array{0: ?float, 1: array} */
    private function average(IncPerson $person, array $weeks): array
    {
        $lines = [];
        $scores = [];
        foreach ($weeks as $w) {
            $week = Week::parse($w);
            $rows = IncAssignment::query()->where(['user_id' => $person->user_id, 'week_start' => $w])->orderByDesc('days')->orderBy('store_id')->get();

            if ($rows->isEmpty()) {
                $lines[] = ['week_start' => $w, 'store_id' => null, 'score' => null, 'how' => 'not assigned, week skipped'];
                continue;
            }

            if ($person->position === 'Senior' || $rows->contains('store_id', 'ALL')) {
                $all = array_filter(array_map(fn ($s) => $this->official($s, $week), $this->stores->forWeek($week)), fn ($v) => $v !== null);
                $score = $all === [] ? null : array_sum($all) / count($all);
                $lines[] = ['week_start' => $w, 'store_id' => 'ALL', 'score' => $score === null ? null : round($score, 2), 'how' => 'average of ' . count($all) . ' stores'];
            } else {
                $main = $rows->first();
                $score = $this->official($main->store_id, $week);
                $how = $rows->count() > 1 ? "most days ({$main->days}) of {$rows->count()} stores" : 'one store';
                $lines[] = ['week_start' => $w, 'store_id' => $main->store_id, 'score' => $score, 'how' => $score === null ? 'store not published' : $how];
            }

            if ($score !== null) {
                $scores[] = $score;
            }
        }

        return [$scores === [] ? null : array_sum($scores) / count($scores), $lines];
    }

    private function official(string $storeId, Week $week): ?float
    {
        $key = $storeId . '|' . $week->key();
        if (!array_key_exists($key, $this->officialCache)) {
            $this->officialCache[$key] = $this->weekly->official($storeId, $week)['score'] ?? null;
        }

        return $this->officialCache[$key];
    }

    private function coverages(array $weeks)
    {
        if ($weeks === []) {
            return collect();
        }
        sort($weeks);
        $from = $weeks[0];
        $to = Week::parse(end($weeks))->end()->toDateString();

        return IncCoverage::query()->whereNull('deleted_at')->whereBetween('date', [$from, $to])->get()
            ->map(function ($c) {
                $c->date = substr((string) $c->getRawOriginal('date'), 0, 10);

                return $c;
            });
    }

    /** @return array{0: float, 1: array} */
    private function lcAudit(IncPerson $person, array $weeks, array $lc, array $cfg): array
    {
        $amount = (float) ($cfg['amount_by_shift'][$person->shift] ?? 0);
        if ($amount == 0.0 || $person->position === 'Senior') {
            return [0.0, []];
        }

        $days = IncAssignment::query()->where('user_id', $person->user_id)->whereIn('week_start', $weeks)
            ->where('store_id', '!=', 'ALL')->get()->groupBy('store_id')->map->sum('days')->sortDesc();
        if ($days->isEmpty()) {
            return [0.0, []];
        }

        $stores = $person->position === 'Doubler' ? $days->keys()->all() : [$days->keys()->first()];
        $share = $amount / count($stores);

        $total = 0.0;
        $lines = [];
        foreach ($stores as $s) {
            $pct = $lc[$s] ?? null;
            $value = $pct === null ? 0.0 : ($pct >= $cfg['pass_at'] ? $share : ($pct == 0.0 ? -$share : 0.0));
            $total += $value;
            $lines[] = ['store_id' => $s, 'percent' => $pct, 'amount' => round($value, 2)];
        }

        return [$total, $lines];
    }
}
