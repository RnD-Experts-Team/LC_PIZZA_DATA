<?php

namespace App\Http\Controllers\API\PerfectDay;

use App\Http\Controllers\Controller;
use App\Http\Requests\PerfectDay\ApprovalsRequest;
use App\Http\Requests\PerfectDay\RejectTaskRequest;
use App\Models\PerfectDay\TaskApproval;
use App\Models\PerfectDay\TaskInstance;
use App\Services\PerfectDay\OversightQuery;
use App\Services\PerfectDay\TaskInstanceService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Reports that wait for an OK (docs/PERFECT-DAY.md §4). Whoever holds any one of the approval roles at the
 * store decides, the reporter included; a holder of `review all tasks` may decide any of them.
 */
class ApprovalController extends Controller
{
    /** The permission that lets someone read (and decide) every task. It comes in the verify response. */
    private const REVIEW_ALL = 'review all tasks';

    public function __construct(private readonly TaskInstanceService $tasks, private readonly OversightQuery $oversight)
    {
    }

    /** GET /engine/approvals?stores[]: the pending approvals at those stores the caller can decide, oldest first. */
    public function index(ApprovalsRequest $request): JsonResponse
    {
        $stores = $request->validated('stores');

        $query = TaskInstance::query()
            ->whereIn('store_id', $stores)
            ->whereHas('approval', fn (Builder $q) => $q->where('status', TaskApproval::PENDING));

        if (! $this->reviewsAll($request)) {
            // A role held globally (upper management) counts at every store asked.
            $roles = $this->oversight->rolesAt((int) auth()->id(), $stores);

            $query->where(function (Builder $q) use ($roles) {
                if ($roles === []) {
                    $q->whereRaw('1 = 0');
                }

                foreach ($roles as $store => $names) {
                    $q->orWhere(fn (Builder $w) => $w
                        ->where('store_id', $store)
                        ->whereHas('approval.roles', fn (Builder $a) => $a->whereIn('role_name', $names)));
                }
            });
        }

        $instances = $query
            ->orderBy(TaskApproval::query()->select('requested_at')->whereColumn('task_approvals.instance_id', 'task_instances.id'))
            ->orderBy('id')
            ->get();

        return response()->json(['approvals' => $this->tasks->presentMany($instances)]);
    }

    /** POST /engine/stores/{store_id}/tasks/{instance}/approve */
    public function approve(Request $request, string $store_id, int $instance): JsonResponse
    {
        return $this->decide($request, $store_id, $instance, true, null);
    }

    /** POST /engine/stores/{store_id}/tasks/{instance}/reject {reason} */
    public function reject(RejectTaskRequest $request, string $store_id, int $instance): JsonResponse
    {
        return $this->decide($request, $store_id, $instance, false, $request->validated('reason'));
    }

    private function decide(Request $request, string $store_id, int $instance, bool $approve, ?string $reason): JsonResponse
    {
        $task = TaskInstance::query()->where('store_id', $store_id)->with('approval.decidedBy', 'approval.roles')->findOrFail($instance);
        $approval = $task->approval;
        $userId = (int) auth()->id();

        $mayDecide = $this->reviewsAll($request)
            || ($approval !== null && $this->oversight->holdsAnyRole($userId, $store_id, $approval->roles->pluck('role_name')->all()));

        abort_unless($mayDecide, 403, 'Only '.($approval ? $approval->roles->pluck('role_name')->implode(', ') : 'the approval role').' can decide this report.');

        if ($approval === null) {
            abort(409, 'This task is not waiting for approval.');
        }

        if ($approval->status !== TaskApproval::PENDING) {
            abort(409, 'Already decided'.($approval->decidedBy ? " by {$approval->decidedBy->name}" : '').'.');
        }

        if (! $this->tasks->decide($task, $approve, $reason, $userId)) {
            abort(409, 'Already decided.');
        }

        return response()->json($this->tasks->present($task->fresh()));
    }

    private function reviewsAll(Request $request): bool
    {
        return in_array(self::REVIEW_ALL, (array) $request->attributes->get('authz_permissions'), true);
    }
}
