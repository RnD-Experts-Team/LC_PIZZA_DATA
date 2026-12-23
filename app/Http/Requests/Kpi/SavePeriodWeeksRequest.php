<?php

namespace App\Http\Requests\Kpi;

use App\Rules\BusinessWeekStart;
use Illuminate\Foundation\Http\FormRequest;

class SavePeriodWeeksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'weeks' => ['present', 'array'],
            'weeks.*' => ['bail', 'required', 'date_format:Y-m-d', 'distinct', new BusinessWeekStart],
        ];
    }
}
