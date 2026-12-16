<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class VaticanSyncUsersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'unit_id' => ['sometimes', 'nullable', 'integer', Rule::exists('units', 'id')],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'unit_id.integer' => 'היחידה שנבחרה אינה תקינה.',
            'unit_id.exists' => 'היחידה שנבחרה לא נמצאה.',
        ];
    }
}
