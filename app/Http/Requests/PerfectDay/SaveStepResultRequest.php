<?php

namespace App\Http\Requests\PerfectDay;

use App\Services\PerfectDay\TaskInstanceService;
use Illuminate\Foundation\Http\FormRequest;

class SaveStepResultRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // text, number or 1/0: the step's answer_type decides how it is read.
            'value' => ['nullable', fn ($attribute, $value, $fail) => is_scalar($value) || $fail('value must be a single value.')],
            'choice_id' => 'nullable|integer',
            'employee_id' => 'nullable|integer|exists:employees,id',
            'note' => 'nullable|string|max:2000',

            // An item_list answer: the whole list of rows (a row of the step's list by step_item_id or ref_key,
            // a named row of a free list, or an employee by ref_key or typed name). Not sent: an existing answer keeps its rows;
            // sent empty: no rows.
            'items' => 'sometimes|nullable|array',
            'items.*.step_item_id' => 'nullable|integer',
            'items.*.ref_key' => 'nullable|string|max:60',
            'items.*.label' => 'nullable|string|max:120',
            'items.*.unit' => 'nullable|string|max:30',
            'items.*.value' => 'nullable|numeric',
            'items.*.second_value' => 'nullable|numeric',
            'items.*.resolved' => 'nullable|boolean',
            'items.*.note' => 'nullable|string|max:500',

            'proofs' => 'sometimes|array',
            'proofs.*' => ['file', 'max:51200', 'mimetypes:'.implode(',', TaskInstanceService::UPLOAD_MIME_TYPES)],
            // 1: the sent files plus keep_proof_ids are the whole list, even when both are empty.
            'proofs_replace' => 'sometimes|boolean',
            'proof_kinds' => 'sometimes|array',
            'proof_kinds.*' => 'nullable|in:camera,photo,video,file',
            'proof_tiles' => 'sometimes|array',
            // making, landing, boh, register or any; the screen's room name on a step that wants every screen.
            'proof_tiles.*' => 'nullable|string|max:255',
            'proof_captured_at' => 'sometimes|array',
            'proof_captured_at.*' => 'nullable|date',
            'keep_proof_ids' => 'sometimes|array',
            'keep_proof_ids.*' => 'integer',

            // Files attached to the note, on any step. Not proof; same type list.
            'attachments' => 'sometimes|array',
            'attachments.*' => ['file', 'max:51200', 'mimetypes:'.implode(',', TaskInstanceService::UPLOAD_MIME_TYPES)],
            // 1: the sent files plus keep_attachment_ids are the whole list, even when both are empty.
            'attachments_replace' => 'sometimes|boolean',
            'keep_attachment_ids' => 'sometimes|array',
            'keep_attachment_ids.*' => 'integer',
        ];
    }
}
