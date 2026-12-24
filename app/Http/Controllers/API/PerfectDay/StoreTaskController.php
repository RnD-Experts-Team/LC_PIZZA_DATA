<?php

namespace App\Http\Controllers\API\PerfectDay;

use App\Http\Controllers\Controller;
use App\Http\Requests\PerfectDay\ListTasksRequest;
use App\Http\Requests\PerfectDay\RangeTasksRequest;
use App\Http\Requests\PerfectDay\ReportTaskRequest;
use App\Http\Requests\PerfectDay\SaveStepResultRequest;
use App\Http\Requests\PerfectDay\SkipTaskRequest;
use App\Http\Requests\PerfectDay\SnoozeTaskRequest;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskReportType;
use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskTemplate;
use App\Services\PerfectDay\OversightQuery;
use App\Services\PerfectDay\TaskInstanceService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Store side of Perfect Day (docs/PERFECT-DAY.md §4). {store_id} is a store number.
 */
class StoreTaskController extends Controller
{
    /** The permission that lets someone read (and decide) every task. It comes in the verify response. */
    private const REVIEW_ALL = 'review all tasks';

    public function __construct(private readonly TaskInstanceService $tasks, private readonly OversightQuery $oversight)
    {
    }

    /** GET /engine/stores/{store_id}/tasks?date&include_upcoming */
    public function index(ListTasksRequest $request, string $store_id): JsonResponse
    {
        $tz = $this->tasks->storeTimezone($store_id);
        $date = $request->validated('date') ?? now($tz)->toDateString();

        // The day's tasks, plus open ones from an earlier day that are still inside their
        // 24 h before they turn missed (a task due at 23:30 must not vanish at midnight).
        $query = $this->visibleInstances($store_id)
            ->where('status', '!=', 'cancelled')
            ->where(fn ($q) => $q
                ->whereDate('business_date', $date)
                ->orWhere(fn ($carried) => $carried
                    ->where('status', 'open')
                    ->whereDate('business_date', '<', $date)
                    ->where('due_at', '>', now()->subHours(24))));

        if (! $request->boolean('include_upcoming')) {
            $query->where('appears_at', '<=', now());
        }

        $instances = $query->orderBy('due_at')->orderBy('id')->get();

        return response()->json([
            'date' => $date,
            'now' => now()->utc()->toIso8601ZuluString(),
            'tasks' => $this->tasks->presentMany($instances),
            'report_it' => $this->reportable($store_id, now($tz)->toDateString())
                ->map(fn (TaskTemplate $t) => [
                    'id' => $t->id,
                    'slug' => $t->slug,
                    'name' => $t->name,
                    'category' => $t->category,
                    'icon' => $t->icon,
                    'description' => $t->description,
                    'types' => $t->reportTypes->where('is_active', true)->map(fn (TaskReportType $type) => [
                        'id' => $type->id,
                        'label' => $type->label,
                        'approval_roles' => $type->approvalRoles->pluck('role_name')->all(),
                    ])->values(),
                ])->values(),
        ]);
    }

    /** GET /engine/stores/{store_id}/tasks/range?from&to[&status][&subject_employee_id][&template_id] */
    public function range(RangeTasksRequest $request, string $store_id): JsonResponse
    {
        $v = $request->validated();

        $query = $this->visibleInstances($store_id)
            ->whereDate('business_date', '>=', $v['from'])
            ->whereDate('business_date', '<=', $v['to']);

        isset($v['status']) ? $query->where('status', $v['status']) : $query->where('status', '!=', 'cancelled');

        if (isset($v['subject_employee_id'])) {
            $query->where('subject_employee_id', $v['subject_employee_id']);
        }

        if (isset($v['template_id'])) {
            $query->where('template_id', $v['template_id']);
        }

        return response()->json([
            'from' => $v['from'],
            'to' => $v['to'],
            'tasks' => $this->tasks->presentMany($query->orderBy('business_date')->orderBy('due_at')->orderBy('id')->get(), false),
        ]);
    }

    /** GET /engine/stores/{store_id}/tasks/{instance}: read-only for overseers and approvers too */
    public function show(Request $request, string $store_id, int $instance): JsonResponse
    {
        return response()->json($this->tasks->present($this->findForReview($request, $store_id, $instance)));
    }

