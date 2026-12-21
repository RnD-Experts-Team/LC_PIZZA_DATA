<?php

namespace App\Http\Controllers\API\PerfectDay;

use App\Console\Commands\GenerateTasks;
use App\Http\Controllers\Controller;
use App\Http\Requests\PerfectDay\PreviewTriggerRequest;
use App\Http\Requests\PerfectDay\ReplaceTriggersRequest;
use App\Models\PerfectDay\StoreSupplierSchedule;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTrigger;
use App\Models\PerfectDay\TaskTriggerWeekDay;
use App\Models\Store;
use App\Services\PerfectDay\OperationsExportClient;
use App\Services\PerfectDay\TriggerMetrics;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Head side: when a template fires, per store (docs/PERFECT-DAY.md §4).
 */
class TaskTriggerController extends Controller
{
    private const FIELDS = [
        'type', 'offset_minutes', 'appear_before_minutes', 'late_after_minutes', 'frequency_type', 'interval',
        'month_day', 'week_of_month', 'week_day', 'year_month', 'due_time', 'due_day_offset', 'due_zone',
        'repeat_minutes', 'supplier', 'metric', 'comparison', 'limit_value', 'busy_days', 'starts_at', 'ends_at', 'is_active',
    ];

    /** GET /engine/task-templates/{id}/triggers */
    public function index(int $id): JsonResponse
    {
        return response()->json($this->list(TaskTemplate::withTrashed()->findOrFail($id)));
    }

    /** PUT /engine/task-templates/{id}/triggers: replaces them all, one row per store. */
    public function replace(ReplaceTriggersRequest $request, int $id): JsonResponse
    {
        $template = TaskTemplate::query()->findOrFail($id);

        DB::transaction(function () use ($template, $request) {
            $template->triggers()->delete();

            $triggers = $request->validated('triggers');
            ksort($triggers);

            foreach ($triggers as $data) {
                foreach (array_unique($data['store_ids']) as $storeId) {
                    $trigger = $template->triggers()->create(Arr::only($data, self::FIELDS) + ['store_id' => $storeId]);

                    $trigger->weekDays()->createMany(
                        collect($data['week_days'] ?? [])->unique()->map(fn ($day) => ['iso_day' => $day])->values()->all()
                    );
                }
            }
        });

        return response()->json($this->list($template));
    }

