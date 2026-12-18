<?php

namespace App\Http\Controllers\API\PerfectDay;

use App\Http\Controllers\Controller;
use App\Http\Requests\PerfectDay\OversightRequest;
use App\Services\PerfectDay\OversightQuery;
use App\Services\PerfectDay\TaskInstanceService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/**
 * Task review (docs/PERFECT-DAY.md §4). `/oversight` is the templates the caller oversees at their
 * stores; `/oversight/all` is every template over the stores asked (the auth rule keeps it to the head).
 */
class OversightController extends Controller
{
    private const PER_PAGE = 50;

    public function __construct(private readonly TaskInstanceService $tasks, private readonly OversightQuery $oversight)
    {
    }

    /** GET /engine/oversight */
    public function counts(OversightRequest $request): JsonResponse
    {
        return $this->countsResponse($request, false);
    }

    /** GET /engine/oversight/all */
    public function countsAll(OversightRequest $request): JsonResponse
    {
        return $this->countsResponse($request, true);
    }

    /** GET /engine/oversight/tasks */
    public function tasks(OversightRequest $request): JsonResponse
    {
        return $this->tasksResponse($request, false);
    }

    /** GET /engine/oversight/all/tasks */
    public function tasksAll(OversightRequest $request): JsonResponse
    {
        return $this->tasksResponse($request, true);
    }

    private function countsResponse(OversightRequest $request, bool $all): JsonResponse
    {
        $v = $request->validated();

        $now = now();
        $query = $this->oversight->filter($this->scope($request, $all), $now, $v['from'], $v['to'], $v['templates'] ?? []);

        return response()->json($this->oversight->counts($query, $now));
    }

    private function tasksResponse(OversightRequest $request, bool $all): JsonResponse
    {
        $v = $request->validated();

        $now = now();
        $query = $this->oversight->filter($this->scope($request, $all), $now, $v['from'], $v['to'], $v['templates'] ?? [], $v['outcome'] ?? [], $v['user_id'] ?? null);
        $page = $this->oversight->order($query, $now)->paginate(self::PER_PAGE);

        $proofs = $this->oversight->proofCounts($page->getCollection()->pluck('id')->all());
        $stores = $this->oversight->storeNames($page->getCollection()->pluck('store_id')->unique()->all());

        return response()->json([
            'data' => collect($this->tasks->presentMany($page->getCollection(), false))
                ->map(fn (array $task) => $task + ['proofs_count' => $proofs[$task['id']] ?? 0, 'store_name' => $stores[$task['store_id']] ?? null])
                ->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /** The asked stores, over what the caller may see. */
    private function scope(OversightRequest $request, bool $all): Builder
    {
        $stores = $request->validated('stores') ?? [];

        return $all ? $this->oversight->everything($stores) : $this->oversight->overseen($stores, (int) auth()->id());
    }
}
