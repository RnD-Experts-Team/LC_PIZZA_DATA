<?php

namespace App\Console\Commands;

use App\Models\Aggregation\DailyStoreSummary;
use App\Models\Employee;
use App\Models\InventoryOrder;
use App\Models\PerfectDay\BusyDay;
use App\Models\PerfectDay\StoreCashSetting;
use App\Models\PerfectDay\StoreSupplierSchedule;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTrigger;
use App\Models\Store;
use App\Models\UserStoreRole;
use App\Services\DataEntry\ScheduleEvaluationService;
use App\Services\PerfectDay\TriggerMetrics;
use App\Services\PerfectDay\OperationsExportClient;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Creates and cancels Perfect Day task instances for every active store, for the
 * store-local today and tomorrow, and marks overdue open ones missed. Idempotent
 * through the unique (template, store, occurrence_key, assignee_key) key. The
 * key of a calendar, open, close or birthday occurrence has no time in it, so an
 * edited trigger or changed store hours move the open instance instead of adding
 * one; shift instances follow their shift. See docs/PERFECT-DAY.md section 2 and 3.
 */
class GenerateTasks extends Command
{
    protected $signature = 'tasks:generate';

    protected $description = 'Generate Perfect Day task instances, cancel released shift tasks, mark overdue ones missed';

    /** follow_up and report_it are created by the API; sensor_out_of_range comes later. */
    private const TYPES = [
        'calendar', 'store_open', 'store_close', 'shift_start', 'shift_end', 'clock_out', 'birthday', 'pos_ready', 'pos_limit', 'deposit_day',
        'interval', 'order_delivery', 'supplier_cutoff',
    ];

    private Carbon $now;

    /** @var array<int, array<string, mixed>> */
    private array $rows = [];

    /** @var array<string, bool> "store|date" => true; "*|date" covers every store */
    private array $busy = [];

    /** @var array<string, Collection> store number => role rows */
    private array $managers = [];

    /** @var array<string, int> store number => ISO deposit weekday (stores without one are left out) */
    private array $depositDays = [];

    /** @var array<string, Collection> store number => supplier schedule rows */
    private array $suppliers = [];

    /** @var array<string, Collection> "store|date" => inventory orders delivered that day */
    private array $orders = [];

    /** A preview: the rows are computed exactly as for a run, never written, and nothing is cancelled. */
    private bool $dryRun = false;

    public function handle(ScheduleEvaluationService $schedule, OperationsExportClient $operations): int
    {
        $this->now = Carbon::now('UTC')->startOfMinute();
        $this->rows = [];
        $this->managers = [];
        $this->orders = [];
        $this->depositDays = StoreCashSetting::query()->whereNotNull('deposit_weekday')->pluck('deposit_weekday', 'store_id')->map(fn ($day) => (int) $day)->all();

        // A template that stays open is an exception that must be resolved: never marked missed.
        TaskInstance::query()
            ->where('status', 'open')
            ->where('due_at', '<', $this->now->copy()->subHours(24))
            ->whereNotIn('template_id', TaskTemplate::withTrashed()->where('stays_open', true)->select('id'))
            ->update(['status' => 'missed', 'updated_at' => $this->now]);

        $stores = Store::query()->where('is_active', true)->get();

        if ($stores->isEmpty()) {
            return self::SUCCESS;
        }

        $triggers = TaskTrigger::query()
            ->with(['template.roles', 'weekDays'])
            ->where('is_active', true)
            ->whereIn('type', self::TYPES)
            ->whereHas('template', fn ($query) => $query->where('is_active', true))
            ->get();

        $this->busy = BusyDay::query()
            ->whereDate('date', '>=', $this->now->copy()->subDays(3)->toDateString())
            ->get()
            ->mapWithKeys(fn (BusyDay $day) => [($day->store_id ?? '*').'|'.$day->date->toDateString() => true])
            ->all();

        [$shifts, $clockOuts] = $this->fetchFeeds($operations, $stores, $triggers);

        $this->suppliers = $triggers->contains(fn (TaskTrigger $t) => $t->type === 'supplier_cutoff')
            ? StoreSupplierSchedule::query()->get()->groupBy('store_id')->all()
            : [];

        $byStore = $triggers->groupBy('store_id');

        foreach ($stores as $store) {
            $storeTriggers = $byStore->get($store->store_number, collect());

            if ($storeTriggers->isEmpty()) {
                continue;
            }

            $today = $this->now->copy()->setTimezone($store->zone())->startOfDay();
            $this->generateForStore($schedule, $store, $storeTriggers, [$today, $today->copy()->addDay()->startOfDay()], $shifts, $clockOuts);
        }

        $this->flush();

        if ($shifts !== null) {
            $this->followShiftChanges($shifts['rows'], $stores->keyBy('store_number'));
            $this->followAbsences($shifts['rows'], $shifts['from'], $shifts['to']);
        }

        return self::SUCCESS;
    }