    /**
     * POST /engine/task-templates/{id}/triggers/preview: what one trigger (saved or a draft) makes at one
     * store, computed by the generator itself (GenerateTasks::preview), never a copy of its rules. Answers the
     * next occurrences in store time and Damascus time, one plain sentence, what the trigger depends on (with
     * real upcoming examples where there is data) and warnings.
     */
    public function preview(PreviewTriggerRequest $request, int $id, GenerateTasks $generator, OperationsExportClient $operations): JsonResponse
    {
        $template = TaskTemplate::withTrashed()->with('roles')->findOrFail($id);
        $v = $request->validated();
        $store = Store::query()->where('store_number', $v['store_id'])->first();

        if ($store === null) {
            throw ValidationException::withMessages(['store_id' => ['No such store.']]);
        }

        $t = $v['trigger'];
        $zone = $store->zone();
        $from = Carbon::parse($v['from'] ?? now($zone)->toDateString(), $zone)->startOfDay();
        $count = (int) ($v['count'] ?? 5);

        $trigger = new TaskTrigger(Arr::only($t, self::FIELDS) + [
            'offset_minutes' => 0, 'appear_before_minutes' => 0, 'interval' => 1, 'due_day_offset' => 0,
            'due_zone' => 'store', 'busy_days' => 'any', 'is_active' => true,
            'starts_at' => $t['starts_at'] ?? $from->toDateString(),
        ]);
        $trigger->id = null;
        $trigger->template_id = $template->id;
        $trigger->store_id = $store->store_number;
        $trigger->setRelation('template', $template);
        $trigger->setRelation('weekDays', collect($t['week_days'] ?? [])->unique()->sort()->values()->map(fn ($day) => new TaskTriggerWeekDay(['iso_day' => (int) $day])));

        $warnings = [];
        $type = $trigger->type;

        if (! $store->hasZone()) {
            $warnings[] = ['code' => 'no_timezone', 'message' => "{$store->store_number} has no time zone set, so New York time is used."];
        }

        if (isset($t['store_ids']) && ! in_array($store->store_number, $t['store_ids'], true)) {
            $warnings[] = ['code' => 'store_not_in_trigger', 'message' => "{$store->store_number} is not one of the stores this trigger is for: nothing is made there."];
        }

        [$open, $close] = $store->hoursOn($from);

        if (in_array($type, ['store_open', 'store_close', 'interval'], true) && ($open === null || ($type !== 'store_open' && $close === null))) {
            $warnings[] = ['code' => 'no_hours', 'message' => "{$store->store_number} has no opening hours set, so this task is never made there."];
        }

        if ($type === 'deposit_day' && $store->cashSettings?->deposit_weekday === null) {
            $warnings[] = ['code' => 'no_deposit_weekday', 'message' => "{$store->store_number} has no bank deposit weekday in its cash settings, so this task is never made there."];
        }

        if ($type === 'supplier_cutoff' && ! StoreSupplierSchedule::query()->where('store_id', $store->store_number)->whereIn('supplier', StoreSupplierSchedule::FAMILIES[$trigger->supplier] ?? [])->exists()) {
            $warnings[] = ['code' => 'no_supplier_schedule', 'message' => "{$store->store_number} has no {$this->familyLabel($trigger->supplier)} schedule (order deadline), so this task is never made there."];
        }

        if (! $trigger->is_active) {
            $warnings[] = ['code' => 'inactive', 'message' => 'This trigger is switched off: it makes nothing.'];
        }

        // The shift and clock-out feeds, read like a run, over the days shown.
        $days = match ($type) {
            'calendar', 'deposit_day', 'birthday', 'supplier_cutoff' => 400,
            'shift_start', 'shift_end' => 7,
            default => 14,
        };
        $shifts = null;
        $clockOuts = null;

        if (in_array($type, ['shift_start', 'shift_end'], true)) {
            $to = $from->copy()->addDays($days)->utc();

            try {
                $shifts = ['rows' => $operations->shifts($from->copy()->utc(), $to), 'from' => $from->copy()->utc(), 'to' => $to];
            } catch (\Throwable) {
                $warnings[] = ['code' => 'feed_unreachable', 'message' => 'The schedule (OperationsPizza) could not be read, so no real shifts are shown.'];
            }
        }

        if ($type === 'clock_out') {
            try {
                $clockOuts = $operations->clockOuts(now()->subHours(6));
            } catch (\Throwable) {
                $warnings[] = ['code' => 'feed_unreachable', 'message' => 'Clock-outs (OperationsPizza) could not be read, so no real examples are shown.'];
            }
        }

        $rows = in_array($type, ['follow_up', 'report_it', 'sensor_out_of_range'], true)
            ? []
            : $generator->preview($trigger, $store, $from, $days, $shifts, $clockOuts);

        $bornLate = collect($rows)->first(fn ($row) => $row['due_at'] < $row['appears_at']);

        if ($bornLate !== null) {
            $warnings[] = ['code' => 'born_late', 'message' => 'Due before it appears ('.$this->at($bornLate['due_at'], $zone)['store_label'].' store time is before '.$this->at($bornLate['appears_at'], $zone)['store_label'].'): it would be late the moment it shows. Set "due after" to 1 day, or choose a later due time.'];
        }

        $occurrences = collect($rows)->take($count)->map(fn ($row) => [
            'business_date' => $row['business_date'],
            'subject' => $row['subject_name'],
            'appears' => $this->at($row['appears_at'], $zone),
            'due' => $this->at($row['due_at'], $zone),
            'late' => $row['late_at'] === null ? null : $this->at($row['late_at'], $zone),
        ])->values()->all();

        $alreadySaid = array_intersect(array_column($warnings, 'code'), ['no_hours', 'no_deposit_weekday', 'no_supplier_schedule', 'inactive', 'store_not_in_trigger']) !== [];

        if ($occurrences === [] && ! $alreadySaid && ! in_array($type, ['follow_up', 'report_it', 'sensor_out_of_range', 'pos_ready', 'pos_limit', 'clock_out', 'shift_start', 'shift_end', 'order_delivery', 'birthday'], true)) {
            $warnings[] = ['code' => 'nothing_ahead', 'message' => "Nothing is made at {$store->store_number} in the next {$days} days with these settings."];
        }

        return response()->json([
            'store' => [
                'store_id' => $store->store_number,
                'name' => $store->name,
                'timezone' => $zone,
                'timezone_set' => $store->hasZone(),
                'opens' => $open?->copy()->setTimezone($zone)->format('g:i A'),
                'closes' => $close?->copy()->setTimezone($zone)->format('g:i A'),
            ],
            'sentence' => $this->sentence($trigger, $store, $rows[0] ?? null),
            'depends_on' => $this->dependsOn($trigger, $store, $rows),
            'occurrences' => $occurrences,
            'warnings' => $warnings,
        ] + ($type === 'pos_limit' ? ['limit_history' => $this->limitHistory($trigger, $store, $from)] : []));
    }

