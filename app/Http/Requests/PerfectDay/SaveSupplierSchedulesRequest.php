<?php

namespace App\Http\Requests\PerfectDay;

use App\Models\PerfectDay\StoreSupplierSchedule;
use Illuminate\Foundation\Http\FormRequest;

class SaveSupplierSchedulesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'schedules' => 'present|array',
            'schedules.*.supplier' => 'required|in:'.implode(',', array_keys(StoreSupplierSchedule::SUPPLIERS)),
            'schedules.*.cutoff_weekday' => 'required|integer|between:1,7',
            'schedules.*.cutoff_time' => 'required|date_format:H:i,H:i:s',
            'schedules.*.delivery_weekday' => 'nullable|integer|between:1,7',
            'schedules.*.next_cutoff_on' => 'nullable|date_format:Y-m-d',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $suppliers = array_column((array) $this->input('schedules', []), 'supplier');

            if (count($suppliers) !== count(array_unique($suppliers))) {
                $validator->errors()->add('schedules', 'A supplier can only be listed once.');
            }

            if (in_array('pepsico', $suppliers, true) && in_array('gj', $suppliers, true)) {
                $validator->errors()->add('schedules', 'A store has only one Pepsi supplier: PepsiCo or G&J.');
            }
        });
    }
}