    /**
     * One shifts call and one clock-outs call for all stores. A failed call is null:
     * that type is skipped this run and nothing is cancelled.
     *
     * @return array{0: array{rows: array, from: Carbon, to: Carbon}|null, 1: array|null}
     */
    private function fetchFeeds(OperationsExportClient $operations, Collection $stores, Collection $triggers): array
    {
        $shifts = null;
        $clockOuts = null;

        if ($triggers->contains(fn (TaskTrigger $t) => in_array($t->type, ['shift_start', 'shift_end'], true))) {
            $from = $this->now->copy()->subHours(2);
            $to = $stores
                ->map(fn (Store $store) => $this->now->copy()->setTimezone($store->zone())->addDay()->endOfDay()->utc())
                ->max()
                ->addDay();

            try {
                $shifts = ['rows' => $operations->shifts($from, $to), 'from' => $from, 'to' => $to];
            } catch (Throwable) {
                $shifts = null;
            }
        }

        if ($triggers->contains(fn (TaskTrigger $t) => $t->type === 'clock_out')) {
            try {
                // A wide window: a missed run or a late segment still gets picked up, and the key keeps it idempotent.
                $clockOuts = $operations->clockOuts($this->now->copy()->subHours(6));
            } catch (Throwable) {
                $clockOuts = null;
            }
        }

        return [$shifts, $clockOuts];
    }

    /**
     * The store's tasks for the given store-local days (a run: today and tomorrow; a preview: the days it
     * shows). Calendar, store-hour, birthday, deposit, interval and delivery tasks are worked out day by day;
     * shift, clock-out and supplier tasks from their feeds over the same days.
     *
     * @param  array<int, Carbon>  $days  store-local day starts, the first one being "today"
     */
    private function generateForStore(
        ScheduleEvaluationService $schedule,
        Store $store,
        Collection $triggers,
        array $days,
        ?array $shifts,
        ?array $clockOuts,
    ): void {
        $zone = $store->zone();
        $today = $days[0];
        $dates = array_map(fn (Carbon $day) => $day->toDateString(), $days);

        foreach ($days as $index => $day) {
            // A plain UTC date for ScheduleEvaluationService, which compares dates, not instants.
            $date = Carbon::parse($day->toDateString());

            foreach ($triggers as $trigger) {
                if (! $schedule->inWindow($trigger, $date)) {
                    continue;
                }

                match ($trigger->type) {
                    'calendar' => $schedule->isDueOnDate($trigger, $date)
                        ? $this->calendar($store, $trigger, $day, $zone)
                        : null,
                    'store_open', 'store_close' => $this->storeHours($store, $trigger, $day),
                    'birthday' => $this->birthdays($store, $trigger, $day, $zone),
                    'pos_ready' => $index === 0 ? $this->posReady($store, $trigger, $day) : null,
                    'pos_limit' => $index === 0 ? $this->posLimit($store, $trigger, $day) : null,
                    'deposit_day' => ($this->depositDays[$store->store_number] ?? null) === $day->isoWeekday()
                        ? $this->calendar($store, $trigger, $day, $zone)
                        : null,
                    'interval' => $this->intervals($store, $trigger, $day, $zone),
                    'order_delivery' => $this->orderDeliveries($store, $trigger, $day, $zone),
                    default => null,
                };
            }
        }

        foreach ($triggers as $trigger) {
            if ($shifts !== null && in_array($trigger->type, ['shift_start', 'shift_end'], true)) {
                $this->shiftRows($schedule, $store, $trigger, $shifts['rows'], $zone, $dates);
            }

            if ($clockOuts !== null && $trigger->type === 'clock_out') {
                $this->clockOutRows($schedule, $store, $trigger, $clockOuts, $zone);
            }

            if ($trigger->type === 'supplier_cutoff') {
                // Counted from each day in turn, so a preview over many days shows every cutoff in them.
                foreach ($this->dryRun ? $days : [$today] as $from) {
                    $this->supplierCutoff($schedule, $store, $trigger, $from, $this->dryRun ? [$from->toDateString()] : $dates, $zone);
                }
            }
        }
    }

