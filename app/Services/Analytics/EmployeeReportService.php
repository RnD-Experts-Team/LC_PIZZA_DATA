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
use Illuminate\Support\Arr;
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

    private const RATING_TEMPLATE_SLUG = 'shift-rating';

    /** A rating at or under this is low. */
    private const LOW_RATING = 2;

    private const LOWEST_EMPLOYEES = 5;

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
        $ratings = $this->loadRatings([$storeId], $trendStart, $weekEnd);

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
            'ratings' => $this->buildRatings($ratings, $weekDebriefs, $weekStart, $weekEnd, $day, $trendWeeks),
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
        $ratings = $this->loadRatings($stores, $start, $end);
        $ratingsByStore = $ratings->groupBy('store_id');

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
            // All the stores asked together, each store's numbers in by_store (without a trend of its own).
            'ratings' => $this->multiStoreRatings($ratings, $start, $end) + [
                'by_store' => collect($stores)->mapWithKeys(fn (string $store) => [
                    $store => array_diff_key($this->multiStoreRatings($ratingsByStore->get($store, collect()), $start, $end), ['trend' => true]),
                ])->all(),
            ],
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
     * left out; no range = all of them; one employee when given), newest
     * first, as plain objects with the old debrief fields: id, store_id,
     * employee_id, type_id, date, note, plus the loaded employee, type
     * ({id, slug, label} or null), author (name or null) and at (when it was
     * filed). Four queries however many notes there are.
     *
     * @param  array<int, string>  $stores
     * @return Collection<int, object>
     */
    private function loadNotes(?int $templateId, array $stores, ?CarbonImmutable $start, ?CarbonImmutable $end, ?int $employeeId = null): Collection
    {
        $instances = TaskInstance::query()
            ->where('template_id', $templateId)
            ->whereIn('store_id', $stores)
            ->when($start !== null, fn ($q) => $q->where('business_date', '>=', $start->toDateString()))
            ->when($end !== null, fn ($q) => $q->where('business_date', '<=', $end->toDateString()))
            ->when($employeeId !== null, fn ($q) => $q->where('subject_employee_id', $employeeId))
            ->whereNotIn('status', ['cancelled', 'rejected'])
            ->with(['reportType', 'createdBy'])
            ->orderByDesc('business_date')
            ->orderByDesc('id')
            ->get();

        $noteTexts = $this->currentAnswers($instances, 'note')->pluck('value_text', 'instance_id');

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
            'at' => $this->iso($i->completed_at ?? $i->created_at),
        ]);
    }

    /**
     * The current answer (not a replaced or mistaken one) of the step with the
     * slug, one per instance, keyed by instance id.
     *
     * @return Collection<int, TaskStepResult>
     */
    private function currentAnswers(Collection $instances, string $stepSlug): Collection
    {
        return TaskStepResult::query()
            ->whereIn('instance_id', $instances->modelKeys())
            ->where('is_mistaken', false)
            ->whereNull('superseded_at')
            ->whereHas('step', fn ($step) => $step->where('slug', $stepSlug))
            ->orderBy('id')
            ->get(['id', 'instance_id', 'value_text', 'value_number'])
            ->keyBy('instance_id');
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
    // Shift ratings ("Rate the shift" tasks) and the notes beside them
    // -------------------------------------------------------------------------

    /**
     * One employee's ratings and Employee notes at a store over an optional
     * range: the average and count of the ratings, and every item newest first.
     */
    public function getEmployeeRatings(string $storeId, int $employeeId, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $ratings = $this->loadRatings([$storeId], $from, $to, $employeeId);
        $notes = $this->loadNotes($this->noteTemplateId(), [$storeId], $from, $to, $employeeId);

        return [
            'average' => $this->ratingStats($ratings)['average'],
            'count' => $ratings->count(),
            'items' => $this->feed($ratings, $notes)
                ->map(fn (array $row) => Arr::only($row, ['at', 'rating', 'note', 'kind', 'by', 'task_id']))
                ->all(),
        ];
    }

    /**
     * The done "Rate the shift" tasks of the stores over the range (no range =
     * all of them; one employee when given), newest first, as plain objects:
     * id, store_id, employee_id, name, rating (1..5), note, by (who rated),
     * date (business date) and at (when it was rated, ISO). Five queries
     * however many ratings there are.
     *
     * @param  array<int, string>  $stores
     * @return Collection<int, object>
     */
    private function loadRatings(array $stores, ?CarbonImmutable $start, ?CarbonImmutable $end, ?int $employeeId = null): Collection
    {
        $templateId = TaskTemplate::query()->withTrashed()->where('slug', self::RATING_TEMPLATE_SLUG)->value('id');

        $instances = TaskInstance::query()
            ->where('template_id', $templateId)
            ->whereIn('store_id', $stores)
            ->where('status', 'done')
            ->when($start !== null, fn ($q) => $q->where('business_date', '>=', $start->toDateString()))
            ->when($end !== null, fn ($q) => $q->where('business_date', '<=', $end->toDateString()))
            ->when($employeeId !== null, fn ($q) => $q->where('subject_employee_id', $employeeId))
            ->with('completedBy')
            ->get();

        $values = $this->currentAnswers($instances, 'rating');
        $texts = $this->currentAnswers($instances, 'note');

        $employees = Employee::query()
            ->whereIn('id', $instances->pluck('subject_employee_id')->filter()->unique())
            ->get(['id', 'first_name', 'middle_name', 'last_name', 'store_id', 'active'])
            ->keyBy('id');

        return $instances
            ->filter(fn (TaskInstance $i) => $values->get($i->id)?->value_number !== null)
            ->map(fn (TaskInstance $i) => (object) [
                'id' => $i->id,
                'store_id' => $i->store_id,
                'employee_id' => $i->subject_employee_id,
                'name' => $employees->has($i->subject_employee_id) ? $this->fullName($employees->get($i->subject_employee_id)) : $i->subject_name,
                'rating' => (int) $values->get($i->id)->value_number,
                'note' => $texts->get($i->id)?->value_text,
                'by' => $i->completedBy?->name,
                'date' => $i->business_date,
                'at' => $this->iso($i->completed_at ?? $i->appears_at),
            ])
            ->sortBy([['at', 'desc'], ['id', 'desc']])
            ->values();
    }

    /** {average (2 decimals, null when none), count, low_count} of already-loaded ratings. */
    private function ratingStats(Collection $ratings): array
    {
        return [
            'average' => $ratings->isEmpty() ? null : round($ratings->avg('rating'), 2),
            'count' => $ratings->count(),
            'low_count' => $ratings->where('rating', '<=', self::LOW_RATING)->count(),
        ];
    }

    private function ratingTrendWeek(Collection $ratings, CarbonImmutable $weekStart, CarbonImmutable $weekEnd): array
    {
        $stats = $this->ratingStats($this->inRange($ratings, $weekStart, $weekEnd));

        return ['week_start' => $weekStart->toDateString(), 'average' => $stats['average'], 'count' => $stats['count']];
    }

    /**
     * The `ratings` of the employee report: the week's numbers, per employee,
     * the same trailing weeks as the debrief trend, and the week's feed of
     * ratings and Employee notes, newest first.
     */
    private function buildRatings(Collection $ratings, Collection $weekDebriefs, CarbonImmutable $weekStart, CarbonImmutable $weekEnd, CarbonImmutable $day, int $trendWeeks): array
    {
        $week = $this->inRange($ratings, $weekStart, $weekEnd);

        $trend = [];
        for ($i = $trendWeeks - 1; $i >= 0; $i--) {
            [$start, $end] = $this->isoBusinessWeek($day->subWeeks($i));
            $trend[] = $this->ratingTrendWeek($ratings, $start, $end);
        }

        return $this->ratingStats($week) + [
            'by_employee' => $week->whereNotNull('employee_id')->groupBy('employee_id')->map(function (Collection $own, int $id) {
                $stats = $this->ratingStats($own);

                return [
                    'employee_id' => $id,
                    'name' => $own->first()->name,
                    'average' => $stats['average'],
                    'count' => $stats['count'],
                    'last_rating' => $own->first()->rating,
                    'last_at' => $own->first()->at,
                ];
            })->sortBy('name')->values()->all(),
            'trend' => $trend,
            'notes' => $this->feed($week, $weekDebriefs)
                ->map(fn (array $row) => Arr::only($row, ['at', 'employee_id', 'name', 'rating', 'note', 'kind', 'by']))
                ->all(),
        ];
    }

    /**
     * The `ratings` of a store (or of all the stores) in Business Reports: the
     * numbers, the lowest-rated employees (at least 2 ratings, up to 5) and
     * the rating trend by business week, like the debrief weeks.
     */
    private function multiStoreRatings(Collection $ratings, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $trend = [];
        for ($w = $start->startOfWeek(CarbonInterface::TUESDAY); $w->lte($end); $w = $w->addWeek()) {
            $trend[] = $this->ratingTrendWeek($ratings, $w, $w->addDays(6));
        }

        $lowest = $ratings->whereNotNull('employee_id')->groupBy('employee_id')
            ->filter(fn (Collection $own) => $own->count() >= 2)
            ->map(fn (Collection $own, int $id) => [
                'employee_id' => $id,
                'name' => $own->first()->name,
                'average' => $this->ratingStats($own)['average'],
                'count' => $own->count(),
            ])
            ->sortBy([['average', 'asc'], ['name', 'asc']])
            ->take(self::LOWEST_EMPLOYEES)
            ->values()
            ->all();

        return $this->ratingStats($ratings) + ['lowest' => $lowest, 'trend' => $trend];
    }

    /**
     * Ratings and Employee notes in one list, newest first, as rows of
     * at, employee_id, name, rating (null for a note), note, kind
     * ("rating" or "employee_note"), by and task_id.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function feed(Collection $ratings, Collection $notes): Collection
    {
        return $ratings
            ->map(fn (object $r) => [
                'at' => $r->at,
                'employee_id' => $r->employee_id,
                'name' => $r->name,
                'rating' => $r->rating,
                'note' => $r->note,
                'kind' => 'rating',
                'by' => $r->by,
                'task_id' => $r->id,
            ])
            ->concat($notes->map(fn (object $n) => [
                'at' => $n->at,
                'employee_id' => $n->employee_id,
                'name' => $n->employee !== null ? $this->fullName($n->employee) : null,
                'rating' => null,
                'note' => $n->note,
                'kind' => 'employee_note',
                'by' => $n->author,
                'task_id' => $n->id,
            ]))
            ->sortBy([['at', 'desc'], ['task_id', 'desc']])
            ->values();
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

    private function iso(?CarbonInterface $date): ?string
    {
        return $date?->toImmutable()->utc()->toIso8601ZuluString();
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
