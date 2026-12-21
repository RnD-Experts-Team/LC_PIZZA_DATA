<?php

namespace App\Http\Requests\PerfectDay;

use App\Console\Commands\GenerateTasks;
use App\Models\PerfectDay\TaskTrigger;
use App\Models\Store;
use Carbon\Carbon;
use App\Services\PerfectDay\TriggerMetrics;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReplaceTriggersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'triggers' => 'present|array',
            'triggers.*.type' => 'required|in:calendar,store_open,store_close,shift_start,shift_end,clock_out,birthday,sensor_out_of_range,pos_ready,pos_limit,deposit_day,interval,order_delivery,supplier_cutoff,follow_up,report_it',
            'triggers.*.offset_minutes' => 'sometimes|integer',
            'triggers.*.appear_before_minutes' => 'sometimes|integer|min:0',
            'triggers.*.late_after_minutes' => 'nullable|integer|min:0',
            'triggers.*.frequency_type' => 'nullable|in:daily,weekly,monthly,yearly',
            'triggers.*.interval' => 'sometimes|integer|min:1',
            'triggers.*.month_day' => 'nullable|integer|min:1|max:31',
            'triggers.*.week_of_month' => 'nullable|integer|in:1,2,3,4,-1',
            'triggers.*.week_day' => 'nullable|integer|min:1|max:7',
            'triggers.*.year_month' => 'nullable|integer|min:1|max:12',
            'triggers.*.due_time' => 'nullable|date_format:H:i,H:i:s',
            'triggers.*.due_day_offset' => 'sometimes|integer|min:0|max:7',
            'triggers.*.due_zone' => 'sometimes|in:store,Asia/Damascus',
            'triggers.*.repeat_minutes' => 'nullable|integer|between:5,720',
            'triggers.*.supplier' => 'nullable|string|max:20',
            // pos_limit only (checked in withValidator).
            'triggers.*.metric' => ['nullable', 'string', Rule::in(array_keys(TriggerMetrics::CATALOG))],
            'triggers.*.comparison' => ['nullable', Rule::in(TriggerMetrics::COMPARISONS)],
            'triggers.*.limit_value' => 'nullable|numeric|between:-9999999999.99,9999999999.99',
            'triggers.*.busy_days' => 'sometimes|in:any,only,skip',
            'triggers.*.starts_at' => 'required|date_format:Y-m-d',
            'triggers.*.ends_at' => 'nullable|date_format:Y-m-d',
            'triggers.*.is_active' => 'sometimes|boolean',
            'triggers.*.week_days' => 'nullable|array',
            'triggers.*.week_days.*' => 'integer|min:1|max:7',
            'triggers.*.store_ids' => 'required|array|min:1',
            'triggers.*.store_ids.*' => 'required|string|max:50',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            // One limit per metric per store in a template (every trigger row is one store).
            $limits = [];

            foreach ((array) $this->input('triggers', []) as $i => $t) {
                foreach (self::limitErrors((array) $t) as $field => $message) {
                    $validator->errors()->add("triggers.$i.$field", $message);
                }

                if (($t['type'] ?? null) === 'pos_limit' && is_string($t['metric'] ?? null)) {
                    foreach ((array) ($t['store_ids'] ?? []) as $store) {
                        if (isset($limits[$store][$t['metric']])) {
                            $validator->errors()->add("triggers.$i", "{$store} already has a limit for ".TriggerMetrics::label($t['metric']).' in this task.');
                        }

                        $limits[$store][$t['metric']] = true;
                    }
                }

                if (($t['type'] ?? null) === 'calendar') {
                    if (empty($t['frequency_type'])) {
                        $validator->errors()->add("triggers.$i.frequency_type", 'frequency_type is required for a calendar trigger.');
                    } elseif ($t['frequency_type'] === 'weekly' && empty($t['week_days'])) {
                        $validator->errors()->add("triggers.$i.week_days", 'week_days is required for a weekly trigger.');
                    }
                }

                if (($t['type'] ?? null) === 'interval' && empty($t['repeat_minutes'])) {
                    $validator->errors()->add("triggers.$i.repeat_minutes", 'repeat_minutes is required for an interval trigger.');
                }

                if (($t['type'] ?? null) === 'supplier_cutoff' && ! in_array($t['supplier'] ?? null, ['pepsi', 'blueline'], true)) {
                    $validator->errors()->add("triggers.$i.supplier", 'supplier must be pepsi or blueline for a supplier_cutoff trigger.');
                }

                if (! empty($t['ends_at']) && ! empty($t['starts_at']) && $t['ends_at'] < $t['starts_at']) {
                    $validator->errors()->add("triggers.$i.ends_at", 'ends_at must not be before starts_at.');
                }

                if (($t['type'] ?? null) === 'calendar' && ($t['frequency_type'] ?? null) === 'monthly'
                    && empty($t['month_day']) && (empty($t['week_of_month']) || empty($t['week_day']))) {
                    $validator->errors()->add("triggers.$i.month_day", 'A monthly task needs a day of the month (for example the 1st) or a weekday of the month (for example the 2nd Tuesday); without one it never happens.');
                }

                if (($t['type'] ?? null) === 'calendar' && ($t['frequency_type'] ?? null) === 'yearly' && (empty($t['year_month']) || empty($t['month_day']))) {
                    $validator->errors()->add("triggers.$i.year_month", 'A yearly task needs a month and a day; without them it never happens.');
                }

                if ($validator->errors()->isEmpty()) {
                    foreach ($this->trapsAtStores($t) as $message) {
                        $validator->errors()->add("triggers.$i", $message);
                    }
                }
            }
        });
    }

    /**
     * A pos_limit trigger needs its metric, comparison and limit (either_way: a limit of 0 or more); any
     * other type takes none of them. Shared with the preview. @return array<string, string> field => message
     */
    public static function limitErrors(array $t): array
    {
        $errors = [];

        if (($t['type'] ?? null) !== 'pos_limit') {
            foreach (['metric', 'comparison', 'limit_value'] as $field) {
                if (($t[$field] ?? null) !== null) {
                    $errors[$field] = "{$field} is only for a pos_limit trigger.";
                }
            }

            return $errors;
        }

        foreach (['metric', 'comparison', 'limit_value'] as $field) {
            if (($t[$field] ?? null) === null || $t[$field] === '') {
                $errors[$field] = "{$field} is required for a pos_limit trigger.";
            }
        }

        if (($t['comparison'] ?? null) === 'either_way' && is_numeric($t['limit_value'] ?? null) && (float) $t['limit_value'] < 0) {
            $errors['limit_value'] = 'Either way compares the size of the number: the limit must be 0 or more.';
        }

        return $errors;
    }

    /**
     * Settings that would make tasks nobody can do on time, checked at every store the trigger is for, in
     * winter and in summer (US clocks move the store against Damascus time):
     *  - a calendar, deposit-day or birthday task due before it even appears ("born late");
     *  - checks every N minutes when the store is open for less than N minutes (no check ever happens).
     *
     * @return array<int, string>
     */
    private function trapsAtStores(array $t): array
    {
        $type = $t['type'] ?? null;

        if (! in_array($type, ['calendar', 'deposit_day', 'birthday', 'interval'], true)) {
            return [];
        }

        $trigger = new TaskTrigger([
            'type' => $type,
            'offset_minutes' => (int) ($t['offset_minutes'] ?? 0),
            'appear_before_minutes' => (int) ($t['appear_before_minutes'] ?? 0),
            'due_time' => $t['due_time'] ?? null,
            'due_day_offset' => (int) ($t['due_day_offset'] ?? 0),
            'due_zone' => $t['due_zone'] ?? 'store',
            'repeat_minutes' => $t['repeat_minutes'] ?? null,
        ]);

        $messages = [];
        $stores = Store::query()->whereIn('store_number', (array) ($t['store_ids'] ?? []))->orderBy('store_number')->get();

        foreach ($stores as $store) {
            foreach (['2027-01-15', '2027-07-15'] as $date) {
                $day = Carbon::parse($date, $store->zone())->startOfDay();

                if ($type === 'interval') {
                    [$open, $close] = $store->hoursOn($day);

                    if ($open !== null && $close !== null && $open->diffInMinutes($close) < (int) $trigger->repeat_minutes) {
                        $messages[$store->store_number] = "At {$store->store_number} the store is open for ".intdiv((int) $open->diffInMinutes($close), 60).' hours, less than one check every '.$trigger->repeat_minutes.' minutes: no check would ever happen. Choose a shorter interval.';
                    }

                    continue;
                }

                [$event, $appears] = GenerateTasks::calendarEvent($trigger, $day, $store->zone());
                $due = $event->copy()->addMinutes($trigger->offset_minutes);

                if ($due->lt($appears)) {
                    $local = fn (Carbon $at) => $at->copy()->setTimezone($store->zone())->format('l g:i A');
                    $season = $date === '2027-01-15' ? 'in winter' : 'in summer';
                    $messages[$store->store_number] = "At {$store->store_number} ({$store->zone()}) this task would be due {$local($due)} store time, before it even appears ({$local($appears)}) {$season}. "
                        .'It would be late the moment it shows. Set "due after" to 1 day (the due time then falls on the next day), or choose a later due time.';
                }
            }
        }

        return array_values($messages);
    }
}
