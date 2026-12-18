<?php

namespace App\Http\Requests\PerfectDay;

use Illuminate\Foundation\Http\FormRequest;

class RangeTasksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'status' => 'sometimes|in:open,done,skipped,missed,cancelled,waiting_approval,rejected',
            'subject_employee_id' => 'sometimes|integer',
            'template_id' => 'sometimes|integer',
        ];
    }
}
