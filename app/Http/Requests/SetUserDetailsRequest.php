<?php

namespace App\Http\Requests;

use App\Support\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The details of a person the web console may change by hand: the phone, and the rank while Vatican gives none. */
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

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['sometimes', 'nullable', 'string', PhoneNumber::RULE],
            'rank_id' => ['sometimes', 'nullable', 'integer', Rule::exists('ranks', 'id')->where('is_active', true)],
        ];
    }

    /** @return array<string, string> */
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
