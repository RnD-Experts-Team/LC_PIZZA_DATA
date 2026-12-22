<?php

namespace App\Http\Requests\PerfectDay;

use Illuminate\Foundation\Http\FormRequest;

class ApprovalsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'stores' => 'required|array|min:1',
            'stores.*' => 'string|max:50',
        ];
    }
}
