<?php

namespace App\Http\Controllers\API\PerfectDay;

use App\Http\Controllers\Controller;
use App\Http\Requests\PerfectDay\HandoverRequest;
use App\Models\PerfectDay\TaskHelpItem;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\Store;
use App\Models\User;
use App\Models\UserStoreRole;
use App\Services\PerfectDay\TaskInstanceService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * "Leave a task" (docs/PERFECT-DAY.md): a manager leaves a task for the next person, for the whole
 * store or for one manager at it. It is an instance of the `handover` template that nothing generates.
 * Only the one who left it may change or withdraw it, and only while it is open. {store_id} is a store number.
 */
class HandoverController extends Controller
{
    private const TEMPLATE_SLUG = 'handover';

    /** Late this long after it is due, like most store tasks. */
    private const LATE_AFTER_MINUTES = 30;

    public function __construct(private readonly TaskInstanceService $tasks)
    {
    }

    /**
     * GET /engine/stores/{store_id}/handovers?mine=1: the open tasks the caller left (upcoming first), plus
     * what the "Leave a task" dialog needs: the store's next opening and closing times, and its managers.
     */
    public function index(Request $request, string $store_id): JsonResponse
    {
        $store = Store::query()->where('store_number', $store_id)->firstOrFail();
        $instances = TaskInstance::query()
            ->where('store_id', $store_id)
            ->where('source_type', self::TEMPLATE_SLUG)
            ->where('left_by_user_id', auth()->id())
            ->whereNotIn('status', ['done', 'cancelled'])
            ->orderBy('appears_at')
            ->orderBy('id')
            ->get();

        $managers = User::query()
            ->whereIn('id', UserStoreRole::query()->where('store_id', $store_id)->where('active', true)->select('user_id'))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])
            ->all();

        return response()->json([
            'handovers' => $this->tasks->presentMany($instances),
            'store' => $this->storeTimes($store),
            'managers' => $managers,
        ]);
    }

    /** POST /engine/stores/{store_id}/handovers (multipart) */
    public function store(HandoverRequest $request, string $store_id): JsonResponse
    {
        $store = Store::query()->where('store_number', $store_id)->firstOrFail();
        $template = TaskTemplate::query()->where('slug', self::TEMPLATE_SLUG)->where('is_active', true)->first()
            ?? abort(409, 'Leaving a task is not set up.');
        $v = $request->validated();
        $userId = (int) auth()->id();
        $forUser = $this->forUser($store_id, $v['for_user_id'] ?? null);

        $task = new TaskInstance([
            'template_id' => $template->id,
            'store_id' => $store_id,
            'source_type' => self::TEMPLATE_SLUG,
            'occurrence_key' => 'hand:'.Str::ulid(),
            'title' => $v['title'],
            'details' => $v['details'] ?? null,
            'left_by_user_id' => $userId,
            'assignee_key' => $forUser ?? 0,
            'assigned_user_id' => $forUser,
            'status' => 'open',
            'created_by_user_id' => $userId,
        ]);
        $this->schedule($task, $store, Carbon::parse($v['appears_at'])->utc(), isset($v['due_at']) ? Carbon::parse($v['due_at'])->utc() : null);
        $task->save();

        foreach (array_values($request->file('files', [])) as $i => $file) {
            TaskHelpItem::create([
                'instance_id' => $task->id,
                'position' => $i + 1,
                'kind' => 'image',
                'label' => mb_substr($file->getClientOriginalName(), 0, 255),
                'disk' => 'public',
                'mime_type' => $file->getMimeType() ?: $file->getClientMimeType(),
                'size' => $file->getSize(),
                'file_path' => $file->store('perfect-day/'.$store_id.'/handovers', 'public'),
            ]);
        }

        return response()->json($this->tasks->present($task), 201);
    }

    /** PATCH /engine/stores/{store_id}/handovers/{instance} */
    public function update(HandoverRequest $request, string $store_id, int $instance): JsonResponse
    {
        $task = $this->ownOpen($store_id, $instance);
        $v = $request->validated();

        $task->fill(array_intersect_key($v, array_flip(['title', 'details'])));

        if (array_key_exists('for_user_id', $v)) {
            $forUser = $this->forUser($store_id, $v['for_user_id']);
            $task->fill(['assignee_key' => $forUser ?? 0, 'assigned_user_id' => $forUser]);
        }

        if (array_key_exists('appears_at', $v) || array_key_exists('due_at', $v)) {
            $store = Store::query()->where('store_number', $store_id)->firstOrFail();
            $appears = isset($v['appears_at']) ? Carbon::parse($v['appears_at'])->utc() : $task->appears_at->copy()->utc();
            // A new appear time without a due time takes the default due again.
            $due = array_key_exists('due_at', $v)
                ? ($v['due_at'] !== null ? Carbon::parse($v['due_at'])->utc() : null)
                : (array_key_exists('appears_at', $v) ? null : $task->due_at->copy()->utc());
            $this->schedule($task, $store, $appears, $due);
            $task->notified_due_at = null;
            $task->notified_late_at = null;
        }

        $task->save();

        return response()->json($this->tasks->present($task));
    }

    /** DELETE /engine/stores/{store_id}/handovers/{instance}: withdraw it */
    public function destroy(string $store_id, int $instance): JsonResponse
    {
        $task = $this->ownOpen($store_id, $instance);
        $name = auth()->user()?->name;

        $task->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancelled_by_user_id' => auth()->id(),
            'cancel_reason' => trim('Withdrawn by '.($name ?? '')),
            'snoozed_until' => null,
        ]);

        return response()->json($this->tasks->present($task));
    }

    // ─── helpers ──────────────────────────────────────────────────────

    /**
     * The times the dialog's quick "When" picks use, ISO UTC; null when the store has no hours (or the
     * time is past). The store day is the one still open now (after midnight, before the previous close).
     *
     * @return array{timezone: ?string, now: string, next_opening: ?string, tonight_close: ?string, tomorrow_opening: ?string}
     */
    private function storeTimes(Store $store): array
    {
        $now = now()->utc();
        $local = $now->copy()->setTimezone($store->zone());
        [, $closeBefore] = $store->hoursOn($local->copy()->subDay());
        $day = $closeBefore !== null && $now->lt($closeBefore) ? $local->copy()->subDay() : $local->copy();
        [$open, $close] = $store->hoursOn($day);
        [$tomorrowOpen] = $store->hoursOn($day->copy()->addDay());
        $iso = fn (?Carbon $at) => $at?->toIso8601ZuluString();

        return [
            'timezone' => $store->hasZone() ? $store->zone() : null,
            'now' => $iso($now),
            'next_opening' => $iso($open !== null && $open->gt($now) ? $open : $tomorrowOpen),
            'tonight_close' => $iso($close !== null && $close->gt($now) ? $close : null),
            'tomorrow_opening' => $iso($tomorrowOpen),
        ];
    }

    private function ownOpen(string $store_id, int $instance): TaskInstance
    {
        $task = TaskInstance::query()->where('store_id', $store_id)->where('source_type', self::TEMPLATE_SLUG)->findOrFail($instance);

        abort_unless((int) $task->left_by_user_id === (int) auth()->id(), 403, 'Only the one who left this task can change it.');
        abort_unless($task->status === 'open', 409, 'This task is not open any more.');

        return $task;
    }

    /** The manager it is left for: someone holding a role at this store. null = the whole store. */
    private function forUser(string $store_id, mixed $userId): ?int
    {
        if ($userId === null) {
            return null;
        }

        UserStoreRole::query()->where('user_id', (int) $userId)->where('store_id', $store_id)->where('active', true)->exists()
            || throw ValidationException::withMessages(['for_user_id' => ['This person does not work at this store.']]);

        return (int) $userId;
    }

    /**
     * Sets the store day, due and late times. Without a due time it is due when that store day ends:
     * the store's close, or local midnight when the store has no hours.
     */
    private function schedule(TaskInstance $task, Store $store, Carbon $appears, ?Carbon $due): void
    {
        $zone = $store->zone();
        $local = $appears->copy()->setTimezone($zone);
        [, $closeBefore] = $store->hoursOn($local->copy()->subDay());

        // After midnight but before the previous day's close: still that store day.
        if ($closeBefore !== null && $appears->lt($closeBefore)) {
            $day = $local->copy()->subDay();
            $end = $closeBefore;
        } else {
            $day = $local->copy();
            [, $close] = $store->hoursOn($day);
            $end = $close !== null && $close->gt($appears) ? $close : $day->copy()->endOfDay()->utc()->startOfMinute();
        }

        $due ??= $end;

        if ($due->lt($appears)) {
            throw ValidationException::withMessages(['due_at' => ['It cannot be due before it shows.']]);
        }

        $task->fill([
            'business_date' => $day->toDateString(),
            'appears_at' => $appears->format('Y-m-d H:i:s'),
            'due_at' => $due->format('Y-m-d H:i:s'),
            'late_at' => $due->copy()->addMinutes(self::LATE_AFTER_MINUTES)->format('Y-m-d H:i:s'),
        ]);
    }
}
