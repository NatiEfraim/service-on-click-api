<?php

namespace App\Http\Requests;

use App\Enums\RoleEnum;
use App\Enums\UnitEnum;
use App\Services\BookingSuperAdminManagementService;
use App\Support\PermissionRules;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AssignAdminRoleRequest extends FormRequest
{
    /** 7 to 8 digits, as returned by the ADFS login. */
    private const PERSONAL_NUMBER_REGEX = '/^\d{7,8}$/';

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
            'uuid' => 'required_without:personal_number|nullable|uuid|exists:users,uuid',
            'full_name' => 'required_without:uuid|nullable|string|max:255',
            'personal_number' => ['required_without:uuid', 'nullable', 'string', 'regex:' . self::PERSONAL_NUMBER_REGEX],
            'phone' => ['nullable', 'string', PhoneNumber::RULE],
            'unit_id' => [
                'required_without:uuid',
                'nullable',
                'integer',
                Rule::in(array_column(UnitEnum::cases(), 'value')),
                Rule::exists('units', 'id')->where('in_system', true),
            ],
            // Optional; kept in the audit log.
            'reason' => 'nullable|string|max:500',
            'role_assignments' => 'required|array|min:1',
            'role_assignments.*.booking_type_id' => 'required|integer|exists:booking_types,id',
            // At least one commander flag per row; each flag that IS sent must be a boolean.
            'role_assignments.*' => ['array', function (string $attribute, $value, \Closure $fail): void {
                if (is_array($value) && array_intersect_key($value, BookingSuperAdminManagementService::commanderFlags()) === []) {
                    $fail('אחד או יותר מהנתונים שנשלחו אינו תקין.');
                }
            }],
            ...collect(BookingSuperAdminManagementService::commanderFlags())
                ->mapWithKeys(fn (RoleEnum $commander, string $flagKey): array => ["role_assignments.*.{$flagKey}" => 'boolean'])
                ->all(),
        ];
    }




    public function messages(): array
    {
        return [
            'uuid.required_without' => 'מזהה המשתמש נדרש.',
            'uuid.uuid' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'uuid.exists' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'full_name.required_without' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'full_name.string' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'full_name.max' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'personal_number.required_without' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'personal_number.regex' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'phone.regex' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'unit_id.required_without' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'unit_id.integer' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'unit_id.in' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'unit_id.exists' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'role_assignments.required' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'role_assignments.array' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'role_assignments.*.booking_type_id.required' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'role_assignments.*.booking_type_id.exists' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'role_assignments.*.array' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            ...collect(BookingSuperAdminManagementService::commanderFlags())
                ->mapWithKeys(fn (RoleEnum $commander, string $flagKey): array => ["role_assignments.*.{$flagKey}.boolean" => 'אחד או יותר מהנתונים שנשלחו אינו תקין.'])
                ->all(),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $flags = BookingSuperAdminManagementService::commanderFlags();

            foreach ((array) $this->input('role_assignments', []) as $index => $assignment) {
                if (!is_array($assignment)) {
                    continue;
                }

                foreach ($flags as $flagKey => $roleEnum) {
                    if (filter_var($assignment[$flagKey] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true
                        && !app(PermissionRules::class)->hasLink($roleEnum->value, (int) ($assignment['booking_type_id'] ?? 0))) {
                        $validator->errors()->add("role_assignments.{$index}.{$flagKey}", 'אחד או יותר מהנתונים שנשלחו אינו תקין.');
                    }
                }
            }
        });
    }

}