    /** GET /engine/stores/{store_id}/tasks/{instance}/steps/{step}/history */
    public function history(Request $request, string $store_id, int $instance, int $step): JsonResponse
    {
        $task = $this->findForReview($request, $store_id, $instance);
        $stepModel = TaskStep::query()->where('template_id', $task->template_id)->findOrFail($step);

        return response()->json(['versions' => $this->tasks->stepVersions($task, $stepModel)]);
    }

    /** POST /engine/stores/{store_id}/tasks/{instance}/steps/{step} (multipart) */
    public function saveStep(SaveStepResultRequest $request, string $store_id, int $instance, int $step): JsonResponse
    {
        $task = $this->find($store_id, $instance);
        $this->assertOpen($task);

        $stepModel = TaskStep::query()->where('template_id', $task->template_id)->findOrFail($step);

        $saved = $this->tasks->saveStepResult(
            $task,
            $stepModel,
            (int) auth()->id(),
            $request->validated(),
            array_values((array) $request->file('proofs', [])),
            array_values((array) $request->file('attachments', [])),
        );

        return response()->json(['task' => $this->tasks->present($task)] + $saved);
    }

    /** POST /engine/stores/{store_id}/tasks/{instance}/complete */
    public function complete(string $store_id, int $instance): JsonResponse
    {
        $task = $this->find($store_id, $instance);
        $this->assertOpen($task);

        $missing = $this->tasks->missing($task);

        if ($missing !== []) {
            return response()->json([
                'message' => 'Some steps still need an answer, a proof or a note.',
                'missing' => $missing,
            ], 422);
        }

        $this->tasks->complete($task, (int) auth()->id());

        return response()->json($this->tasks->present($task));
    }

    /** POST /engine/stores/{store_id}/tasks/{instance}/skip */
    public function skip(SkipTaskRequest $request, string $store_id, int $instance): JsonResponse
    {
        $task = $this->find($store_id, $instance);
        $this->assertOpen($task);

        $task->update([
            'status' => 'skipped',
            'skip_reason' => $request->validated('reason'),
            'skipped_by_user_id' => auth()->id(),
            'snoozed_until' => null,
        ]);

        return response()->json($this->tasks->present($task));
    }

    /** POST /engine/stores/{store_id}/tasks/{instance}/reopen */
    public function reopen(string $store_id, int $instance): JsonResponse
    {
        $task = $this->find($store_id, $instance);

        if (! in_array($task->status, ['done', 'skipped'], true)) {
            abort(409, 'Only a done or skipped task can be reopened.');
        }

        // An approved report is final.
        if ($task->approval()->exists()) {
            abort(409, 'A report that went through approval cannot be reopened.');
        }

        if ($task->business_date->toDateString() !== now($this->tasks->storeTimezone($store_id))->toDateString()) {
            abort(409, 'Only today\'s tasks can be reopened.');
        }

        $task->update([
            'status' => 'open',
            'skip_reason' => null,
            'skipped_by_user_id' => null,
            'completed_by_user_id' => null,
            'completed_at' => null,
        ]);

        return response()->json($this->tasks->present($task));
    }

    /** POST /engine/stores/{store_id}/tasks/{instance}/cancel: the reporter takes back a report filed by mistake */
    public function cancel(string $store_id, int $instance): JsonResponse
    {
        $task = $this->find($store_id, $instance);

        if ($task->source_type !== 'report_it') {
            abort(409, 'Only a report can be cancelled.');
        }

        if ((int) $task->created_by_user_id !== (int) auth()->id()) {
            abort(403, 'Only the one who filed this report can cancel it.');
        }

        if ($task->approval()->where('status', '!=', 'pending')->exists()) {
            abort(409, 'A report that was decided cannot be cancelled.');
        }

        if ($task->status !== 'open') {
            abort(409, 'Only an open report can be cancelled.');
        }

        if ($task->results()->exists()) {
            abort(409, 'A report with an answer cannot be cancelled.');
        }

        $task->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by_user_id' => auth()->id(), 'snoozed_until' => null]);

        return response()->json($this->tasks->present($task));
    }

    /** POST /engine/stores/{store_id}/tasks/{instance}/snooze */
    public function snooze(SnoozeTaskRequest $request, string $store_id, int $instance): JsonResponse
    {
        $task = $this->find($store_id, $instance);
        $this->assertOpen($task);

        $task->update(['snoozed_until' => now()->addMinutes($request->validated('minutes'))]);

        return response()->json($this->tasks->present($task));
    }

