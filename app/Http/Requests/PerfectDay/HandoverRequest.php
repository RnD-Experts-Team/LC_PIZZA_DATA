<?php

namespace App\Http\Requests\PerfectDay;

use Illuminate\Foundation\Http\FormRequest;

/**
 * "Leave a task": POST creates (title and appears_at required), PATCH changes any of the fields sent.
 * Whether for_user_id works at the store is checked in the controller.
 */
class HandoverRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $notPast = function (string $attribute, mixed $value, \Closure $fail) {
            if (strtotime((string) $value) !== false && strtotime((string) $value) < now()->subMinutes(5)->getTimestamp()) {
                $fail('This time has already passed.');
            }
        };

        return [
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'max:200'],
            'details' => 'sometimes|nullable|string|max:5000',
            'appears_at' => [$creating ? 'required' : 'sometimes', 'date', $notPast],
            'due_at' => ['sometimes', 'nullable', 'date', $notPast],
            'for_user_id' => 'sometimes|nullable|integer',
            'files' => $creating ? 'sometimes|array|max:10' : 'prohibited',
            'files.*' => 'image|max:20480',
        ];
    }
}
