<?php

namespace App\Http\Requests;

use App\Domain\Org\OrgRules;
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
            // What the mobile application knows the unit by; OrgRules checks it and that nobody else has it.
            'application_id' => ['sometimes', 'nullable', 'integer'],
            // The unit's name in the application is its letter (2026-12-22): there is nothing else to send.
            'application_name' => ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'code.required' => OrgRules::UNIT_CODE_ERROR,
            'code.string' => OrgRules::UNIT_CODE_ERROR,
            'code.max' => OrgRules::UNIT_CODE_ERROR,
            'vatican_id.required' => 'יש לבחור יחידה מתוך רשימת Vatican',
            'vatican_id.string' => 'יש לבחור יחידה מתוך רשימת Vatican',
            'vatican_id.max' => 'יש לבחור יחידה מתוך רשימת Vatican',
            'name.prohibited' => 'שם של יחידה חדשה נלקח מ-Vatican',
            'name.required' => 'השם חייב להכיל בין 2 ל-40 תווים',
            'name.string' => 'השם חייב להכיל בין 2 ל-40 תווים',
            'name.max' => 'השם חייב להכיל בין 2 ל-40 תווים',
            'application_id.integer' => 'המזהה באפליקציה חייב להיות מספר חיובי',
            'application_name.prohibited' => 'השם של יחידה באפליקציה הוא האות שלה: יש לשנות את אות היחידה',
        ];
    }
}
