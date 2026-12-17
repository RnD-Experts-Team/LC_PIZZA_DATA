<?php

namespace App\Services\Incentives;

use App\Models\Incentives\IncAssignment;
use App\Models\Incentives\IncKpiCorrection;
use App\Models\Incentives\IncKpiResult;
use App\Models\Incentives\IncMonth;
use App\Models\Incentives\IncWeek;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The month: its weeks, LC audit, store of the month, lock, finalize, corrections. */
class MonthService
{
    public function __construct(
        private readonly EnteredValueService $values,
        private readonly StoreDirectory $stores,
        private readonly AuditLogger $audit,
        private readonly IncentiveEvents $events,
    ) {
    }

    public static function parseMonth(string $month): CarbonImmutable
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw ValidationException::withMessages(['month' => "Month must look like 2026-11 (got '{$month}')."]);
        }

        return CarbonImmutable::createFromFormat('!Y-m', $month);
    }

    public function row(string $month): IncMonth
    {
        self::parseMonth($month);

        return IncMonth::query()->firstOrCreate(['month' => $month], ['status' => 'open']);
    }

    /** The month whose weeks include this week, if any. */
    public function forWeek(Week $week): ?IncMonth
    {
        return IncMonth::query()->get()->first(fn (IncMonth $m) => in_array($week->key(), $m->weeks ?? [], true));
    }

    /** Tuesdays with at least 4 of their 7 days inside the month. @return string[] */
    public function suggestedWeeks(string $month): array
    {
        $start = self::parseMonth($month);
        $end = $start->endOfMonth();
        $weeks = [];
        for ($t = $start->subDays(6)->next(CarbonInterface::TUESDAY); $t <= $end; $t = $t->addWeek()) {
            $inside = 0;
            for ($i = 0; $i < 7; $i++) {
                $inside += $t->addDays($i)->month === $start->month ? 1 : 0;
            }
            if ($inside >= 4) {
                $weeks[] = $t->toDateString();
            }
        }

        return $weeks;
    }

    public function setup(string $month): array
    {
        $row = $this->row($month);
        $weeks = $row->weeks ?? [];
        $lcKey = $this->values->keyId('lc_audit');
        $lc = $this->values->currentForStores($lcKey, self::parseMonth($month)->toDateString());

        return [
            'month' => $month,
            'status' => $row->status,
            'suggested_weeks' => $this->suggestedWeeks($month),
            'weeks' => array_map(fn ($w) => [
                'week_start' => $w,
                'status' => IncWeek::query()->where('week_start', $w)->value('status') ?? 'draft',
            ], $weeks),
            'lc_audit' => collect($this->stores->all())->map(fn ($s) => ['store_id' => $s, 'percent' => $lc[$s] ?? null])->values(),
            'store_of_month' => $row->store_of_month,
            'store_of_month_people' => $row->store_of_month_people,
            'locked_at' => $row->locked_at?->toIso8601String(),
            'finalized_at' => $row->finalized_at?->toIso8601String(),
        ];
    }

    /** @param string[] $weeks */
    public function setWeeks(string $month, array $weeks): array
    {
        $row = $this->row($month);
        $this->assertNotFinalized($row);
        if (!in_array(count($weeks), [4, 5], true)) {
            throw ValidationException::withMessages(['weeks' => 'A month has 4 or 5 weeks.']);
        }
        $keys = array_map(fn ($w) => Week::parse($w, 'weeks')->key(), $weeks);
        sort($keys);
        foreach (IncMonth::query()->where('month', '!=', $month)->get() as $other) {
            if ($clash = array_intersect($keys, $other->weeks ?? [])) {
                throw ValidationException::withMessages(['weeks' => 'Week ' . implode(', ', $clash) . " already belongs to {$other->month}."]);
            }
        }

        $before = $row->weeks;
        $row->update(['weeks' => array_values(array_unique($keys))]);
        $this->audit->log('month', $month, 'weeks', $before, $row->weeks);
        $this->publishMonth($row);

        return $this->setup($month);
    }

    /** @param array<int, array{store_id: string, percent: float}> $rows */
    public function saveLcAudit(string $month, array $rows): array
    {
        $row = $this->row($month);
        $this->assertNotFinalized($row);
        $key = $this->values->keyId('lc_audit');
        $date = self::parseMonth($month)->toDateString();

        DB::transaction(function () use ($rows, $key, $date) {
            foreach ($rows as $r) {
                if (!$this->stores->exists($r['store_id'])) {
                    throw ValidationException::withMessages(['rows' => "Store {$r['store_id']} does not exist."]);
                }
                $this->values->save($key, $r['store_id'], $date, (float) $r['percent'], 'LC audit', Auth::id());
            }
        });

        return $this->setup($month);
    }

    public function pickStoreOfMonth(string $month, string $storeId): array
    {
        $row = $this->row($month);
        $this->assertNotFinalized($row);
        if (!$this->stores->exists($storeId)) {
            throw ValidationException::withMessages(['store_id' => "Store {$storeId} does not exist."]);
        }
        $before = $row->store_of_month;
        $row->update(['store_of_month' => $storeId, 'store_of_month_by' => Auth::id(), 'store_of_month_at' => now(), 'store_of_month_people' => null]);
        $this->audit->log('month', $month, 'store_of_month', $before, $storeId);

        return $this->setup($month);
    }

    /** @param int[]|null $userIds null = everyone assigned to the store that month */
    public function storeOfMonthPeople(string $month, ?array $userIds, string $reason): array
    {
        $row = $this->row($month);
        $this->assertNotFinalized($row);
        if (!$row->store_of_month) {
            throw ValidationException::withMessages(['store_of_month' => 'Management has not picked the store of the month yet.']);
        }
        $before = $row->store_of_month_people;
        $row->update(['store_of_month_people' => $userIds === null ? null : array_values(array_map('intval', $userIds))]);
        $this->audit->log('month', $month, 'store_of_month_people', $before, $row->store_of_month_people, $reason);

        return $this->setup($month);
    }

    /** People assigned to the store of the month in any of the month's weeks. @return int[] */
    public function storeOfMonthCandidates(IncMonth $row): array
    {
        if (!$row->store_of_month) {
            return [];
        }

        return IncAssignment::query()->whereIn('week_start', $row->weeks ?? [])
            ->where('store_id', $row->store_of_month)->distinct()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    public function lock(string $month): array
    {
        $row = $this->row($month);
        if ($row->status !== 'open') {
            throw ValidationException::withMessages(['month' => "Month is already {$row->status}."]);
        }
        $row->update(['status' => 'locked', 'locked_by' => Auth::id(), 'locked_at' => now()]);
        $this->audit->log('month', $month, 'status', 'open', 'locked');
        $this->publishMonth($row);

        return $this->setup($month);
    }

    /** What still blocks finalizing. @return string[] */
    public function blockers(string $month): array
    {
        $row = $this->row($month);
        $weeks = $row->weeks ?? [];
        $out = [];
        if (!in_array(count($weeks), [4, 5], true)) {
            $out[] = 'Choose the 4 or 5 weeks of the month.';
        }
        foreach ($weeks as $w) {
            if (IncWeek::query()->where('week_start', $w)->value('status') !== 'published') {
                $out[] = "Week {$w} is not published.";
            }
            if (IncAssignment::query()->where('week_start', $w)->doesntExist()) {
                $out[] = "Nobody is assigned in week {$w}.";
            }
        }
        if ($row->status === 'open') {
            $out[] = 'The month is not locked yet.';
        }
        $lc = $this->values->currentForStores($this->values->keyId('lc_audit'), self::parseMonth($month)->toDateString());
        $storesInMonth = IncAssignment::query()->whereIn('week_start', $weeks)->where('store_id', '!=', 'ALL')->distinct()->pluck('store_id');
        $noLc = $storesInMonth->reject(fn ($s) => array_key_exists($s, $lc))->values();
        if ($noLc->isNotEmpty()) {
            $out[] = 'LC audit missing for: ' . $noLc->implode(', ') . '.';
        }
        if (!$row->store_of_month) {
            $out[] = 'Management has not picked the store of the month.';
        }
        $pending = app(PendingPeopleService::class)->inWeeks($weeks);
        if ($pending !== []) {
            $out[] = 'Worked this month without a dashboard account (link or remove them): ' . implode(', ', $pending) . '.';
        }

        return $out;
    }

    public function finalize(string $month, MonthlyKpiCalculator $kpi): array
    {
        $row = $this->row($month);
        if ($row->status === 'finalized') {
            throw ValidationException::withMessages(['month' => 'Month is already finalized.']);
        }
        if ($blockers = $this->blockers($month)) {
            throw ValidationException::withMessages(['month' => $blockers]);
        }

        $results = $kpi->compute($month);

        DB::transaction(function () use ($row, $month, $results) {
            IncKpiResult::query()->where('month', $month)->delete();
            foreach ($results['people'] as $p) {
                IncKpiResult::create([
                    'month' => $month,
                    'user_id' => $p['user_id'],
                    'average' => $p['average'],
                    'absence' => $p['absence'],
                    'coverage' => $p['coverage'],
                    'store_of_month' => $p['store_of_month'],
                    'final_percent' => $p['final_percent'],
                    'lc_amount' => $p['lc_amount'],
                    'excluded_reason' => $p['excluded_reason'],
                    'lines' => $p['lines'],
                ]);
            }
            $row->update(['status' => 'finalized', 'finalized_by' => Auth::id(), 'finalized_at' => now()]);
            $this->audit->log('month', $month, 'status', 'locked', 'finalized');
            $this->publishMonth($row);
        });

        return $this->results($month);
    }

    public function results(string $month): array
    {
        return [
            'month' => $month,
            'status' => $this->row($month)->status,
            'people' => IncKpiResult::query()->where('month', $month)->with('corrections')->orderBy('user_id')->get(),
        ];
    }

    public function requestCorrection(IncKpiResult $result, string $field, float $value, string $reason): IncKpiCorrection
    {
        return IncKpiCorrection::create([
            'kpi_result_id' => $result->id,
            'field' => $field,
            'old_value' => $result->{$field},
            'new_value' => $value,
            'reason' => $reason,
            'requested_by' => Auth::id(),
        ]);
    }

    public function approveCorrection(IncKpiCorrection $c): IncKpiCorrection
    {
        if ($c->approved_at) {
            throw ValidationException::withMessages(['correction' => 'Already approved.']);
        }
        if ($c->requested_by !== null && $c->requested_by === Auth::id()) {
            throw ValidationException::withMessages(['correction' => 'The person who asked for a correction cannot approve it.']);
        }

        DB::transaction(function () use ($c) {
            $result = IncKpiResult::query()->findOrFail($c->kpi_result_id);
            $result->update([$c->field => $c->new_value]);
            $c->update(['approved_by' => Auth::id(), 'approved_at' => now()]);
            $this->audit->log('kpi', $result->id, $c->field, $c->old_value, $c->new_value, $c->reason);
        });

        return $c->fresh();
    }

    private function publishMonth(IncMonth $row): void
    {
        $this->events->publish('data.v1.incentive.month.updated', [
            'month' => $row->month,
            'status' => $row->status,
            'weeks' => $row->weeks ?? [],
        ]);
    }

    private function assertNotFinalized(IncMonth $row): void
    {
        if ($row->status === 'finalized') {
            throw ValidationException::withMessages(['month' => 'This month is finalized; ask for a correction instead.']);
        }
    }
}
