<?php

namespace App\Http\Requests\PerfectDay;

use Illuminate\Foundation\Http\FormRequest;

class StoreBusyDayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'store_id' => 'nullable|string|max:50',
            'date' => 'required|date_format:Y-m-d',
            'label' => 'required|string|max:255',
        ];
    }
}
