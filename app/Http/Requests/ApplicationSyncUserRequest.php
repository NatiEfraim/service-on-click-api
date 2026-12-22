<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;
use Illuminate\Foundation\Http\FormRequest;

class ApplicationSyncUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'full_name'           => ['nullable', 'string', 'max:100'],
            'personal_number'     => ['nullable', 'string', 'max:30'],
            'personal_id'         => ['nullable', 'string', 'max:30'],
            'unit_id'             => ['nullable', 'integer', Rule::exists('units', 'id')->where('in_system', true)],
            'sent_to_application' => ['nullable', 'boolean'],
            'page'                => ['nullable', 'integer', 'min:1'],
            'per_page'            => ['nullable', 'integer', 'min:1'],
        ];
    }
}
