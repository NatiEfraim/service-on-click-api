<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAttachmentsRequiredRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'is_required' => ['required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'is_required.required' => 'יש לציין אם צירוף קובץ הוא חובה',
            'is_required.boolean' => 'יש לציין אם צירוף קובץ הוא חובה',
        ];
    }
}
