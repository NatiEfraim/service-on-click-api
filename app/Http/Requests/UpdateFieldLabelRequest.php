<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** PUT …/update-field-label/{formFieldId}: the field's new Hebrew label (display name only; the scope is the controller's). */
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
        ];
    }

    public function messages(): array
    {
        return [
            'field_display_name.required' => 'יש להזין שם שדה',
            'field_display_name.string' => 'פורמט אינו תקין',
            'field_display_name.max' => 'ניתן להזין עד 255 תווים',
        ];
    }
}
