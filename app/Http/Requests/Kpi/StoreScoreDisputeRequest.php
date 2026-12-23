<?php

namespace App\Http\Requests\Kpi;

use App\Models\Kpi\ScoreDispute;
use App\Rules\BusinessWeekStart;
use App\Services\PerfectDay\TaskInstanceService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreScoreDisputeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'week_start' => ['bail', 'required', 'date_format:Y-m-d', new BusinessWeekStart, 'before_or_equal:-7 days'],
            'line' => [
                'required', 'string', 'max:50',
                Rule::unique('score_disputes')->where('store_id', $this->route('store_id'))->where('week_start', $this->input('week_start')),
            ],
            'category' => ['required', Rule::in(array_keys(ScoreDispute::CATEGORY_CAPS))],
            'reason' => ['required', 'string', 'max:5000'],
            'files' => ['nullable', 'array'],
            'files.*' => ['file', 'max:51200', 'mimetypes:'.implode(',', TaskInstanceService::UPLOAD_MIME_TYPES)],
        ];
    }

    public function messages(): array
    {
        return [
            'line.unique' => 'This line is already disputed for that week.',
            'week_start.before_or_equal' => 'That week has not ended yet.',
        ];
    }
}
