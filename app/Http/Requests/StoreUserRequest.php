<?php

namespace App\Http\Requests;

use App\Services\AuditService;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class StoreUserRequest extends FormRequest
{
    /** A new person, made from Vatican's details: the super admin's alone (2026-12-22). */
    public function authorize(): bool
    {
        if (Auth::user()?->isSuperAdmin()) {
            return true;
        }

        $personalNumber = trim((string) $this->input('personal_number'));

        app(AuditService::class)->denied('user.create', 'user', $personalNumber === '' ? null : mb_substr($personalNumber, 0, 20), 'no_permission', Auth::user(), ['unit_id' => Auth::user()?->unit_id]);

        return false;
    }

    protected function prepareForValidation(): void
    {
        if (!Auth::user()?->hasRole('super_admin')) {
            $this->merge(['unit_id' => Auth::user()?->unit_id]);
        }

        $this->merge([
            'personal_number' => trim((string) $this->input('personal_number')),
            'full_name' => trim((string) $this->input('full_name')),
            // Vatican hands the phone over as 054-3524993 as often as 0543524993: the hyphen is dropped before the
            // rule looks at it, so the row is stored as plain digits either way.
            'phone' => PhoneNumber::clean($this->input('phone')),
        ]);
    }

    public function rules(): array
    {
        return [
            'personal_number' => ['required', 'regex:/^\d{7,8}$/', 'unique:users,personal_number'],
            'full_name' => ['required', 'max:30', "regex:/^[א-ת'\-\s]+$/u"],
            'phone' => ['nullable', PhoneNumber::RULE],
            'unit_id' => ['required', 'integer', Rule::exists('units', 'id')->where('in_system', true)],
            // Optional: an active department of the person's unit.
            'department_id' => [
                'nullable',
                'integer',
                Rule::exists('departments', 'id')->where(fn ($query) => $query->where('unit_id', $this->input('unit_id'))->where('is_active', true)),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'personal_number.required' => 'מספר אישי אינו תקין',
            'personal_number.regex' => 'מספר אישי אינו תקין',
            'personal_number.unique' => 'משתמש עם מספר אישי זה כבר קיים',
            'full_name.required' => 'שם מלא הוא שדה חובה ואינו יכול לעלות על 30 תווים',
            'full_name.max' => 'שם מלא הוא שדה חובה ואינו יכול לעלות על 30 תווים',
            'full_name.regex' => 'שם מלא יכול להכיל אותיות בעברית בלבד',
            'phone.regex' => 'מספר טלפון אינו תקין (נייד 05, קו 02/03/04/08/09 או 07)',
            'unit_id.required' => 'יש לבחור יחידה',
            'unit_id.integer' => 'יש לבחור יחידה',
            'unit_id.exists' => 'היחידה שנבחרה אינה קיימת',
            'department_id.integer' => 'המחלקה אינה שייכת ליחידה שנבחרה',
            'department_id.exists' => 'המחלקה אינה שייכת ליחידה שנבחרה',
        ];
    }
}
