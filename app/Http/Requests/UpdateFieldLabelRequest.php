<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateFieldLabelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'field_display_name' => ['required', 'string', 'max:255'],
            // Left out entirely = leave the flag alone. Sent = set it to this.
            'is_required' => ['sometimes', 'boolean'],
        ];
    }

    /** Null when the caller said nothing about it. */
    public function requiredFlag(): ?bool
    {
        return $this->has('is_required') ? $this->boolean('is_required') : null;
    }

    public function messages(): array
    {
        return [
            'field_display_name.required' => 'יש להזין שם שדה',
            'field_display_name.string' => 'פורמט אינו תקין',
            'field_display_name.max' => 'ניתן להזין עד 255 תווים',
            'is_required.boolean' => 'פורמט אינו תקין',
        ];
    }
}