    private function calendar(Store $store, TaskTrigger $trigger, Carbon $day, string $zone): void
    {
        [$event, $appears] = self::calendarEvent($trigger, $day, $zone);

        $this->queue($store, $trigger, [
            'source_type' => 'calendar',
            'key' => 'cal:'.$day->toDateString(),
            'event' => $event,
            'date' => $day->toDateString(),
            'appears' => $appears,
            'adjust' => true,
        ]);
    }

    private function storeHours(Store $store, TaskTrigger $trigger, Carbon $day): void
    {
        $isOpen = $trigger->type === 'store_open';
        $event = $this->hours($store, $day)[$isOpen ? 0 : 1];

        if ($event === null) {
            return;
        }

        $this->queue($store, $trigger, [
            'source_type' => $trigger->type,
            'key' => ($isOpen ? 'open:' : 'close:').$day->toDateString(),
            'event' => $event,
            'date' => $day->toDateString(),
            'adjust' => true,
        ]);
    }

    /** The store's opening and closing instants for a store-local day: see Store::hoursOn(). @return array{0: ?Carbon, 1: ?Carbon} */
    private function hours(Store $store, Carbon $day): array
    {
        return $store->hoursOn($day);
    }

    /**
     * A recurring check: one instance per slot, from open + repeat to close, every
     * repeat_minutes. A slot is made once it is due within the next hour, so the
     * store list does not fill with the whole day; later slots follow as time passes.
     */
    private function intervals(Store $store, TaskTrigger $trigger, Carbon $day, string $zone): void
    {
        [$open, $close] = $this->hours($store, $day);
        $step = (int) $trigger->repeat_minutes;

        if ($open === null || $close === null || $step < 5) {
            return;
        }

        // Every slot of the day exists from the start (the store list shows one once it appears, or all of
        // them with include_upcoming), so the day's strip of checks reads from one list.
        for ($slot = $open->copy()->addMinutes($step); $slot->lte($close); $slot->addMinutes($step)) {
            $this->queue($store, $trigger, [
                'source_type' => 'interval',
                'key' => 'int:'.$day->toDateString().':'.$slot->copy()->setTimezone($zone)->format('Hi'),
                'event' => $slot->copy(),
                'date' => $day->toDateString(),
                'adjust' => true,
            ]);
        }
    }

    /**
     * One receiving task per inventory order delivered on the store-local day, due
     * at closing (23:59 store-local without hours). A supplier on the trigger keeps
     * only the vendors whose name contains it.
     */
    private function orderDeliveries(Store $store, TaskTrigger $trigger, Carbon $day, string $zone): void
    {
        $date = $day->toDateString();
        $orders = $this->orders["{$store->store_number}|{$date}"] ??= InventoryOrder::query()
            ->where('store_number', $store->store_number)
            ->whereDate('delivery_date', $date)
            ->orderBy('id')
            ->get();

        $event = $this->hours($store, $day)[1] ?? Carbon::parse("{$date} 23:59:00", $zone)->utc();

        foreach ($orders as $order) {
            if ($trigger->supplier !== null && $trigger->supplier !== '' && ! Str::contains(Str::lower($order->vendor_name), Str::lower($trigger->supplier))) {
                continue;
            }

            $this->queue($store, $trigger, [
                'source_type' => 'order',
                'source_ref' => $order->invoice_no,
                'key' => "order:{$order->id}",
                'event' => $event->copy(),
                'date' => $date,
                'employee_name' => $order->vendor_name,
                'adjust' => true,
            ]);
        }
    }

