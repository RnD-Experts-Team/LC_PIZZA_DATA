<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\Goals\ListManyGoalsRequest;
use App\Http\Requests\Goals\SaveGoalsBulkRequest;
use App\Services\Goals\GoalBulkService;
use Illuminate\Http\JsonResponse;

/** The goals of many stores at once, for the Goals page. */
class GoalBulkController extends Controller
{
    public function __construct(private readonly GoalBulkService $goals) {}

    /** GET /goals?stores=a,b&from=Y-m-d&to=Y-m-d: every goal that touches the range, no pages */
    public function index(ListManyGoalsRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->goals->read($request->stores(), $request->validated('from'), $request->validated('to')),
        ]);
    }

    /** POST /goals/bulk: add, change (a number) and remove (null) many goals, all or nothing */
    public function save(SaveGoalsBulkRequest $request): JsonResponse
    {
        return response()->json([
            'message' => 'Goals saved.',
            'data' => $this->goals->save($request->validated('goals')),
        ]);
    }
}
