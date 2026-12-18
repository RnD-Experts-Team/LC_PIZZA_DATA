<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Models\Employee;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskReportType;
use App\Models\PerfectDay\TaskStepResult;
use App\Models\PerfectDay\TaskTemplate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Store-scoped employee report for the business week containing a given
 * date, plus trailing-week debrief trend.
 *
 * LC Pizza's local database only holds an employee roster snapshot
 * (name/active/store, synced from the HR system) and the Perfect Day
 * "Employee note" reports (the former debriefs) — no pay/hours/status-history
 * data lives here — so unlike a full labor report, everything below is built
 * from the roster + those notes. The JSON keeps the old "debrief" names.
 */
class EmployeeReportService
{
    private const DEFAULT_TREND_WEEKS = 6;

    private const MAX_TREND_WEEKS = 12;

    private const UNTYPED_SLUG = 'untyped';

    private const UNTYPED_LABEL = 'Untyped (no type specified)';

    private const NOTE_TEMPLATE_SLUG = 'report-employee-note';

    public function getEmployeeReport(string $storeId, string $date, ?int $trendWeeks = null): array
    {
        $day = CarbonImmutable::parse($date)->startOfDay();
        [$weekStart, $weekEnd] = $this->isoBusinessWeek($day);

        $trendWeeks = max(1, min(self::MAX_TREND_WEEKS, $trendWeeks ?? self::DEFAULT_TREND_WEEKS));

        $templateId = $this->noteTemplateId();
        $types = $this->loadTypes($templateId);

        // One load covers the week and the whole trailing trend.
        $trendStart = $this->isoBusinessWeek($day->subWeeks($trendWeeks - 1))[0];
        $notes = $this->loadNotes($templateId, [$storeId], $trendStart, $weekEnd);

        $headcount = $this->buildHeadcount($storeId);
        $weekDebriefs = $this->inRange($notes, $weekStart, $weekEnd);
        $debriefs = $this->buildDebriefSummary($weekDebriefs, $types);
        $trend = $this->buildTrend($notes, $day, $trendWeeks, $types);
        $employees = $this->buildRoster($storeId, $weekDebriefs, $types);
        $summary = $this->buildSummary($headcount, $debriefs, $trend);

        return [
            'store' => $storeId,
            'date' => $day->toDateString(),
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekEnd->toDateString(),
            'summary' => $summary,
            'headcount' => $headcount,
            'debrief_types' => $types->all(),
            'debriefs' => $debriefs,
            'trend' => $trend,
            'employees' => $employees,
        ];
    }

    /**
     * The same report for many stores over any range (Business Reports): the
     * debriefs in the range, counted per type, per business week (one entry
     * per Tue-Mon week overlapping the range), per store and per employee.
     * Loads the range's debriefs once; nothing is queried per store or week.
     */
    public function getMultiStoreReport(array $stores, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $templateId = $this->noteTemplateId();
        $types = $this->loadTypes($templateId);
        $debriefs = $this->loadNotes($templateId, $stores, $start, $end);

        $roster = Employee::query()
            ->whereIn('store_id', $stores)
            ->orWhereIn('id', $debriefs->pluck('employee_id')->filter()->unique())
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get(['id', 'first_name', 'middle_name', 'last_name', 'store_id', 'active']);

        $weeks = [];
        for ($w = $start->startOfWeek(CarbonInterface::TUESDAY); $w->lte($end); $w = $w->addWeek()) {
            $weekDebriefs = $debriefs->filter(fn (object $d) => $d->date->betweenIncluded($w, $w->addDays(6)));
            $weeks[] = [
                'week_start' => $w->toDateString(),
                'week_end' => $w->addDays(6)->toDateString(),
                'total_count' => $weekDebriefs->count(),
                'by_type' => $this->countsByType($weekDebriefs, $types),
            ];
        }

        $debriefsByStore = $debriefs->groupBy('store_id');
        $debriefsByEmployee = $debriefs->groupBy('employee_id');
        $summary = $this->buildDebriefSummary($debriefs, $types);
        $topType = collect($summary['by_type'])->firstWhere('count', '>', 0);

        return [
            'debrief_types' => $types->all(),
            'summary' => [
                'active_employees' => $roster->whereIn('store_id', $stores)->where('active', true)->count(),
                'inactive_employees' => $roster->whereIn('store_id', $stores)->where('active', false)->count(),
                'total_debriefs' => $debriefs->count(),
                'most_common_type' => $topType['type'] ?? null,
                'avg_weekly_debriefs' => $weeks === [] ? null : round(collect($weeks)->avg('total_count'), 2),
            ],
            'by_type' => $summary['by_type'],
            'weeks' => $weeks,
            'by_store' => collect($stores)->mapWithKeys(fn (string $store) => [$store => [
                'active_employees' => $roster->where('store_id', $store)->where('active', true)->count(),
                'total_count' => $debriefsByStore->get($store, collect())->count(),
                'by_type' => $this->countsByType($debriefsByStore->get($store, collect()), $types),
            ]])->all(),
            'events' => collect($summary['events'])
                ->map(fn (array $e, int $i) => $e + ['store' => (string) $debriefs[$i]->store_id])
                ->all(),
            'employees' => $roster->map(function (Employee $employee) use ($debriefsByEmployee, $types) {
                $own = $debriefsByEmployee->get($employee->id, collect());

                return [
                    'employee_id' => $employee->id,
                    'name' => $this->fullName($employee),
                    'store' => (string) $employee->store_id,
                    'active' => $employee->active,
                    'debriefs' => [
                        'total_count' => $own->count(),
                        'by_type' => $this->countsByType($own, $types),
                    ],
                ];
            })->values()->all(),
        ];
    }

