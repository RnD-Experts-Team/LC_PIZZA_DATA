<?php

namespace App\Http\Requests\Kpi;

use Illuminate\Foundation\Http\FormRequest;

class SaveLcAuditAmountsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'amounts' => ['required', 'array'],
            'amounts.*.user_id' => ['required', 'integer', 'distinct', 'exists:users,id'],
            // Always positive: the audit decides whether it is gained or lost.
            'amounts.*.amount' => ['required', 'numeric', 'min:0', 'max:999999.99'],
        ];
    }
}
