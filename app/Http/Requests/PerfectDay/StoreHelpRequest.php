<?php

namespace App\Http\Requests\PerfectDay;

use App\Services\PerfectDay\TaskInstanceService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreHelpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'kind' => 'required|in:link,image,video,file',
            'label' => 'required|string|max:255',
            'url' => 'nullable|url|max:2000',
            'file' => ['nullable', 'file', 'max:51200', 'mimetypes:'.implode(',', TaskInstanceService::UPLOAD_MIME_TYPES)],
            'step_id' => ['nullable', 'integer', Rule::exists('task_steps', 'id')->where('template_id', $this->route('id'))],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->input('kind') === 'link' && blank($this->input('url'))) {
                $validator->errors()->add('url', 'url is required for a link.');
            } elseif ($this->input('kind') !== 'link' && blank($this->input('url')) && ! $this->hasFile('file')) {
                $validator->errors()->add('file', 'Send a file or a url.');
            }
        });
    }
}
