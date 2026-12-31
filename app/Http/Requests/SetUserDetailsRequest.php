<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Support\IdNumber;
use App\Support\PhoneNumber;
use Closure;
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
            'personal_id' => ['bail', 'sometimes', 'nullable', 'string', $this->refuseIdNumber(...)],
            'phone' => ['sometimes', 'nullable', 'string', PhoneNumber::RULE],
            'rank_id' => ['sometimes', 'nullable', 'integer', Rule::exists('ranks', 'id')->where('is_active', true)],
        ];
    }

    private function refuseIdNumber(string $attribute, mixed $value, Closure $fail): void
    {
        $person = User::query()->where('uuid', $this->route('uuid'))->first();

        if ($person === null || filled($person->personal_id)) {
            return;
        }

        $refusal = User::refusalForIdNumber($value, $person);

        if ($refusal !== null) {
            $fail($refusal);
        }
    }

    public function messages(): array
    {
        return [
            'personal_id.string' => IdNumber::NINE_DIGITS,
            'phone.regex' => 'מספר טלפון אינו תקין (נייד 05, קו 02/03/04/08/09 או 07)',
            'phone.string' => 'מספר טלפון אינו תקין (נייד 05, קו 02/03/04/08/09 או 07)',
            'rank_id.integer' => 'הדרגה שנבחרה אינה קיימת',
            'rank_id.exists' => 'הדרגה שנבחרה אינה קיימת',
        ];
    }
}
