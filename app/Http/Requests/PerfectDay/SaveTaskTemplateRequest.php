<?php

namespace App\Http\Requests\PerfectDay;

use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskTemplate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveTaskTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            'name' => 'required|string|max:255',
            // Created without one, the slug comes from the name; once it exists it cannot be blanked.
            'slug' => [...($creating ? ['nullable'] : ['sometimes', 'required']), 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('task_templates', 'slug')->ignore($this->route('id'))],
            'category' => 'required|in:cash,people,scheduling,store,inventory,ordering,cleaning,reporting',
            'icon' => ['nullable', Rule::in(TaskTemplate::ICONS)],
            'description' => 'nullable|string',
            'tip' => 'nullable|string',
            'fill_mode' => 'required|in:store_once,each_manager,shift_owner',
            'is_active' => 'sometimes|boolean',
            // An exception to resolve: never turns missed, stays overdue until done.
            'stays_open' => 'sometimes|boolean',
            'sort_order' => 'sometimes|integer',

            'roles' => $creating ? 'sometimes|array|min:1' : 'sometimes|array',
            'roles.*' => 'string|max:255',

            // Who sees the results in Task review, and the kinds of report (with who must OK each).
            'overseer_roles' => 'sometimes|array',
            'overseer_roles.*' => 'string|max:255',
            'report_types' => 'sometimes|array',
            'report_types.*.id' => 'nullable|integer',
            'report_types.*.label' => 'required|string|max:255|distinct:ignore_case',
            'report_types.*.approval_roles' => 'sometimes|array',
            'report_types.*.approval_roles.*' => 'string|max:255',
            'report_types.*.is_active' => 'sometimes|boolean',

            'steps' => 'sometimes|array',
            'steps.*.id' => 'nullable|integer',
            'steps.*.slug' => 'nullable|string|max:255|distinct',
            'steps.*.title' => 'required|string|max:255',
            'steps.*.tip' => 'nullable|string',
            'steps.*.answer_type' => 'required|in:none,boolean,number,money,decimal,rating,text,choice,employee,date,item_list,store,shift',
            'steps.*.answer_required' => 'sometimes|boolean',
            'steps.*.proof_type' => 'required|in:none,camera,photo,video,file,camera_or_photo',
            'steps.*.proof_required' => 'sometimes|boolean',
            'steps.*.proof_multiple' => 'sometimes|boolean',
            'steps.*.camera_tile' => 'nullable|in:making,landing,boh,register,any,all',
            'steps.*.check_type' => 'nullable|in:equals_setting,within_pos_tolerance,percent_of_target',
            'steps.*.check_setting' => 'nullable|in:register_float,safe_fund',
            'steps.*.check_percent' => 'nullable|integer|between:1,100',
            'steps.*.item_source' => ['nullable', Rule::in(TaskStep::ITEM_SOURCES)],
            'steps.*.item_value_label' => 'nullable|string|max:60',
            'steps.*.item_second_label' => 'nullable|string|max:60',
            'steps.*.item_flag_rule' => ['nullable', Rule::in(TaskStep::ITEM_FLAG_RULES)],
            'steps.*.exception_template_id' => 'nullable|integer|exists:task_templates,id',
            'steps.*.items' => 'sometimes|array',
            'steps.*.items.*.id' => 'nullable|integer',
            'steps.*.items.*.label' => 'required|string|max:120',
            'steps.*.items.*.unit' => 'nullable|string|max:30',

            'steps.*.choices' => 'sometimes|array',
            'steps.*.choices.*.id' => 'nullable|integer',
            'steps.*.choices.*.label' => 'required|string|max:255',
            'steps.*.choices.*.follow_up_template_id' => 'nullable|integer|exists:task_templates,id',
            'steps.*.choices.*.follow_up_due_minutes' => 'nullable|integer',
            'steps.*.choices.*.action' => 'nullable|in:operations_call_off,operations_no_show,maintenance_ticket',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            foreach ((array) $this->input('steps', []) as $i => $step) {
                if (($step['check_type'] ?? null) === 'equals_setting' && empty($step['check_setting'])) {
                    $validator->errors()->add("steps.$i.check_setting", 'check_setting is required when check_type is equals_setting.');
                }

                $isList = ($step['answer_type'] ?? null) === 'item_list';

                if ($isList && empty($step['item_source'])) {
                    $validator->errors()->add("steps.$i.item_source", 'item_source is required for an item list.');
                }

                if (! $isList && (! empty($step['item_source']) || ! empty($step['items']))) {
                    $validator->errors()->add("steps.$i.item_source", 'Only an item list has rows.');
                }

                if (($step['check_type'] ?? null) === 'percent_of_target' && (! $isList || empty($step['check_percent']))) {
                    $validator->errors()->add("steps.$i.check_percent", 'A percent of target check needs an item list and check_percent.');
                }
            }
        });
    }
}