    // -------------------------------------------------------------------------
    // Headcount (roster snapshot only — no status history available locally)
    // -------------------------------------------------------------------------

    private function buildHeadcount(string $storeId): array
    {
        $employees = Employee::query()->where('store_id', $storeId)->get(['id', 'active']);

        return [
            'active' => $employees->where('active', true)->count(),
            'inactive' => $employees->where('active', false)->count(),
            'total' => $employees->count(),
        ];
    }

    // -------------------------------------------------------------------------
    // Debriefs — this week
    // -------------------------------------------------------------------------

    private function noteTemplateId(): ?int
    {
        return TaskTemplate::query()->withTrashed()->where('slug', self::NOTE_TEMPLATE_SLUG)->value('id');
    }

    /**
     * The template's report types by label, active or not, as {id, slug, label}
     * with the slug the old debrief types had ("Call off" -> "call_off").
     *
     * @return Collection<int, array{id: int, slug: string, label: string}>
     */
    private function loadTypes(?int $templateId): Collection
    {
        return TaskReportType::query()
            ->where('template_id', $templateId)
            ->orderBy('label')
            ->get(['id', 'label'])
            ->map(fn (TaskReportType $type) => $this->typeShape($type))
            ->values();
    }

    private function typeShape(TaskReportType $type): array
    {
        return ['id' => $type->id, 'slug' => Str::slug($type->label, '_'), 'label' => $type->label];
    }

    /**
     * The Employee notes of the stores over the range (cancelled and rejected
     * left out), newest first, as plain objects with the old debrief fields:
     * id, store_id, employee_id, type_id, date, note, plus the loaded
     * employee, type ({id, slug, label} or null) and author (name or null).
     * Four queries however many notes there are.
     *
     * @param  array<int, string>  $stores
     * @return Collection<int, object>
     */
    private function loadNotes(?int $templateId, array $stores, CarbonImmutable $start, CarbonImmutable $end): Collection
    {
        $instances = TaskInstance::query()
            ->where('template_id', $templateId)
            ->whereIn('store_id', $stores)
            ->whereBetween('business_date', [$start->toDateString(), $end->toDateString()])
            ->whereNotIn('status', ['cancelled', 'rejected'])
            ->with(['reportType', 'createdBy'])
            ->orderByDesc('business_date')
            ->orderByDesc('id')
            ->get();

        $noteTexts = TaskStepResult::query()
            ->whereIn('instance_id', $instances->modelKeys())
            ->where('is_mistaken', false)
            ->whereNull('superseded_at')
            ->whereHas('step', fn ($step) => $step->where('slug', 'note'))
            ->orderBy('id')
            ->pluck('value_text', 'instance_id');

        $employees = Employee::query()
            ->whereIn('id', $instances->pluck('subject_employee_id')->filter()->unique())
            ->get(['id', 'first_name', 'middle_name', 'last_name', 'store_id', 'active'])
            ->keyBy('id');

        return $instances->map(fn (TaskInstance $i) => (object) [
            'id' => $i->id,
            'store_id' => $i->store_id,
            'employee_id' => $i->subject_employee_id,
            'employee' => $employees->get($i->subject_employee_id),
            'type_id' => $i->report_type_id,
            'type' => $i->reportType ? $this->typeShape($i->reportType) : null,
            'date' => $i->business_date,
            'note' => $noteTexts->get($i->id) ?? $i->note,
            'author' => $i->createdBy?->name,
        ]);
    }

    private function inRange(Collection $notes, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return $notes->filter(fn (object $n) => $n->date->betweenIncluded($from, $to))->values();
    }

    /**
     * Store-wide count per debrief type for the week. Every known type is
     * listed explicitly (0 if it wasn't used this week), plus an explicit
     * "untyped" bucket for debriefs with no type set.
     */
    private function buildDebriefSummary(Collection $weekDebriefs, Collection $types): array
    {
        $byType = $this->countsByType($weekDebriefs, $types);

        return [
            'total_count' => $weekDebriefs->count(),
            'by_type' => $byType,
            'events' => $weekDebriefs->map(fn (object $d) => [
                'debrief_id' => $d->id,
                'employee_id' => $d->employee_id,
                'employee_name' => $d->employee !== null ? $this->fullName($d->employee) : null,
                'type' => $d->type,
                'date' => $d->date->toDateString(),
                'note' => $d->note,
                'author' => $d->author,
            ])->values()->all(),
        ];
    }

