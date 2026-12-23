<?php

namespace App\Http\Requests\Kpi;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreFlexDayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'absent_user_id' => [
                'required', 'integer', 'exists:users,id',
                Rule::unique('kpi_flex_days')->where('date', $this->input('date')),
            ],
            'covering_user_id' => ['required', 'integer', 'different:absent_user_id', 'exists:users,id'],
        ];
    }

    public function messages(): array
    {
        return ['absent_user_id.unique' => 'This day off is already recorded.'];
    }
}