    /** POST /engine/stores/{store_id}/tasks/report */
    public function report(ReportTaskRequest $request, string $store_id): JsonResponse
    {
        $tz = $this->tasks->storeTimezone($store_id);
        $v = $request->validated();

        $template = $this->reportable($store_id, now($tz)->toDateString())->firstWhere('id', $v['template_id']);

        if (! $template) {
            throw ValidationException::withMessages(['template_id' => ['This task cannot be reported at this store.']]);
        }

        $trigger = $template->triggers
            ->first(fn ($t) => $t->store_id === $store_id && $t->type === 'report_it' && $t->is_active);

        // A template with active types is filed through one of them; with only one, that one (nothing to pick).
        $types = $template->reportTypes->where('is_active', true);
        $typeId = $v['report_type_id'] ?? ($types->count() === 1 ? $types->first()->id : null);

        if ($typeId === null && $types->isNotEmpty()) {
            throw ValidationException::withMessages(['report_type_id' => ['Pick a type']]);
        }

        if ($typeId !== null && ! $types->contains('id', (int) $typeId)) {
            throw ValidationException::withMessages(['report_type_id' => ['This type cannot be picked for this report.']]);
        }

        $userId = (int) auth()->id();
        $eachManager = $template->fill_mode === 'each_manager';
        $now = now()->utc();

        $task = TaskInstance::create([
            'template_id' => $template->id,
            'store_id' => $store_id,
            'business_date' => now($tz)->toDateString(),
            'trigger_id' => $trigger?->id,
            'report_type_id' => $typeId,
            'source_type' => 'report_it',
            'note' => $v['note'] ?? null,
            'occurrence_key' => 'rep:'.Str::ulid(),
            'assignee_key' => $eachManager ? $userId : 0,
            'assigned_user_id' => $eachManager ? $userId : null,
            'appears_at' => $now,
            'due_at' => $now,
            'late_at' => $trigger?->late_after_minutes !== null ? $now->copy()->addMinutes($trigger->late_after_minutes) : null,
            'status' => 'open',
            'created_by_user_id' => $userId,
        ]);

        return response()->json($this->tasks->present($task), 201);
    }

    // ─── helpers ──────────────────────────────────────────────────────

    /** The store's instances the caller may see: every store_once one, and only their own each_manager ones. */
    private function visibleInstances(string $store_id): Builder
    {
        return TaskInstance::query()
            ->where('store_id', $store_id)
            ->where(fn ($q) => $q->where('assignee_key', 0)->orWhere('assigned_user_id', auth()->id()));
    }

    private function find(string $store_id, int $instance): TaskInstance
    {
        // Another manager's each_manager instance is as good as missing.
        return $this->visibleInstances($store_id)->findOrFail($instance);
    }

    /**
     * Like find(), plus what review needs: an overseer of the template at the store, whoever holds the
     * role its approval waits on, and a holder of `review all tasks` may read another manager's instance.
     */
    private function findForReview(Request $request, string $store_id, int $instance): TaskInstance
    {
        $task = TaskInstance::query()->where('store_id', $store_id)->findOrFail($instance);
        $userId = (int) auth()->id();

        // A store-wide task is everyone's at the store, but not for someone who reaches this store only
        // through a role held globally (let through for review and approvals): they read what they
        // oversee or approve, nothing more.
        $mine = (int) $task->assigned_user_id === $userId
            || ($task->assignee_key === 0 && ! $this->oversight->onlyGlobalAt($userId, $store_id));
        $reviewsAll = in_array(self::REVIEW_ALL, (array) $request->attributes->get('authz_permissions'), true);

        abort_unless($mine || $reviewsAll || $this->oversight->mayReview($task, $userId), 404);

        return $task;
    }

    private function assertOpen(TaskInstance $task): void
    {
        if ($task->status !== 'open') {
            abort(409, 'This task is not open.');
        }
    }

    /** Active templates with an active report_it trigger (inside its dates) for the store. @return EloquentCollection<int, TaskTemplate> */
    private function reportable(string $store_id, string $today): EloquentCollection
    {
        $trigger = fn ($q) => $q
            ->where('store_id', $store_id)
            ->where('type', 'report_it')
            ->where('is_active', true)
            ->whereDate('starts_at', '<=', $today)
            ->where(fn ($d) => $d->whereNull('ends_at')->orWhereDate('ends_at', '>=', $today));

        return TaskTemplate::query()
            ->where('is_active', true)
            ->whereHas('triggers', $trigger)
            ->with(['triggers' => $trigger, 'reportTypes.approvalRoles'])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }
}
