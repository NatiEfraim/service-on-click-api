<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;
use Illuminate\Foundation\Http\FormRequest;

class SetUserUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'unit_id' => ['required', 'integer', Rule::exists('units', 'id')->where('in_system', true)],
            'department_id' => ['present', 'nullable', 'integer'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'unit_id.required' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'unit_id.integer' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            // A unit only on Vatican's list (in_system false) has no letter, no booking types and is not in the org file.
            'unit_id.exists' => 'היחידה עדיין לא במערכת: יש להוסיף אותה תחילה במסך משיכה מ-Vatican',
            'department_id.present' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'department_id.integer' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
        ];
    }
}
