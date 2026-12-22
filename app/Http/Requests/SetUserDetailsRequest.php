<?php

namespace App\Http\Requests;

use App\Support\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SetUserDetailsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('phone')) {
            $this->merge(['phone' => PhoneNumber::clean($this->input('phone'))]);
        }
    }

    public function rules(): array
    {
        return [
            'phone' => ['sometimes', 'nullable', 'string', PhoneNumber::RULE],
            'rank_id' => ['sometimes', 'nullable', 'integer', Rule::exists('ranks', 'id')->where('is_active', true)],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'מספר טלפון אינו תקין (נייד 05, קו 02/03/04/08/09 או 07)',
            'phone.string' => 'מספר טלפון אינו תקין (נייד 05, קו 02/03/04/08/09 או 07)',
            'rank_id.integer' => 'הדרגה שנבחרה אינה קיימת',
            'rank_id.exists' => 'הדרגה שנבחרה אינה קיימת',
        ];
    }
}
