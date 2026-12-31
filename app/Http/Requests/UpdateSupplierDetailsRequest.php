<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSupplierDetailsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'supplier_details' => ['required', 'array', 'min:1', 'max:10'],
            'supplier_details.*' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            '*' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
        ];
    }
}