    /**
     * Explicit per-type counts (catalog types + an "untyped" bucket) over an
     * already-loaded collection of debriefs, sorted by count descending.
     *
     * @return array<int, array{type: array{id: ?int, slug: string, label: string}, count: int}>
     */
    private function countsByType(Collection $debriefs, Collection $types): array
    {
        $byTypeId = $debriefs->groupBy('type_id');

        $rows = $types->map(fn (array $type) => [
            'type' => $type,
            'count' => $byTypeId->get($type['id'], collect())->count(),
        ]);

        $rows->push([
            'type' => ['id' => null, 'slug' => self::UNTYPED_SLUG, 'label' => self::UNTYPED_LABEL],
            'count' => $byTypeId->get(null, collect())->count(),
        ]);

        return $rows->sortByDesc('count')->values()->all();
    }

    // -------------------------------------------------------------------------
    // Trend (trailing weeks)
    // -------------------------------------------------------------------------

    private function buildTrend(Collection $notes, CarbonImmutable $day, int $trendWeeks, Collection $types): array
    {
        $entries = collect();

        for ($i = $trendWeeks - 1; $i >= 0; $i--) {
            [$weekStart, $weekEnd] = $this->isoBusinessWeek($day->subWeeks($i));
            $entries->push($this->buildTrendWeek($notes, $weekStart, $weekEnd, $types));
        }

        $averages = $this->averageTrendEntries($entries, $types);

        return [
            'weeks' => $entries->all(),
            'averages' => $averages,
        ];
    }

    private function buildTrendWeek(Collection $notes, CarbonImmutable $weekStart, CarbonImmutable $weekEnd, Collection $types): array
    {
        $debriefs = $this->inRange($notes, $weekStart, $weekEnd);

        return [
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekEnd->toDateString(),
            'total_count' => $debriefs->count(),
            'by_type' => $this->countsByType($debriefs, $types),
        ];
    }

    private function averageTrendEntries(Collection $entries, Collection $types): array
    {
        $totalAvg = round($entries->avg('total_count'), 2);

        $byTypeAvg = $types->map(function (array $type) use ($entries) {
            $counts = $entries->map(function (array $week) use ($type) {
                $row = collect($week['by_type'])->firstWhere('type.id', $type['id']);

                return $row['count'] ?? 0;
            });

            return [
                'type' => $type,
                'average_count' => round($counts->avg(), 2),
            ];
        })->values()->all();

        return [
            'total_count' => $totalAvg,
            'by_type' => $byTypeAvg,
        ];
    }

    // -------------------------------------------------------------------------
    // Roster — every employee at the store, with their debrief type counts
    // for the requested week made explicit.
    // -------------------------------------------------------------------------

    private function buildRoster(string $storeId, Collection $weekDebriefs, Collection $types): array
    {
        $debriefEmployeeIds = $weekDebriefs->pluck('employee_id')->filter()->unique();

        $employees = Employee::query()
            ->where('store_id', $storeId)
            ->orWhereIn('id', $debriefEmployeeIds)
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get(['id', 'first_name', 'middle_name', 'last_name', 'store_id', 'active']);

        $debriefsByEmployee = $weekDebriefs->groupBy('employee_id');

        return $employees->map(function (Employee $employee) use ($debriefsByEmployee, $types) {
            $ownDebriefs = $debriefsByEmployee->get($employee->id, collect());

            return [
                'employee_id' => $employee->id,
                'name' => $this->fullName($employee),
                'active' => $employee->active,
                'debriefs_this_week' => [
                    'total_count' => $ownDebriefs->count(),
                    'by_type' => $this->countsByType($ownDebriefs, $types),
                ],
            ];
        })->values()->all();
    }

    // -------------------------------------------------------------------------
    // Summary
    // -------------------------------------------------------------------------

    private function buildSummary(array $headcount, array $debriefs, array $trend): array
    {
        $topType = collect($debriefs['by_type'])->firstWhere('count', '>', 0);

        return [
            'active_employees' => $headcount['active'],
            'total_debriefs_this_week' => $debriefs['total_count'],
            'most_common_type_this_week' => $topType['type'] ?? null,
            'avg_weekly_debriefs_trailing' => $trend['averages']['total_count'] ?? null,
        ];
    }

    // -------------------------------------------------------------------------
    // Small utilities
    // -------------------------------------------------------------------------

    private function isoBusinessWeek(CarbonImmutable $date): array
    {
        $start = $date->startOfWeek(CarbonInterface::TUESDAY);

        return [$start, $start->addDays(6)];
    }

    private function fullName(Employee $employee): string
    {
        return trim(implode(' ', array_filter([
            $employee->first_name,
            $employee->middle_name,
            $employee->last_name,
        ])));
    }
}
