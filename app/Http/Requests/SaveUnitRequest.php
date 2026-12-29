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

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:10'],
            'vatican_id' => $this->isMethod('post') ? ['required', 'string', 'max:64'] : ['sometimes', 'nullable', 'string', 'max:64'],
            'name' => [$this->isMethod('post') ? 'sometimes' : 'present', 'nullable', 'string', 'max:' . OrgRules::VATICAN_NAME_MAX],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:100'],
            'application_id' => ['sometimes', 'nullable', 'integer'],
            'application_name' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required' => OrgRules::UNIT_CODE_ERROR,
            'code.string' => OrgRules::UNIT_CODE_ERROR,
            'code.max' => OrgRules::UNIT_CODE_ERROR,
            'vatican_id.required' => 'יש לבחור יחידה מתוך רשימת Vatican',
            'vatican_id.string' => 'יש לבחור יחידה מתוך רשימת Vatican',
            'vatican_id.max' => 'יש לבחור יחידה מתוך רשימת Vatican',
            'name.present' => 'השם חייב להכיל בין 2 ל-40 תווים',
            'name.string' => 'השם חייב להכיל בין 2 ל-40 תווים',
            'name.max' => 'השם הפנימי יכול להכיל עד ' . OrgRules::VATICAN_NAME_MAX . ' תווים',
            'application_id.integer' => 'המזהה באפליקציה חייב להיות מספר חיובי',
            'application_name.prohibited' => 'השם של יחידה באפליקציה הוא האות שלה: יש לשנות את אות היחידה',
        ];
    }
}