    /**
     * The task before a supplier's order cutoff. The trigger names a family (pepsi:
     * PepsiCo or G&J, blueline); the next cutoff is the schedule's one-off date, or
     * the next date with its weekday, at its time in the store's zone, counting from
     * the start of today. Made when the due date is today or tomorrow. When the
     * schedule changed, an open instance for a cutoff that is still ahead but is no
     * longer the next one is cancelled (and one this run cancelled earlier comes back
     * when its cutoff is the next again); the new cutoff gets its own instance.
     *
     * @param  array<int, string>  $dates  store-local today and tomorrow
     */
    private function supplierCutoff(
        ScheduleEvaluationService $schedule,
        Store $store,
        TaskTrigger $trigger,
        Carbon $today,
        array $dates,
        string $zone,
    ): void {
        $family = (string) $trigger->supplier;
        $rows = collect($this->suppliers[$store->store_number] ?? [])
            ->whereIn('supplier', StoreSupplierSchedule::FAMILIES[$family] ?? []);
        $keys = [];

        foreach ($rows as $row) {
            $cutoffDate = $this->nextCutoffDate($row, $today);
            $key = "cutoff:{$family}:{$cutoffDate}";
            $keys[] = $key;

            $event = Carbon::parse("{$cutoffDate} {$row->cutoff_time}", $zone)->utc();
            $dueDate = $event->copy()->addMinutes($trigger->offset_minutes)->setTimezone($zone)->toDateString();

            if (! in_array($dueDate, $dates, true) || ! $schedule->inWindow($trigger, Carbon::parse($dueDate))) {
                continue;
            }

            $this->queue($store, $trigger, [
                'source_type' => 'supplier',
                'source_ref' => $cutoffDate,
                'key' => $key,
                'event' => $event,
                'date' => $dueDate,
                'employee_name' => $row->label(),
                'adjust' => true,
            ]);
        }

        if ($this->dryRun) {
            return;
        }

        $open = TaskInstance::query()
            ->where('template_id', $trigger->template_id)
            ->where('store_id', $store->store_number)
            ->where('source_type', 'supplier')
            ->where('occurrence_key', 'like', "cutoff:{$family}:%")
            ->where('source_ref', '>=', $today->toDateString());

        (clone $open)->where('status', 'open')->whereNotIn('occurrence_key', $keys)
            ->update(['status' => 'cancelled', 'cancelled_at' => $this->now, 'updated_at' => $this->now]);

        (clone $open)->where('status', 'cancelled')->whereNull('cancelled_by_user_id')->whereIn('occurrence_key', $keys)
            ->where('due_at', '>=', $this->now->copy()->subHours(24))
            ->update(['status' => 'open', 'cancelled_at' => null, 'snoozed_until' => null, 'updated_at' => $this->now]);
    }

    /** The one-off date while it is today or later, else the next date (today counts) on the cutoff weekday. */
    private function nextCutoffDate(StoreSupplierSchedule $row, Carbon $today): string
    {
        if ($row->next_cutoff_on !== null && $row->next_cutoff_on->toDateString() >= $today->toDateString()) {
            return $row->next_cutoff_on->toDateString();
        }

        $date = Carbon::parse($today->toDateString());

        return $date->addDays(($row->cutoff_weekday - $date->isoWeekday() + 7) % 7)->toDateString();
    }

    private function birthdays(Store $store, TaskTrigger $trigger, Carbon $day, string $zone): void
    {
        $employees = Employee::query()
            ->where('store_id', $store->store_number)
            ->where('active', true)
            ->whereMonth('birth_date', $day->month)
            ->whereDay('birth_date', $day->day)
            ->get();

        // A day event, like a calendar task: it shows from the start of the store-local birthday (earlier by
        // appear_before_minutes) and is due at the due day, time and zone.
        [$event, $appears] = self::calendarEvent($trigger, $day, $zone);

        foreach ($employees as $employee) {
            $this->queue($store, $trigger, [
                'source_type' => 'birthday',
                'key' => "bday:{$employee->id}:{$day->year}",
                'event' => $event,
                'appears' => $appears,
                'date' => $day->toDateString(),
                'employee_id' => $employee->id,
                'employee_name' => trim("{$employee->first_name} {$employee->last_name}"),
                'adjust' => true,
            ]);
        }
    }

    /** Yesterday's POS numbers have landed: the event is the minute the row is first seen. */
    private function posReady(Store $store, TaskTrigger $trigger, Carbon $today): void
    {
        $yesterday = $today->copy()->subDay()->toDateString();

        $landed = DailyStoreSummary::query()
            ->where('franchise_store', $store->store_number)
            ->whereDate('business_date', $yesterday)
            ->exists();

        if (! $landed) {
            return;
        }

        $this->queue($store, $trigger, [
            'source_type' => 'pos',
            'source_ref' => $yesterday,
            'key' => "pos:{$yesterday}",
            'event' => $this->now->copy(),
            'date' => $today->toDateString(),
        ]);
    }

