<?php

namespace App\Http\Requests;

use App\Enums\BookingTypeEnum;
use App\Enums\RoleEnum;
use App\Models\BookingTypeHasRole;
use App\Support\PermissionRules;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AssignApproverRoleRequest extends FormRequest
{
    /** 7 to 8 digits, as returned by the ADFS login. */
    private const PERSONAL_NUMBER_REGEX = '/^\d{7,8}$/';

    private const ANSWERED_ROLES = [
        RoleEnum::APPROVER,
        RoleEnum::VICE_APPROVER,
        RoleEnum::INFOSEC_OFFICER,
        RoleEnum::ICT_HANDLER,
        RoleEnum::DEPARTMENT_SECURITY_OFFICER,
        RoleEnum::INTERVIEW_COORDINATOR,
    ];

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
        $rules = [
            'uuid' => 'required_without:personal_number|nullable|uuid|exists:users,uuid',
            'full_name' => 'required_without:uuid|nullable|string|max:255',
            'personal_number' => ['required_without:uuid', 'nullable', 'string', 'regex:' . self::PERSONAL_NUMBER_REGEX],
            'phone' => ['nullable', 'string', PhoneNumber::RULE],
            'department_id' => ['sometimes', 'nullable', 'integer'],
            // Optional; kept in the audit log.
            'reason' => 'nullable|string|max:500',
            'role_assignments' => 'required|array|min:1',
            'role_assignments.*.booking_type_id' => 'required|integer|exists:booking_types,id',
            'role_assignments.*.is_approver' => 'sometimes|boolean',
            'role_assignments.*.is_vice_approver' => 'sometimes|boolean',
            'role_assignments.*.is_user' => 'sometimes|boolean',
        ];

        foreach (BookingTypeHasRole::approverManagementRoleEnums() as $roleEnum) {
            $flagRuleKey = 'role_assignments.*.is_' . $roleEnum->toSpatieRoleName();

            $rules[$flagRuleKey] ??= 'sometimes|boolean';
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $answeredRoleIds = array_map(fn (RoleEnum $roleEnum): int => $roleEnum->value, self::ANSWERED_ROLES);

            $roleIdsByBookingType = BookingTypeHasRole::query()
                ->whereIn('role_id', $answeredRoleIds)
                ->get(['booking_type_id', 'role_id'])
                ->groupBy(fn (BookingTypeHasRole $link): int => (int) $link->booking_type_id)
                ->map(fn ($links) => $links->pluck('role_id')->map(fn ($id): int => (int) $id)->all());

            foreach ((array) $this->input('role_assignments', []) as $index => $assignment) {
                if (!is_array($assignment)) {
                    continue;
                }

                $bookingTypeRoleIds = $roleIdsByBookingType->get((int) ($assignment['booking_type_id'] ?? 0), []);

                foreach (self::ANSWERED_ROLES as $roleEnum) {
                    $flagKey = 'is_' . $roleEnum->toSpatieRoleName();

                    if (in_array($roleEnum->value, $bookingTypeRoleIds, true) && !array_key_exists($flagKey, $assignment)) {
                        $validator->errors()->add("role_assignments.{$index}.{$flagKey}", 'אחד או יותר מהנתונים שנשלחו אינו תקין.');
                    }
                }

                foreach ([...BookingTypeHasRole::approverManagementRoleEnums(), RoleEnum::USER] as $roleEnum) {
                    $flagKey = 'is_' . $roleEnum->toSpatieRoleName();

                    if ($roleEnum === RoleEnum::VICE_APPROVER && (int) ($assignment['booking_type_id'] ?? 0) === BookingTypeEnum::BARBER_BOOKING->getBookingTypeId()) {
                        continue;
                    }

                    if (array_key_exists($flagKey, $assignment)
                        && filter_var($assignment[$flagKey], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true
                        && !app(PermissionRules::class)->hasLink($roleEnum->value, (int) ($assignment['booking_type_id'] ?? 0))) {
                        $validator->errors()->add("role_assignments.{$index}.{$flagKey}", 'אחד או יותר מהנתונים שנשלחו אינו תקין.');
                    }
                }
            }
        });
    }

    public function messages(): array
    {
        $messages = [
            'uuid.required_without' => 'מזהה המשתמש נדרש.',
            'uuid.uuid' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'uuid.exists' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'full_name.required_without' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'full_name.string' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'full_name.max' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'personal_number.required_without' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'personal_number.regex' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'phone.regex' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'department_id.integer' => 'יש לבחור מחלקה',
            'role_assignments.required' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'role_assignments.array' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'role_assignments.*.booking_type_id.required' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'role_assignments.*.booking_type_id.exists' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'role_assignments.*.is_user.boolean' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
        ];

        foreach (BookingTypeHasRole::approverManagementRoleEnums() as $roleEnum) {
            $flagRuleKey = 'role_assignments.*.is_' . $roleEnum->toSpatieRoleName();

            $messages[$flagRuleKey . '.boolean'] ??= 'אחד או יותר מהנתונים שנשלחו אינו תקין.';
        }

        return $messages;
    }

}
