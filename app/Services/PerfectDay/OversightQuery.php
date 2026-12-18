<?php

namespace App\Services\PerfectDay;

use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskProof;
use App\Models\PerfectDay\TaskTemplateOverseerRole;
use App\Models\Store;
use App\Models\User;
use App\Models\UserStoreRole;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What Task review reads (docs/PERFECT-DAY.md §4, oversight): which instances an overseer
 * sees, how an instance is classified (on time, late, missed, skipped, rejected, waiting, and
 * for open ones overdue, due now or upcoming),
 * and the counts and the outcome filter built on that. Roles come from Data's own
 * `user_store_roles` replica: roles held at a store, and roles held globally, which count at every store.
 */
class OversightQuery
{
    /** Done after its late time. */
    private const LATE = "(task_instances.status = 'done' AND task_instances.late_at IS NOT NULL AND task_instances.completed_at IS NOT NULL AND task_instances.completed_at > task_instances.late_at)";

    /** Done and not late. */
    private const ON_TIME = "(task_instances.status = 'done' AND NOT (task_instances.late_at IS NOT NULL AND task_instances.completed_at IS NOT NULL AND task_instances.completed_at > task_instances.late_at))";

    /** Open and past its late time (one binding: now). Never late (no late_at) is never overdue. */
    private const OVERDUE = "(task_instances.status = 'open' AND task_instances.late_at IS NOT NULL AND task_instances.late_at <= ?)";

    /** Open, due, not yet late (two bindings: now, now). */
    private const DUE_OPEN = "(task_instances.status = 'open' AND task_instances.due_at <= ? AND (task_instances.late_at IS NULL OR task_instances.late_at > ?))";

    /** Open and not due yet (one binding: now). */
    private const UPCOMING = "(task_instances.status = 'open' AND task_instances.due_at > ?)";

    /**
     * Who an outcome counts against: the one who sent or finished it, or the manager a missed,
     * skipped or still open each_manager task was assigned to. A store-wide task nobody did has no person.
     */
    private const PERSON = "(CASE WHEN task_instances.status IN ('done', 'waiting_approval', 'rejected') THEN task_instances.completed_by_user_id WHEN task_instances.status IN ('missed', 'skipped', 'open') THEN task_instances.assigned_user_id END)";

    /** What `outcome` may be asked for, and what it matches. overdue and due_open compare with now (see outcomeBindings). */
    private const OUTCOMES = [
        'on_time' => self::ON_TIME,
        'overdue' => self::OVERDUE,
        'due_open' => self::DUE_OPEN,
        'late' => self::LATE,
        'missed' => "task_instances.status = 'missed'",
        'skipped' => "task_instances.status = 'skipped'",
        'rejected' => "task_instances.status = 'rejected'",
        'waiting' => "task_instances.status = 'waiting_approval'",
    ];

    /** Without an outcome filter the list is what needs a look. */
    private const DEFAULT_OUTCOMES = ['overdue', 'late', 'missed', 'skipped', 'rejected', 'waiting'];

    // ─── Roles ────────────────────────────────────────────────────────

    /**
     * The roles the user holds at each of the stores: the ones held there, plus the ones held globally
     * (no store), which count at every store (the head, upper management).
     *
     * @param array<int, string> $stores @return array<string, array<int, string>> store number => role names held there
     */
    public function rolesAt(int $userId, array $stores): array
    {
        $rows = UserStoreRole::query()
            ->where('user_id', $userId)
            ->where('active', true)
            ->where(fn ($q) => $q->whereIn('store_id', $stores)->orWhereNull('store_id'))
            ->get(['store_id', 'role_name']);

        $global = $rows->whereNull('store_id')->pluck('role_name')->unique()->values()->all();
        $out = [];

        foreach ($stores as $store) {
            $names = $rows->where('store_id', $store)->pluck('role_name')->merge($global)->unique()->values()->all();

            if ($names !== []) {
                $out[$store] = $names;
            }
        }

        return $out;
    }

