<?php

namespace App\Http\Requests\PerfectDay;

use Illuminate\Foundation\Http\FormRequest;

class RejectTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['reason' => 'required|string|min:3|max:500'];
    }
}
