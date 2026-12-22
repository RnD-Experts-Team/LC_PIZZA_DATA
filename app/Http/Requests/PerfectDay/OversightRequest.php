<?php

namespace App\Http\Requests\PerfectDay;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The counts and the tasks of Task review. The `/all` twins may leave stores out (every store). */
class OversightRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // ?outcome=late is as good as ?outcome[]=late.
        foreach (['stores', 'templates', 'outcome'] as $key) {
            if ($this->has($key) && ! is_array($this->input($key))) {
                $this->merge([$key => [$this->input($key)]]);
            }
        }
    }

    public function rules(): array
    {
        $all = str_contains($this->path(), 'oversight/all');

        return [
            'stores' => $all ? 'sometimes|array' : 'required|array|min:1',
            'stores.*' => 'string|max:50',
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'templates' => 'sometimes|array',
            'templates.*' => 'integer',
            'outcome' => 'sometimes|array',
            'outcome.*' => Rule::in(['overdue', 'due_open', 'late', 'missed', 'skipped', 'rejected', 'waiting', 'on_time']),
            'user_id' => 'sometimes|integer',
            'page' => 'sometimes|integer|min:1',
        ];
    }
}
