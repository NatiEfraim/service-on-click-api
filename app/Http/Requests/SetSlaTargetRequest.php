<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SetSlaTargetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'booking_type_id' => ['required', 'integer', 'exists:booking_types,id'],
            'target_hours' => ['present', 'nullable', 'numeric'],
            'warn_ratio' => ['nullable', 'numeric'],
            'from_stage' => ['nullable', 'string', 'max:30'],
            'to_stage' => ['nullable', 'string', 'max:30'],
            'choices' => ['sometimes', 'array', 'max:300'],
            'choices.*.form_field_id' => ['nullable', 'integer'],
            'choices.*.option_field_id' => ['nullable', 'integer'],
            'choices.*.target_hours' => ['present', 'nullable', 'numeric'],
        ];
    }

    public function messages(): array
    {
        return [
            'booking_type_id.required' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'booking_type_id.integer' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'booking_type_id.exists' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'target_hours.present' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'target_hours.numeric' => 'יעד הטיפול חייב להיות מספר שעות.',
            'warn_ratio.numeric' => 'סף ההתראה המוקדמת חייב להיות מספר בין 0 ל-1.',
            'choices.*.target_hours.numeric' => 'יעד הטיפול חייב להיות מספר שעות.',
            '*' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
        ];
    }
}
