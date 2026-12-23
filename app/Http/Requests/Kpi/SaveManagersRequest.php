<?php

namespace App\Http\Requests\Kpi;

use App\Rules\BusinessWeekStart;
use Illuminate\Foundation\Http\FormRequest;

class SaveManagersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['week_start' => $this->route('week_start'), 'store_id' => $this->route('store_id')]);
    }

    public function rules(): array
    {
        return [
            'week_start' => ['bail', 'required', 'date_format:Y-m-d', new BusinessWeekStart],
            'store_id' => ['required', 'exists:stores,store_number'],
            'user_ids' => ['present', 'array'],
            'user_ids.*' => ['integer', 'distinct', 'exists:users,id'],
        ];
    }
}