    /** An instant as the preview shows it: UTC, store time and Damascus time, with short labels. @return array<string, string> */
    private function at(string $utc, string $zone): array
    {
        $at = Carbon::parse($utc, 'UTC');
        $local = $at->copy()->setTimezone($zone);
        $damascus = $at->copy()->setTimezone('Asia/Damascus');

        return [
            'utc' => $at->toIso8601ZuluString(),
            'store' => $local->format('Y-m-d H:i'),
            'store_label' => $local->format('D M j, g:i A'),
            'damascus' => $damascus->format('Y-m-d H:i'),
            'damascus_label' => $damascus->format('D M j, g:i A'),
        ];
    }

    private const DAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    private const MONTHS = [1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April', 5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August', 9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December'];

    /** One plain sentence: when it happens, when it shows, when it is due (store and Damascus time) and when it turns late. */
    private function sentence(TaskTrigger $t, Store $store, ?array $first): string
    {
        $city = str_replace('_', ' ', Str::afterLast($store->zone(), '/'));
        $when = match ($t->type) {
            'calendar' => $this->calendarWhen($t),
            'store_open' => 'Every day when the store opens'.$this->offset($t->offset_minutes, 'opening'),
            'store_close' => 'Every day when the store closes'.$this->offset($t->offset_minutes, 'closing'),
            'interval' => "Every {$t->repeat_minutes} minutes while the store is open (from opening + {$t->repeat_minutes} minutes up to closing)",
            'shift_start' => 'For every published shift in Scheduling (OperationsPizza)'.$this->offset($t->offset_minutes, 'the shift starts'),
            'shift_end' => 'For every published shift in Scheduling (OperationsPizza)'.$this->offset($t->offset_minutes, 'the shift ends'),
            'clock_out' => 'Each time an employee clocks out'.$this->offset($t->offset_minutes, 'the clock-out'),
            'birthday' => "On each active employee's birthday",
            'pos_ready' => 'Once a day, when yesterday\'s Gateway data arrives',
            'pos_limit' => 'Every morning when yesterday\'s data arrives: a task if '.$this->limitPhrase($t),
            'deposit_day' => 'Every week on the store\'s bank deposit day'.($store->cashSettings?->deposit_weekday ? ' ('.self::DAYS[$store->cashSettings->deposit_weekday].', from its cash settings)' : ' (set in its cash settings)'),
            'order_delivery' => 'For every order delivered to the store (Altametrics orders), due at closing on the delivery day'.(filled($t->supplier) ? ", only {$t->supplier}" : ''),
            'supplier_cutoff' => $this->duration(abs((int) $t->offset_minutes)).' before the store\'s '.$this->familyLabel($t->supplier).' order deadline (its supplier schedule)',
            'follow_up' => 'Opened by a choice in another task that names this one, for the same store and day',
            'report_it' => 'Filed by the store from "Something happened"',
            'sensor_out_of_range' => 'When a sensor goes out of range (not connected yet: nothing is made)',
            default => 'When its event happens',
        };

        $busy = match ($t->busy_days) {
            'only' => ', only on busy days',
            'skip' => ', not on busy days',
            default => '',
        };

        $sentence = $when.$busy.'.';

        if ($first !== null) {
            $appears = $this->at($first['appears_at'], $store->zone());
            $due = $this->at($first['due_at'], $store->zone());
            $damascusDue = $t->due_zone === 'Asia/Damascus';
            $sentence .= ' Shows '.$this->clock($appears['store_label']).' store time.';
            $sentence .= $damascusDue
                ? ' Due '.$this->clock($due['damascus_label'])." Damascus ({$this->clock($due['store_label'])} {$city})."
                : ' Due '.$this->clock($due['store_label'])." {$city} ({$this->clock($due['damascus_label'])} Damascus).";
        }

        $sentence .= $t->late_after_minutes === null
            ? ' Never late; missed 24 hours after it is due.'
            : ($t->late_after_minutes === 0 ? ' Late as soon as it is due.' : ' Late '.$this->duration((int) $t->late_after_minutes).' after.');

        return $sentence;
    }

    /** "Over/short is beyond ±$5.00", "Waste % of sales is above 2%". */
    private function limitPhrase(TaskTrigger $t): string
    {
        if ($t->metric === null || $t->limit_value === null) {
            return 'its number missed its limit';
        }

        $limit = $this->limitAmount($t->metric, (float) $t->limit_value);

        return TriggerMetrics::label($t->metric).' is '.match ($t->comparison) {
            'below' => "below {$limit}",
            'either_way' => "beyond ±{$limit}",
            default => "above {$limit}",
        };
    }

    private function limitAmount(string $metric, float $value): string
    {
        $plain = rtrim(rtrim(number_format(abs($value), 2, '.', ','), '0'), '.');

        return match (TriggerMetrics::unit($metric)) {
            'money' => ($value < 0 ? '-' : '').'$'.number_format(abs($value), 2, '.', ','),
            'percent' => ($value < 0 ? '-' : '').$plain.'%',
            default => ($value < 0 ? '-' : '').$plain,
        };
    }

    /**
     * The last 7 days before the preview day at the store, newest first: each day's number and whether it
     * would have made a task. A day whose data has not landed has no value.
     *
     * @return array<int, array{business_date: string, value: ?float, missed: bool}>
     */
    private function limitHistory(TaskTrigger $t, Store $store, Carbon $from): array
    {
        $dates = collect(range(1, 7))->map(fn (int $back) => $from->copy()->subDays($back)->toDateString())->all();
        $values = $t->metric === null ? [] : app(TriggerMetrics::class)->values($store->store_number, $t->metric, $dates);

        return array_map(function (string $date) use ($t, $values) {
            $value = $values[$date] ?? null;

            return [
                'business_date' => $date,
                'value' => $value,
                'missed' => $value !== null && $t->comparison !== null && $t->limit_value !== null
                    && TriggerMetrics::missed($value, $t->comparison, (float) $t->limit_value),
            ];
        }, $dates);
    }

    /** GET /engine/trigger-metrics: the numbers a pos_limit trigger can check. */
    public function metrics(TriggerMetrics $metrics): JsonResponse
    {
        return response()->json(['metrics' => $metrics->catalog()]);
    }

    private function calendarWhen(TaskTrigger $t): string
    {
        $every = max(1, (int) $t->interval);
        $at = 'at each store';

        return match ($t->frequency_type) {
            'daily' => ($every === 1 ? 'Every day' : "Every {$every} days")." {$at}",
            'weekly' => ($every === 1 ? 'Every ' : "Every {$every} weeks on ").$this->joinDays($t->week_days)." {$at}",
            'monthly' => $t->month_day
                ? 'On day '.$t->month_day.' of '.($every === 1 ? 'every month' : "every {$every} months")." {$at}"
                : 'On the '.$this->nth((int) $t->week_of_month).' '.(self::DAYS[(int) $t->week_day] ?? '?').' of '.($every === 1 ? 'every month' : "every {$every} months")." {$at}",
            'yearly' => 'Every year on '.(self::MONTHS[(int) $t->year_month] ?? '?').' '.$t->month_day." {$at}",
            default => 'On a schedule',
        };
    }

    /** @param array<int, int> $days */
    private function joinDays(array $days): string
    {
        $names = array_map(fn ($day) => self::DAYS[$day] ?? '?', $days);

        return count($names) > 1 ? implode(', ', array_slice($names, 0, -1)).' and '.end($names) : ($names[0] ?? '(no day picked)');
    }

    private function nth(int $n): string
    {
        return [1 => '1st', 2 => '2nd', 3 => '3rd', 4 => '4th', -1 => 'last'][$n] ?? "{$n}th";
    }

    private function offset(int $minutes, string $event): string
    {
        return match (true) {
            $minutes === 0 => " (due when {$event})",
            $minutes < 0 => ', due '.$this->duration(-$minutes)." before {$event}",
            default => ', due '.$this->duration($minutes)." after {$event}",
        };
    }

    private function duration(int $minutes): string
    {
        if ($minutes % 1440 === 0 && $minutes >= 1440) {
            return ($minutes / 1440).' day'.($minutes === 1440 ? '' : 's');
        }

        if ($minutes % 60 === 0 && $minutes >= 60) {
            return ($minutes / 60).' hour'.($minutes === 60 ? '' : 's');
        }

        return "{$minutes} minutes";
    }

    /** "Fri Dec 19, 7:00 PM" as "Friday 7:00 PM". */
    private function clock(string $label): string
    {
        [$day, , , $time] = array_pad(preg_split('/[ ,]+/', $label), 4, '');
        $full = collect(self::DAYS)->first(fn ($name) => str_starts_with($name, $day)) ?? $day;

        return trim("{$full} {$time} ".Str::afterLast($label, ' '));
    }

    private function familyLabel(?string $family): string
    {
        return ['pepsi' => 'Pepsi (PepsiCo or G&J)', 'blueline' => 'Blue Line'][$family] ?? (string) $family;
    }

    /** What the trigger depends on, with real upcoming examples where there is data. @return array{source: string, examples: array<int, string>}|null */
    private function dependsOn(TaskTrigger $t, Store $store, array $rows): ?array
    {
        $zone = $store->zone();
        $local = fn (string $utc) => Carbon::parse($utc, 'UTC')->setTimezone($zone)->format('D g:i A');
        $examples = collect($rows)->take(5)->map(function ($row) use ($t, $local) {
            $event = Carbon::parse($row['due_at'], 'UTC')->subMinutes((int) $t->offset_minutes)->toDateTimeString();

            return trim(($row['subject_name'] ?? '').' '.$local($event).' → task due '.$local($row['due_at']));
        })->values()->all();

        return match ($t->type) {
            'shift_start', 'shift_end' => ['source' => 'One task per published shift in Scheduling (OperationsPizza), read every minute for today and tomorrow. A shift that was never published makes none; a call-off or no-show closes its tasks.', 'examples' => $examples],
            'clock_out' => ['source' => 'One task per clock-out in OperationsPizza, read every minute (the last 6 hours).', 'examples' => $examples],
            'birthday' => ['source' => 'Each active employee of the store with a birth date (Hiring).', 'examples' => $examples],
            'pos_ready' => ['source' => 'Yesterday\'s Gateway data for the store: the task appears the minute it arrives.', 'examples' => []],
            'pos_limit' => ['source' => 'Yesterday\'s numbers for the store (daily store summary, waste): checked the minute they arrive. A task only when the number missed its limit.', 'examples' => []],
            'store_open', 'store_close', 'interval' => ['source' => 'The store\'s opening hours (pizzasys), at the same local time all year.', 'examples' => []],
            'deposit_day' => ['source' => 'The store\'s bank deposit weekday (cash settings).', 'examples' => []],
            'order_delivery' => ['source' => 'The orders imported from Altametrics, one task per order on its delivery date.', 'examples' => $examples],
            'supplier_cutoff' => ['source' => 'The store\'s supplier schedule (order deadline weekday and time, or a one-off date).', 'examples' => $examples],
            'follow_up' => ['source' => 'A choice in another task that opens this one.', 'examples' => []],
            'report_it' => ['source' => 'Staff filing it from "Something happened".', 'examples' => []],
            default => null,
        };
    }

    /** @return array<int, array<string, mixed>> */
    private function list(TaskTemplate $template): array
    {
        return $template->triggers()->with('weekDays')->orderBy('id')->get()->map(fn (TaskTrigger $t) => [
            'id' => $t->id,
            'template_id' => $t->template_id,
            'store_id' => $t->store_id,
            'type' => $t->type,
            'offset_minutes' => $t->offset_minutes,
            'appear_before_minutes' => $t->appear_before_minutes,
            'late_after_minutes' => $t->late_after_minutes,
            'frequency_type' => $t->frequency_type,
            'interval' => $t->interval,
            'month_day' => $t->month_day,
            'week_of_month' => $t->week_of_month,
            'week_day' => $t->week_day,
            'year_month' => $t->year_month,
            'due_time' => $t->due_time !== null ? substr($t->due_time, 0, 5) : null,
            'due_day_offset' => $t->due_day_offset,
            'due_zone' => $t->due_zone,
            'repeat_minutes' => $t->repeat_minutes,
            'supplier' => $t->supplier,
            'metric' => $t->metric,
            'comparison' => $t->comparison,
            'limit_value' => $t->limit_value,
            'busy_days' => $t->busy_days,
            'starts_at' => $t->starts_at->toDateString(),
            'ends_at' => $t->ends_at?->toDateString(),
            'is_active' => $t->is_active,
            // The accessor, not the relation: ISO days as ints.
            'week_days' => $t->week_days,
        ])->all();
    }
}