    /**
     * Like pos_ready, once yesterday's daily summary has landed: a task only when yesterday's number missed
     * the trigger's limit. Not landed yet: try again next run. Landed but no number (no sales, no portal
     * orders): nothing. Keyed by metric and day, so saving the triggers again never makes a second one.
     */
    private function posLimit(Store $store, TaskTrigger $trigger, Carbon $today): void
    {
        if ($trigger->metric === null || $trigger->comparison === null || $trigger->limit_value === null) {
            return;
        }

        $yesterday = $today->copy()->subDay()->toDateString();
        $values = app(TriggerMetrics::class)->values($store->store_number, $trigger->metric, [$yesterday]);

        if (! array_key_exists($yesterday, $values) || $values[$yesterday] === null
            || ! TriggerMetrics::missed($values[$yesterday], $trigger->comparison, (float) $trigger->limit_value)) {
            return;
        }

        $this->queue($store, $trigger, [
            'source_type' => 'pos_limit',
            'source_ref' => $yesterday,
            'key' => "pos_limit:{$trigger->metric}:{$yesterday}",
            'event' => $this->now->copy(),
            'date' => $today->toDateString(),
            'limit' => [
                'limit_metric' => $trigger->metric,
                'limit_comparison' => $trigger->comparison,
                'limit_value' => (float) $trigger->limit_value,
                'limit_actual' => $values[$yesterday],
            ],
        ]);
    }

    private function shiftRows(
        ScheduleEvaluationService $schedule,
        Store $store,
        TaskTrigger $trigger,
        array $rows,
        string $zone,
        array $dates,
    ): void {
        $isStart = $trigger->type === 'shift_start';

        foreach ($rows as $row) {
            if ($row['store_number'] !== $store->store_number || $this->absence($row) !== null) {
                continue;
            }

            $event = Carbon::parse($row[$isStart ? 'starts_at_utc' : 'ends_at_utc'], 'UTC')->utc();
            $date = $event->copy()->setTimezone($zone)->toDateString();

            if (! in_array($date, $dates, true) || ! $schedule->inWindow($trigger, Carbon::parse($date))) {
                continue;
            }

            $this->queue($store, $trigger, [
                'source_type' => 'shift',
                'source_ref' => (string) $row['assignment_id'],
                'key' => "shift:{$row['assignment_id']}".($isStart ? '' : ':end'),
                'event' => $event,
                'date' => $date,
                'employee_id' => $row['employee_id'],
                'employee_name' => $row['employee_name'],
            ]);
        }
    }

    private function clockOutRows(
        ScheduleEvaluationService $schedule,
        Store $store,
        TaskTrigger $trigger,
        array $rows,
        string $zone,
    ): void {
        foreach ($rows as $row) {
            if ($row['store_number'] !== $store->store_number) {
                continue;
            }

            $event = Carbon::parse($row['ends_at_utc'], 'UTC')->utc();
            $date = $event->copy()->setTimezone($zone)->toDateString();

            if (! $schedule->inWindow($trigger, Carbon::parse($date))) {
                continue;
            }

            $this->queue($store, $trigger, [
                'source_type' => 'clock_out',
                'source_ref' => (string) $row['segment_id'],
                'key' => "clock:{$row['segment_id']}",
                'event' => $event,
                'date' => $date,
                'employee_id' => $row['employee_id'],
                'employee_name' => $row['employee_name'],
            ]);
        }
    }

    /**
     * Applies busy days, computes due / appears / late, fans out by fill_mode and
     * buffers the rows. $o: source_type, key, event (UTC), date, and optionally
     * source_ref, appears, employee_id, employee_name, adjust (an existing open
     * instance takes the computed times when they differ; see flush()).
     */
    private function queue(Store $store, TaskTrigger $trigger, array $o): void
    {
        $isBusy = isset($this->busy["{$store->store_number}|{$o['date']}"]) || isset($this->busy["*|{$o['date']}"]);

        if (($trigger->busy_days === 'only' && ! $isBusy) || ($trigger->busy_days === 'skip' && $isBusy)) {
            return;
        }

        $due = $o['event']->copy()->utc()->addMinutes($trigger->offset_minutes);
        $appears = $o['appears'] ?? $due->copy()->subMinutes($trigger->appear_before_minutes);
        $late = $trigger->late_after_minutes === null ? null : $due->copy()->addMinutes($trigger->late_after_minutes);

        foreach ($this->assignees($store, $trigger) as $userId) {
            $this->rows[] = [
                'template_id' => $trigger->template_id,
                'store_id' => $store->store_number,
                'business_date' => $o['date'],
                'trigger_id' => $trigger->id,
                'source_type' => $o['source_type'],
                'source_ref' => $o['source_ref'] ?? null,
                'occurrence_key' => Str::limit($o['key'], 120, ''),
                'assignee_key' => $userId,
                'assigned_user_id' => $userId ?: null,
                'subject_employee_id' => $o['employee_id'] ?? null,
                'subject_name' => $o['employee_name'] ?? null,
                'appears_at' => $appears->format('Y-m-d H:i:s'),
                'due_at' => $due->format('Y-m-d H:i:s'),
                'late_at' => $late?->format('Y-m-d H:i:s'),
                // What a pos_limit task was made with; every row carries the keys so a chunk inserts as one.
                ...($o['limit'] ?? ['limit_metric' => null, 'limit_comparison' => null, 'limit_value' => null, 'limit_actual' => null]),
                'status' => 'open',
                'created_at' => $this->now->format('Y-m-d H:i:s'),
                'updated_at' => $this->now->format('Y-m-d H:i:s'),
                '_adjust' => (bool) ($o['adjust'] ?? false),
            ];
        }

        if (count($this->rows) >= 500 && ! $this->dryRun) {
            $this->flush();
        }
    }

