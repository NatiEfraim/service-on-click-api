<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaveDepartmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => [$this->isMethod('POST') ? 'required' : 'sometimes', 'string', 'max:100'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:100'],
            // What the mobile application knows the department by; OrgRules checks the characters and that nobody else has them.
            'application_id' => ['sometimes', 'nullable', 'integer'],
            'application_name' => ['sometimes', 'nullable', 'string', 'max:40'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'השם חייב להכיל בין 2 ל-40 תווים',
            'name.string' => 'השם חייב להכיל בין 2 ל-40 תווים',
            'name.max' => 'השם חייב להכיל בין 2 ל-40 תווים',
            'application_id.integer' => 'המזהה באפליקציה חייב להיות מספר חיובי',
            'application_name.string' => 'השם באפליקציה יכול להכיל עד 40 תווים: אותיות, ספרות, רווח והסימנים _ - . \' " /',
            'application_name.max' => 'השם באפליקציה יכול להכיל עד 40 תווים: אותיות, ספרות, רווח והסימנים _ - . \' " /',
            'is_active.boolean' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
        ];
    }
}
