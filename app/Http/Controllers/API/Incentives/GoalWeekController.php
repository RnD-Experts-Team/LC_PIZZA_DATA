<?php

namespace App\Http\Controllers\API\Incentives;

use App\Http\Controllers\Controller;
use App\Services\Incentives\GoalImportService;
use App\Services\Incentives\GoalWeekService;
use App\Services\Incentives\Week;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Goals of all stores for a week. Uses the existing goals table; the old routes keep working. */
class GoalWeekController extends Controller
{
    public function __construct(private readonly GoalWeekService $goals)
    {
    }

    public function show(Request $request): JsonResponse
    {
        $request->validate(['week' => ['required', 'string']]);

        return response()->json($this->goals->grid(Week::parse($request->query('week'))));
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'week' => ['required', 'string'],
            'reason' => ['nullable', 'string', 'max:500'],
            'goals' => ['required', 'array', 'min:1'],
            'goals.*.store_id' => ['required', 'string'],
            'goals.*.goal_metric_id' => ['required', 'integer'],
            'goals.*.goal' => ['nullable', 'numeric'],
        ]);

        return response()->json($this->goals->save(Week::parse($data['week']), $data['goals'], $data['reason'] ?? null));
    }

    public function copy(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => ['required', 'string'], 'to' => ['required', 'string'], 'reason' => ['nullable', 'string', 'max:500']]);

        return response()->json($this->goals->copy(Week::parse($data['from'], 'from'), Week::parse($data['to'], 'to'), $data['reason'] ?? null));
    }

    /** CSV of the week's goals (one row per store, one column per metric), to edit and import back. */
    public function template(Request $request, GoalImportService $import)
    {
        $request->validate(['week' => ['required', 'string']]);
        $week = Week::parse($request->query('week'));

        return response($import->template($week), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"goals-{$week->key()}.csv\"",
        ]);
    }

    /** Body: {week, reason?, rows:[{store_id, "<metric name>": value}]}. ?dry_run=1 previews. 422 when the file has errors. */
    public function import(Request $request, GoalImportService $import): JsonResponse
    {
        $data = $request->validate([
            'week' => ['required', 'string'],
            'reason' => ['nullable', 'string', 'max:500'],
            'rows' => ['required', 'array', 'min:1', 'max:500'],
        ]);
        $result = $import->import(Week::parse($data['week']), $data['rows'], $data['reason'] ?? null, $request->boolean('dry_run'));

        return response()->json($result, $result['ok'] ? 200 : 422);
    }

    public function changes(Request $request): JsonResponse
    {
        $request->validate(['week' => ['required', 'string']]);

        return response()->json(['changes' => $this->goals->changes(Week::parse($request->query('week')))]);
    }
}