    /** @return array<int, int> user ids, or [0] for one store-wide instance */
    private function assignees(Store $store, TaskTrigger $trigger): array
    {
        if ($trigger->template->fill_mode !== 'each_manager') {
            return [0]; // store_once, and shift_owner until manager shifts exist
        }

        $this->managers[$store->store_number] ??= UserStoreRole::query()
            ->where('active', true)
            ->where('store_id', $store->store_number)
            ->get(['user_id', 'role_name']);

        $roles = $trigger->template->roles->pluck('role_name')->all();

        return $this->managers[$store->store_number]
            ->whereIn('role_name', $roles)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    private function flush(): void
    {
        foreach (array_chunk($this->rows, 200) as $chunk) {
            TaskInstance::query()->insertOrIgnore(array_map(fn (array $row) => Arr::except($row, '_adjust'), $chunk));

            $this->adjustTimes(array_filter($chunk, fn (array $row) => $row['_adjust']));
        }

        $this->rows = [];
    }

    /**
     * An open instance that already exists under the same key takes the freshly
     * computed times when they differ (trigger edited, store hours changed).
     * Done, skipped, missed and cancelled ones are left alone.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function adjustTimes(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $identity = fn ($r) => $r['template_id'].'|'.$r['store_id'].'|'.$r['occurrence_key'].'|'.$r['assignee_key'];
        $wanted = [];

        foreach ($rows as $row) {
            $wanted[$identity($row)] = $row;
        }

        $existing = TaskInstance::query()
            ->where('status', 'open')
            ->whereIn('template_id', array_unique(array_column($rows, 'template_id')))
            ->whereIn('store_id', array_unique(array_column($rows, 'store_id')))
            ->whereIn('occurrence_key', array_unique(array_column($rows, 'occurrence_key')))
            ->get();

        foreach ($existing as $instance) {
            $row = $wanted[$identity($instance->getAttributes())] ?? null;

            if ($row === null) {
                continue;
            }

            $times = Arr::only($row, ['appears_at', 'due_at', 'late_at']);

            if ($this->sameTimes($instance, $times)) {
                continue;
            }

            $instance->update($times);
        }
    }

    /** @param array{appears_at: string, due_at: string, late_at: ?string} $times */
    private function sameTimes(TaskInstance $instance, array $times): bool
    {
        $fmt = fn (?Carbon $date) => $date?->copy()->utc()->format('Y-m-d H:i:s');

        return $fmt($instance->appears_at) === $times['appears_at']
            && $fmt($instance->due_at) === $times['due_at']
            && $fmt($instance->late_at) === $times['late_at'];
    }

    /**
     * Shift tasks follow their shift. For every assignment the feed returns as
     * assigned: an open instance takes the recomputed due / appears / late (and
     * business date) when the shift moved or the trigger changed, and an instance
     * this generator cancelled earlier (the call-off was undone) is opened again.
     * An instance that is already more than 24 h overdue is not brought back.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  Collection<string, Store>  $stores  by store number
     */
    private function followShiftChanges(array $rows, Collection $stores): void
    {
        $assigned = [];

        foreach ($rows as $row) {
            if ($this->absence($row) === null) {
                $assigned[(string) $row['assignment_id']] = $row;
            }
        }

        $triggers = [];
        $threshold = $this->now->copy()->subHours(24);

        foreach (array_chunk(array_keys($assigned), 500) as $refs) {
            $instances = TaskInstance::query()
                ->with('trigger')
                ->where('source_type', 'shift')
                ->whereIn('status', ['open', 'cancelled'])
                ->whereIn('source_ref', $refs)
                ->get();

            foreach ($instances as $instance) {
                $row = $assigned[(string) $instance->source_ref];
                $store = $stores->get($instance->store_id);
                $isEnd = str_ends_with($instance->occurrence_key, ':end');

                if ($store === null || $row['store_number'] !== $instance->store_id) {
                    continue;
                }

                $type = $isEnd ? 'shift_end' : 'shift_start';
                // The trigger was replaced (trigger_id nulled): find its successor.
                $lookup = "{$instance->template_id}|{$instance->store_id}|{$type}";
                $trigger = $instance->trigger;

                if ($trigger === null) {
                    $triggers[$lookup] ??= TaskTrigger::query()
                        ->where('template_id', $instance->template_id)
                        ->where('store_id', $instance->store_id)
                        ->where('type', $type)
                        ->orderByDesc('is_active')
                        ->orderBy('id')
                        ->first();
                    $trigger = $triggers[$lookup];
                }

                if ($trigger === null) {
                    continue;
                }

                $event = Carbon::parse($row[$isEnd ? 'ends_at_utc' : 'starts_at_utc'], 'UTC')->utc();
                $due = $event->copy()->addMinutes($trigger->offset_minutes);
                $changes = [
                    'business_date' => $event->copy()->setTimezone($store->zone())->toDateString(),
                    'appears_at' => $due->copy()->subMinutes($trigger->appear_before_minutes)->format('Y-m-d H:i:s'),
                    'due_at' => $due->format('Y-m-d H:i:s'),
                    'late_at' => $trigger->late_after_minutes === null
                        ? null
                        : $due->copy()->addMinutes($trigger->late_after_minutes)->format('Y-m-d H:i:s'),
                ];

                if ($instance->status === 'cancelled') {
                    if ($due->lt($threshold)) {
                        continue;
                    }

                    $changes += ['status' => 'open', 'snoozed_until' => null, 'cancelled_at' => null, 'cancel_reason' => null];
                } elseif (
                    $instance->business_date->toDateString() === $changes['business_date']
                    && $this->sameTimes($instance, $changes)
                ) {
                    continue;
                }

                $instance->update($changes);
            }
        }
    }

    /**
     * Why the employee is not coming to this shift, in words for the store, or null when they are: a
     * released assignment is a call-off; an assigned one with an absence reason is a no-show or an
     * absence recorded on the actual shift. Recorded anywhere (a task choice, the "called off" report,
     * the scheduling screens), it reaches the tasks through this feed.
     */
    private function absence(array $row): ?string
    {
        $reason = trim((string) ($row['absence_reason'] ?? ''));

        if (($row['assignment_status'] ?? null) !== 'assigned') {
            return 'Called off'.($reason !== '' ? " ({$reason})" : '').': recorded in the schedule.';
        }

        if ($reason === '') {
            return null;
        }

        return (strcasecmp($reason, 'No call no show') === 0 ? 'No call, no show' : "Absent ({$reason})").': recorded in the schedule.';
    }

    /**
     * The open tasks about a shift the employee is not coming to stop nagging. Every open shift task of
     * that assignment, and every follow-up it opened (call the employee…), is closed: one somebody
     * already answered is done (the call-off or no-show was recorded on it), the others are cancelled
     * with the reason. A shift that disappeared from the schedule (inside the fetched window) cancels its
     * unanswered tasks too. A cancelled task comes back when the call-off is undone (followShiftChanges).
     */
    private function followAbsences(array $rows, Carbon $from, Carbon $to): void
    {
        $active = [];
        $absent = [];

        foreach ($rows as $row) {
            $why = $this->absence($row);
            $why === null ? $active[(string) $row['assignment_id']] = true : $absent[(string) $row['assignment_id']] = $why;
        }

        foreach (array_chunk(array_keys($absent), 500) as $refs) {
            $instances = TaskInstance::query()
                ->with(['results' => fn ($results) => $results->current()->orderByDesc('id')])
                ->where('status', 'open')
                ->whereIn('source_type', ['shift', 'follow_up'])
                ->whereIn('source_ref', array_map('strval', $refs))
                ->get();

            foreach ($instances as $instance) {
                $answered = $instance->results->first();

                $instance->update($answered
                    ? ['status' => 'done', 'completed_by_user_id' => $answered->user_id, 'completed_at' => $this->now, 'snoozed_until' => null]
                    : ['status' => 'cancelled', 'cancelled_at' => $this->now, 'cancel_reason' => $absent[(string) $instance->source_ref]]);
            }
        }

        // A shift that is gone: only when its event lies inside the window the feed covered; an answered task stays.
        $gone = TaskInstance::query()
            ->with('trigger:id,offset_minutes')
            ->where('status', 'open')
            ->where('source_type', 'shift')
            ->whereDoesntHave('results', fn ($results) => $results->current())
            ->get(['id', 'source_ref', 'due_at', 'trigger_id'])
            ->filter(function (TaskInstance $instance) use ($active, $absent, $from, $to) {
                $ref = (string) $instance->source_ref;

                if (isset($active[$ref]) || isset($absent[$ref])) {
                    return false;
                }

                $event = $instance->due_at->copy()->subMinutes($instance->trigger?->offset_minutes ?? 0);

                return $event->betweenIncluded($from, $to);
            })
            ->pluck('id');

        foreach ($gone->chunk(500) as $ids) {
            TaskInstance::query()->whereIn('id', $ids->all())->update([
                'status' => 'cancelled', 'cancelled_at' => $this->now, 'updated_at' => $this->now,
                'cancel_reason' => 'The shift is no longer in the schedule.',
            ]);
        }
    }

    /**
     * A calendar-style task on a store-local day: its event (the due time before offset_minutes) and when it
     * appears (the start of the store-local day, earlier by appear_before_minutes). The trigger checks on
     * save use the same two times, so "due before it appears" is judged exactly as the generator makes it.
     *
     * @return array{0: Carbon, 1: Carbon} event, appears (UTC)
     */
    public static function calendarEvent(TaskTrigger $trigger, Carbon $day, string $zone): array
    {
        return [
            self::dayDue($trigger, $day, $zone),
            Carbon::parse($day->toDateString(), $zone)->utc()->subMinutes((int) $trigger->appear_before_minutes),
        ];
    }

    /** Calendar-style due: local date + due_day_offset at due_time in due_zone (none = 23:59 store-local). */
    private static function dayDue(TaskTrigger $trigger, Carbon $day, string $storeZone): Carbon
    {
        $date = $day->copy()->addDays($trigger->due_day_offset)->toDateString();

        if ($trigger->due_time === null) {
            return Carbon::parse("{$date} 23:59:00", $storeZone)->utc();
        }

        $zone = in_array($trigger->due_zone, [null, '', 'store'], true) ? $storeZone : $trigger->due_zone;

        return Carbon::parse("{$date} {$trigger->due_time}", $zone)->utc();
    }

    /**
     * What the generator would make for one trigger (saved or a draft) at one store over $days store-local
     * days from $from, worked out by the same code as a run and written nowhere: the rows queue() builds, in
     * due order, one per occurrence (an each_manager task is shown once). The shift and clock-out feeds are
     * passed in (null: not read). Used by the editor's schedule preview.
     *
     * @return array<int, array<string, mixed>>
     */
    public function preview(TaskTrigger $trigger, Store $store, Carbon $from, int $days, ?array $shifts, ?array $clockOuts): array
    {
        $this->dryRun = true;
        $this->now = Carbon::now('UTC')->startOfMinute();
        $this->rows = [];
        $this->managers = [];
        $this->orders = [];
        $this->depositDays = StoreCashSetting::query()->whereNotNull('deposit_weekday')->pluck('deposit_weekday', 'store_id')->map(fn ($day) => (int) $day)->all();
        $this->suppliers = StoreSupplierSchedule::query()->where('store_id', $store->store_number)->get()->groupBy('store_id')->all();

        $start = Carbon::parse($from->toDateString(), $store->zone())->startOfDay();
        $dayList = array_map(fn (int $i) => $start->copy()->addDays($i), range(0, max(1, $days) - 1));

        $this->busy = BusyDay::query()
            ->whereDate('date', '>=', $start->toDateString())
            ->whereDate('date', '<=', end($dayList)->toDateString())
            ->get()
            ->mapWithKeys(fn (BusyDay $day) => [($day->store_id ?? '*').'|'.$day->date->toDateString() => true])
            ->all();

        $this->generateForStore(app(ScheduleEvaluationService::class), $store, collect([$trigger]), $dayList, $shifts, $clockOuts);

        return collect($this->rows)
            ->unique('occurrence_key')
            ->sortBy([['due_at', 'asc'], ['occurrence_key', 'asc']])
            ->values()
            ->all();
    }
}
