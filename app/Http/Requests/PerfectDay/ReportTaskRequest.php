<?php

namespace App\Http\Requests\PerfectDay;

use Illuminate\Foundation\Http\FormRequest;

class ReportTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'template_id' => 'required|integer',
            'report_type_id' => 'nullable|integer',
            'note' => 'nullable|string|max:2000',
        ];
    }
}
