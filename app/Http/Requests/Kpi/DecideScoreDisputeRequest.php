<?php

namespace App\Http\Requests\Kpi;

use App\Models\Kpi\ScoreDispute;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DecideScoreDisputeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'approved_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'category' => ['nullable', Rule::in(array_keys(ScoreDispute::CATEGORY_CAPS))],
            'note' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
