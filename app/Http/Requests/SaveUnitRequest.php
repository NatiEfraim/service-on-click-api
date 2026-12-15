<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaveUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:10'],
            // A new unit is picked from Vatican's list: its vatican_id, and the name comes from there. A rename sends the
            // name; a unit not linked to Vatican yet may send a vatican_id, once (OrgService::vaticanUnitToLink()).
            'vatican_id' => $this->isMethod('post') ? ['required', 'string', 'max:64'] : ['sometimes', 'nullable', 'string', 'max:64'],
            'name' => [$this->isMethod('post') ? 'prohibited' : 'required', 'string', 'max:100'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:100'],
            // What the mobile application knows the unit by; OrgRules checks the characters and that nobody else has them.
            'application_id' => ['sometimes', 'nullable', 'integer'],
            'application_name' => ['sometimes', 'nullable', 'string', 'max:40'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'code.required' => 'האות של היחידה חייבת להיות 1 עד 3 אותיות באנגלית',
            'code.string' => 'האות של היחידה חייבת להיות 1 עד 3 אותיות באנגלית',
            'code.max' => 'האות של היחידה חייבת להיות 1 עד 3 אותיות באנגלית',
            'vatican_id.required' => 'יש לבחור יחידה מתוך רשימת Vatican',
            'vatican_id.string' => 'יש לבחור יחידה מתוך רשימת Vatican',
            'vatican_id.max' => 'יש לבחור יחידה מתוך רשימת Vatican',
            'name.prohibited' => 'שם של יחידה חדשה נלקח מ-Vatican',
            'name.required' => 'השם חייב להכיל בין 2 ל-40 תווים',
            'name.string' => 'השם חייב להכיל בין 2 ל-40 תווים',
            'name.max' => 'השם חייב להכיל בין 2 ל-40 תווים',
            'application_id.integer' => 'המזהה באפליקציה חייב להיות מספר חיובי',
            'application_name.string' => 'השם באפליקציה יכול להכיל עד 40 תווים: אותיות, ספרות, רווח והסימנים _ - . \' " /',
            'application_name.max' => 'השם באפליקציה יכול להכיל עד 40 תווים: אותיות, ספרות, רווח והסימנים _ - . \' " /',
        ];
    }
}
