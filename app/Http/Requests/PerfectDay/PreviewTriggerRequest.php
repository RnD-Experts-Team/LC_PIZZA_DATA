<?php

namespace App\Http\Requests\PerfectDay;

use App\Services\PerfectDay\TriggerMetrics;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One trigger as the editor holds it (saved or not), a store and a day to start from. */
class PreviewTriggerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'store_id' => 'required|string|max:50',
            'from' => 'nullable|date_format:Y-m-d',
            'count' => 'nullable|integer|min:1|max:50',

            'trigger' => 'required|array',
            'trigger.type' => 'required|in:calendar,store_open,store_close,shift_start,shift_end,clock_out,birthday,sensor_out_of_range,pos_ready,pos_limit,deposit_day,interval,order_delivery,supplier_cutoff,follow_up,report_it',
            'trigger.offset_minutes' => 'sometimes|integer',
            'trigger.appear_before_minutes' => 'sometimes|integer|min:0',
            'trigger.late_after_minutes' => 'nullable|integer|min:0',
            'trigger.frequency_type' => 'nullable|in:daily,weekly,monthly,yearly',
            'trigger.interval' => 'sometimes|integer|min:1',
            'trigger.month_day' => 'nullable|integer|min:1|max:31',
            'trigger.week_of_month' => 'nullable|integer|in:1,2,3,4,-1',
            'trigger.week_day' => 'nullable|integer|min:1|max:7',
            'trigger.year_month' => 'nullable|integer|min:1|max:12',
            'trigger.due_time' => 'nullable|date_format:H:i,H:i:s',
            'trigger.due_day_offset' => 'sometimes|integer|min:0|max:7',
            'trigger.due_zone' => 'sometimes|in:store,Asia/Damascus',
            'trigger.repeat_minutes' => 'nullable|integer|between:5,720',
            'trigger.supplier' => 'nullable|string|max:20',
            'trigger.metric' => ['nullable', 'string', Rule::in(array_keys(TriggerMetrics::CATALOG))],
            'trigger.comparison' => ['nullable', Rule::in(TriggerMetrics::COMPARISONS)],
            'trigger.limit_value' => 'nullable|numeric|between:-9999999999.99,9999999999.99',
            'trigger.busy_days' => 'sometimes|in:any,only,skip',
            'trigger.starts_at' => 'nullable|date_format:Y-m-d',
            'trigger.ends_at' => 'nullable|date_format:Y-m-d',
            'trigger.is_active' => 'sometimes|boolean',
            'trigger.week_days' => 'nullable|array',
            'trigger.week_days.*' => 'integer|min:1|max:7',
            // The stores the trigger is for in the editor: the preview warns when the store asked is not one of them.
            'trigger.store_ids' => 'nullable|array',
            'trigger.store_ids.*' => 'string|max:50',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            foreach (ReplaceTriggersRequest::limitErrors((array) $this->input('trigger', [])) as $field => $message) {
                $validator->errors()->add("trigger.$field", $message);
            }
        });
    }
}
