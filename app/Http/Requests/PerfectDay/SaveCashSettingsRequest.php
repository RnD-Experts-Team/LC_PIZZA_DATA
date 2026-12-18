<?php

namespace App\Http\Requests\PerfectDay;

use Illuminate\Foundation\Http\FormRequest;

class SaveCashSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'safe_fund_amount' => 'nullable|numeric|min:0|max:99999999',
            'register_float' => 'sometimes|numeric|min:0|max:99999999',
            'over_short_tolerance' => 'sometimes|numeric|min:0|max:99999999',
            'deposit_weekday' => 'nullable|integer|between:1,7',
            'bank_name' => 'nullable|string|max:255',
            'bank_account_ending' => 'nullable|string|max:8',
        ];
    }
}