    /** Whether the user holds roles globally but none for that store itself. */
    public function onlyGlobalAt(int $userId, string $store): bool
    {
        $rows = UserStoreRole::query()->where('user_id', $userId)->where('active', true)
            ->where(fn ($q) => $q->whereNull('store_id')->orWhere('store_id', $store))
            ->pluck('store_id');

        return $rows->contains(null) && ! $rows->contains($store);
    }

    /** Whether the user holds at least one of the roles at the store. @param array<int, string> $roles */
    public function holdsAnyRole(int $userId, string $store, array $roles): bool
    {
        return array_intersect($roles, $this->rolesAt($userId, [$store])[$store] ?? []) !== [];
    }

    /** Whether the user oversees the instance's template at its store, or holds one of the roles its approval waits on. */
    public function mayReview(TaskInstance $task, int $userId): bool
    {
        $roles = $this->rolesAt($userId, [$task->store_id])[$task->store_id] ?? [];
        $task->loadMissing('approval.roles');

        if ($task->approval !== null && array_intersect($task->approval->roles->pluck('role_name')->all(), $roles) !== []) {
            return true;
        }

        return $roles !== []
            && TaskTemplateOverseerRole::query()->where('template_id', $task->template_id)->whereIn('role_name', $roles)->exists();
    }

    // ─── Instances ────────────────────────────────────────────────────

    /**
     * The instances of the templates the user oversees, at the given stores: per store, the
     * templates whose overseer roles include a role the user holds there. Cancelled never.
     *
     * @param  array<int, string>  $stores
     */
    public function overseen(array $stores, int $userId): Builder
    {
        $roles = $this->rolesAt($userId, $stores);

        $templates = TaskTemplateOverseerRole::query()
            ->whereIn('role_name', collect($roles)->flatten()->unique()->all())
            ->get(['template_id', 'role_name'])
            ->groupBy('role_name')
            ->map(fn ($rows) => $rows->pluck('template_id')->all());

        $perStore = [];

        foreach ($roles as $store => $names) {
            $ids = collect($names)->flatMap(fn ($name) => $templates->get($name, []))->unique()->values()->all();

            if ($ids !== []) {
                $perStore[$store] = $ids;
            }
        }

        return $this->base()->where(function (Builder $q) use ($perStore) {
            if ($perStore === []) {
                $q->whereRaw('1 = 0');
            }

            foreach ($perStore as $store => $ids) {
                $q->orWhere(fn (Builder $w) => $w->where('store_id', $store)->whereIn('template_id', $ids));
            }
        });
    }

    /** Every template, at the given stores (none given: every store). Cancelled never. @param array<int, string> $stores */
    public function everything(array $stores): Builder
    {
        return $this->base()->when($stores !== [], fn (Builder $q) => $q->whereIn('store_id', $stores));
    }

    /**
     * The asked period, templates, outcomes and person.
     *
     * @param  array<int, int>  $templates
     * @param  array<int, string>|null  $outcomes  null: no outcome filter
     */
    public function filter(Builder $query, Carbon $now, string $from, string $to, array $templates = [], ?array $outcomes = null, ?int $userId = null): Builder
    {
        $query->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to);

        if ($templates !== []) {
            $query->whereIn('template_id', $templates);
        }

        if ($outcomes !== null) {
            $query->where(function (Builder $q) use ($outcomes, $now) {
                foreach ($outcomes === [] ? self::DEFAULT_OUTCOMES : $outcomes as $outcome) {
                    $q->orWhereRaw('('.self::OUTCOMES[$outcome].')', array_fill(0, substr_count(self::OUTCOMES[$outcome], '?'), $this->stamp($now)));
                }
            });
        }

        if ($userId !== null) {
            $query->whereRaw(self::PERSON.' = ?', [$userId]);
        }

