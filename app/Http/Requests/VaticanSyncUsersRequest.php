<?php

namespace App\Http\Requests;

use App\Domain\Org\RankRoleGroups;
use App\Models\Unit;
use App\Services\RolesByRankService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class VaticanSyncUsersRequest extends FormRequest
{
    private const MAX_GROUPS = 30;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'unit_id' => ['required_with:groups', 'nullable', 'integer', Rule::exists('units', 'id')],
            'apply_to' => ['sometimes', 'string', Rule::in([RankRoleGroups::WHO_ENTERS, RankRoleGroups::EVERYBODY])],
            'booking_type_ids' => ['sometimes', 'array', 'min:1'],
            'booking_type_ids.*' => ['integer'],
            'groups' => ['sometimes', 'array', 'min:1', 'max:' . self::MAX_GROUPS],
            'groups.*' => ['array:rank_ids,department_id,roles'],
            'groups.*.rank_ids' => ['required', 'array'],
            'groups.*.rank_ids.*' => ['integer', 'min:0'],
            'groups.*.department_id' => ['nullable', 'integer'],
            'groups.*.roles' => ['present', 'array'],
            'groups.*.roles.*' => ['array:role,booking_type_ids'],
            'groups.*.roles.*.role' => ['required', 'string', Rule::in(RankRoleGroups::names())],
            'groups.*.roles.*.booking_type_ids' => ['required', 'array'],
            'groups.*.roles.*.booking_type_ids.*' => ['integer'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || !$this->has('groups')) {
                return;
            }

            $unit = Unit::withVatican()->findOrFail($this->input('unit_id'));

            foreach (app(RolesByRankService::class)->problems($unit, $this->input()) as $path => $message) {
                $validator->errors()->add($path, $message);
            }
        }];
    }

    public function messages(): array
    {
        return [
            'unit_id.integer' => 'היחידה שנבחרה אינה תקינה.',
            'unit_id.exists' => 'היחידה שנבחרה לא נמצאה.',
            'unit_id.required_with' => 'יש לבחור יחידה כדי לחלק תפקידים לפי דרגות.',
            'apply_to.*' => 'יש לבחור על מי התפקידים חלים: רק מי שנכנס עכשיו, או כל אנשי היחידה.',
            'booking_type_ids.*' => 'רשימת התחומים אינה תקינה.',
            'booking_type_ids.*.*' => 'רשימת התחומים אינה תקינה.',
            'groups.min' => 'יש להוסיף לפחות קבוצה אחת.',
            'groups.max' => 'אפשר להוסיף עד ' . self::MAX_GROUPS . ' קבוצות.',
            'groups.array' => 'רשימת הקבוצות אינה תקינה.',
            'groups.*.array' => 'אחת הקבוצות אינה תקינה.',
            'groups.*.rank_ids.*' => 'יש לבחור לפחות דרגה אחת בקבוצה.',
            'groups.*.rank_ids.*.*' => 'אחת הדרגות אינה תקינה.',
            'groups.*.department_id.*' => 'המחלקה שנבחרה אינה תקינה.',
            'groups.*.roles.*' => 'רשימת התפקידים של הקבוצה אינה תקינה.',
            'groups.*.roles.*.*' => 'רשימת התפקידים של הקבוצה אינה תקינה.',
            'groups.*.roles.*.role.*' => 'אחד התפקידים אינו מוכר.',
            'groups.*.roles.*.booking_type_ids.*' => 'יש לבחור לפחות תחום אחד לכל תפקיד.',
            'groups.*.roles.*.booking_type_ids.*.*' => 'אחד התחומים אינו תקין.',
        ];
    }
}
