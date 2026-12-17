<?php

namespace App\Http\Controllers\API\Incentives;

use App\Http\Controllers\Controller;
use App\Models\Incentives\IncAssignment;
use App\Models\Incentives\IncCoverage;
use App\Models\Incentives\IncPendingPerson;
use App\Models\Incentives\IncPerson;
use App\Services\Incentives\AssignmentImportService;
use App\Services\Incentives\AuditLogger;
use App\Services\Incentives\MonthService;
use App\Services\Incentives\PendingPeopleService;
use App\Services\Incentives\StoreDirectory;
use App\Services\Incentives\Week;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** People, "who worked where", and the coverages received from the Toolbox. */
class PeopleController extends Controller
{
    public function people(): JsonResponse
    {
        return response()->json(['people' => IncPerson::query()->orderBy('name')->get()]);
    }

    public function updatePerson(Request $request, int $userId, AuditLogger $audit, AssignmentImportService $import): JsonResponse
    {
        $data = $request->validate([
            'position' => ['sometimes', 'in:' . implode(',', config('incentives.positions'))],
            'shift' => ['sometimes', 'nullable', 'in:2,3'],
            'start_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'active' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:3'],
        ]);
        $person = IncPerson::query()->where('user_id', $userId)->firstOrFail();
        foreach (array_diff_key($data, ['reason' => 1]) as $field => $value) {
            if ($person->{$field} != $value) {
                $audit->log('person', $userId, $field, $person->{$field}, $value, $data['reason']);
            }
        }
        $person->update(array_diff_key($data, ['reason' => 1]));
        $import->publishPerson($person);

        return response()->json($person);
    }

    public function assignments(Request $request): JsonResponse
    {
        $request->validate(['week' => ['required', 'string']]);
        $week = Week::parse($request->query('week'));
        $people = IncPerson::query()->get()->keyBy('user_id');

        return response()->json([
            'week_start' => $week->key(),
            'assignments' => IncAssignment::query()->where('week_start', $week->key())->orderBy('store_id')->get()
                ->map(fn ($a) => $a->toArray() + ['name' => $people[$a->user_id]->name ?? null, 'position' => $people[$a->user_id]->position ?? null]),
        ]);
    }

    /** The week's "who worked where" file, ready to edit (ids, emails and names filled in). */
    public function template(Request $request, PendingPeopleService $pending)
    {
        $request->validate(['week' => ['required', 'string']]);
        $week = Week::parse($request->query('week'));

        return response($pending->template($week), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"who-worked-{$week->key()}.csv\"",
        ]);
    }

    public function pending(PendingPeopleService $pending): JsonResponse
    {
        return response()->json(['pending' => $pending->list()]);
    }

    public function linkPending(Request $request, IncPendingPerson $pendingPerson, PendingPeopleService $pending): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        return response()->json($pending->link($pendingPerson, (int) $data['user_id'], $data['reason']));
    }

    public function removePending(Request $request, IncPendingPerson $pendingPerson, PendingPeopleService $pending): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $pending->remove($pendingPerson, $data['reason']);

        return response()->json(['message' => 'Removed.']);
    }

    public function import(Request $request, AssignmentImportService $import): JsonResponse
    {
        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:5000'],
            'rows.*' => ['array'],
        ]);

        $result = $import->import($data['rows'], $request->boolean('dry_run'));

        return response()->json($result, $result['ok'] ? 200 : 422);
    }

    public function updateAssignment(Request $request, IncAssignment $assignment, AuditLogger $audit, StoreDirectory $stores, MonthService $months): JsonResponse
    {
        $data = $request->validate([
            'store_id' => ['sometimes', 'string'],
            'days' => ['sometimes', 'integer', 'min:1', 'max:7'],
            'reason' => ['required', 'string', 'min:3'],
        ]);
        $month = $months->forWeek(Week::parse($assignment->week_start));
        if ($month && $month->status !== 'open') {
            throw ValidationException::withMessages(['week' => "The month {$month->month} is {$month->status}."]);
        }
        if (isset($data['store_id']) && $data['store_id'] !== 'ALL' && !$stores->exists($data['store_id'])) {
            throw ValidationException::withMessages(['store_id' => "Store {$data['store_id']} does not exist."]);
        }
        foreach (['store_id', 'days'] as $f) {
            if (isset($data[$f]) && $assignment->{$f} != $data[$f]) {
                $audit->log('assignment', $assignment->id, $f, $assignment->{$f}, $data[$f], $data['reason']);
            }
        }
        $assignment->update(array_intersect_key($data, ['store_id' => 1, 'days' => 1]));

        return response()->json($assignment);
    }

    /** Coverages of a month, read-only here, with warnings. */
    public function coverages(Request $request, MonthService $months): JsonResponse
    {
        $request->validate(['month' => ['required', 'string']]);
        $weeks = $months->row($request->query('month'))->weeks ?? [];
        sort($weeks);
        $people = IncPerson::query()->get()->keyBy('user_id');

        $rows = $weeks === [] ? collect() : IncCoverage::query()
            ->whereBetween('date', [$weeks[0], Week::parse(end($weeks))->end()->toDateString()])
            ->orderBy('date')->get()
            ->map(function (IncCoverage $c) use ($people) {
                $date = substr((string) $c->getRawOriginal('date'), 0, 10);
                $week = Week::containing(\Carbon\CarbonImmutable::parse($date));
                $warnings = [];
                if (IncAssignment::query()->where(['user_id' => $c->absent_user_id, 'week_start' => $week->key()])->doesntExist()) {
                    $warnings[] = 'The absent person is not assigned to any store that week.';
                }

                return $c->toArray() + [
                    'date' => $date,
                    'absent_name' => $people[$c->absent_user_id]->name ?? null,
                    'covered_by_name' => $people[$c->covered_by_user_id]->name ?? null,
                    'warnings' => $warnings,
                ];
            });

        return response()->json(['month' => $request->query('month'), 'coverages' => $rows]);
    }
}