        return $query;
    }

    /**
     * The task list's order: overdue first (the one overdue longest on top), then late, missed, skipped,
     * rejected, waiting, then the rest; inside each group the newest day first.
     */
    public function order(Builder $query, Carbon $now): Builder
    {
        $rank = 'CASE WHEN '.self::OVERDUE.' THEN 0 WHEN '.self::LATE." THEN 1 WHEN task_instances.status = 'missed' THEN 2 WHEN task_instances.status = 'skipped' THEN 3 WHEN task_instances.status = 'rejected' THEN 4 WHEN task_instances.status = 'waiting_approval' THEN 5 ELSE 6 END";

        return $query
            ->orderByRaw($rank, [$this->stamp($now)])
            ->orderByRaw('CASE WHEN '.self::OVERDUE.' THEN task_instances.late_at END', [$this->stamp($now)])
            ->orderByDesc('business_date')->orderByDesc('due_at')->orderByDesc('id');
    }

    /** The UTC text of an instant, as the datetime columns hold it. */
    private function stamp(Carbon $now): string
    {
        return $now->copy()->utc()->format('Y-m-d H:i:s');
    }

    private function base(): Builder
    {
        return TaskInstance::query()->where('status', '!=', 'cancelled');
    }

    // ─── Counts ───────────────────────────────────────────────────────

    /**
     * The four groupings of the counts endpoint, and the instant they were counted at.
     *
     * @return array{as_of: string, by_store_day: array, by_template_day: array, by_store_template: array, by_user: array}
     */
    public function counts(Builder $query, Carbon $now): array
    {
        [$columns, $bindings] = $this->countColumns($this->stamp($now));

        $group = fn (array $keys) => (clone $query)
            ->toBase()
            ->selectRaw($columns, $bindings)
            ->addSelect($keys)
            ->groupBy($keys)
            ->get();

        $storeDay = $group(['store_id', 'business_date']);
        $templateDay = $group(['task_instances.template_id', 'business_date']);
        $storeTemplate = $group(['store_id', 'task_instances.template_id']);
        $perPerson = (clone $query)->toBase()->whereRaw(self::PERSON.' IS NOT NULL')
            ->selectRaw($columns.', '.self::PERSON.' AS user_id, store_id', $bindings)
            ->groupByRaw(self::PERSON.', store_id')
            ->get();

        $templates = DB::table('task_templates')
            ->whereIn('id', $templateDay->pluck('template_id')->merge($storeTemplate->pluck('template_id'))->unique()->all())
            ->get(['id', 'name', 'category'])
            ->keyBy('id');

        $storeNames = $this->storeNames($storeDay->pluck('store_id')->merge($storeTemplate->pluck('store_id'))->unique()->all());

        $withStore = fn ($row) => ['store_id' => $row->store_id, 'store_name' => $storeNames[$row->store_id] ?? null];

        $withTemplate = fn ($row) => [
            'template_id' => (int) $row->template_id,
            'template_name' => $templates[$row->template_id]->name ?? null,
            'category' => $templates[$row->template_id]->category ?? null,
        ];

        $withOldest = fn ($row) => ['oldest_overdue_at' => $row->oldest_overdue_at !== null ? Carbon::parse($row->oldest_overdue_at, 'UTC')->toIso8601ZuluString() : null];

        return [
            'as_of' => $now->copy()->utc()->toIso8601ZuluString(),
            'by_store_day' => $storeDay->map(fn ($r) => $withStore($r) + ['date' => substr((string) $r->business_date, 0, 10)] + $this->numbers($r) + $withOldest($r))->all(),
            'by_template_day' => $templateDay->map(fn ($r) => $withTemplate($r) + ['date' => substr((string) $r->business_date, 0, 10)] + $this->numbers($r))->all(),
            'by_store_template' => $storeTemplate->map(fn ($r) => $withStore($r) + $withTemplate($r) + $this->numbers($r) + $withOldest($r))->all(),
            'by_user' => $this->byUser($perPerson),
        ];
    }

    /** One row per person: the counts over all their stores, and the stores. */
    private function byUser($rows): array
    {
        $names = User::query()->whereIn('id', $rows->pluck('user_id')->unique()->all())->pluck('name', 'id');

        return $rows->groupBy('user_id')->map(function ($stores, $userId) use ($names) {
            $sum = fn (string $column) => (int) $stores->sum($column);

            return [
                'user_id' => (int) $userId,
                'name' => $names[$userId] ?? null,
                'stores' => $stores->pluck('store_id')->sort()->values()->all(),
                'on_time' => $sum('on_time'),
                'late_done' => $sum('late_done'),
                'missed' => $sum('missed'),
                'skipped' => $sum('skipped'),
                'rejected' => $sum('rejected'),
                'waiting' => $sum('waiting'),
                'overdue' => $sum('overdue'),
                'due_open' => $sum('due_open'),
                'upcoming' => $sum('upcoming'),
                'total' => $sum('total'),
            ];
        })->sortBy('user_id')->values()->all();
    }

    /** @return array{0: string, 1: array<int, string>} the select list and its bindings (now, once per comparison) */
    private function countColumns(string $now): array
    {
        $count = fn (string $when, string $as) => "SUM(CASE WHEN {$when} THEN 1 ELSE 0 END) AS {$as}";

        $sql = implode(', ', [
            $count(self::ON_TIME, 'on_time'),
            $count(self::LATE, 'late_done'),
            $count("task_instances.status = 'missed'", 'missed'),
            $count("task_instances.status = 'skipped'", 'skipped'),
            $count("task_instances.status = 'rejected'", 'rejected'),
            $count("task_instances.status = 'waiting_approval'", 'waiting'),
            $count(self::OVERDUE, 'overdue'),
            $count(self::DUE_OPEN, 'due_open'),
            $count(self::UPCOMING, 'upcoming'),
            'MIN(CASE WHEN '.self::OVERDUE.' THEN task_instances.late_at END) AS oldest_overdue_at',
            'COUNT(*) AS total',
        ]);

        return [$sql, array_fill(0, substr_count($sql, '?'), $now)];
    }

    /** @return array{on_time: int, late_done: int, missed: int, skipped: int, rejected: int, waiting: int, overdue: int, due_open: int, upcoming: int, total: int} */
    private function numbers(object $row): array
    {
        return [
            'on_time' => (int) $row->on_time,
            'late_done' => (int) $row->late_done,
            'missed' => (int) $row->missed,
            'skipped' => (int) $row->skipped,
            'rejected' => (int) $row->rejected,
            'waiting' => (int) $row->waiting,
            'overdue' => (int) $row->overdue,
            'due_open' => (int) $row->due_open,
            'upcoming' => (int) $row->upcoming,
            'total' => (int) $row->total,
        ];
    }

    // ─── Tasks ────────────────────────────────────────────────────────

    /** @param array<int, string> $numbers @return array<string, string> store number => name (the stores replica) */
    public function storeNames(array $numbers): array
    {
        return Store::query()->whereIn('store_number', $numbers)->pluck('name', 'store_number')->all();
    }

    /** The real proofs (not note attachments) on each instance's current results. @param array<int, int> $instanceIds @return array<int, int> */
    public function proofCounts(array $instanceIds): array
    {
        return TaskProof::query()
            ->join('task_step_results', 'task_step_results.id', '=', 'task_proofs.result_id')
            ->whereIn('task_step_results.instance_id', $instanceIds)
            ->where('task_step_results.is_mistaken', false)
            ->where('task_proofs.kind', '!=', TaskProof::KIND_ATTACHMENT)
            ->groupBy('task_step_results.instance_id')
            ->selectRaw('task_step_results.instance_id AS instance_id, COUNT(*) AS n')
            ->pluck('n', 'instance_id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }
}
