<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SetRequiredSupplierDetailRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:40'],
            'is_required' => ['required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'is_required.*' => 'יש לציין אם הפרט הוא חובה',
            '*' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
        ];
    }
}
