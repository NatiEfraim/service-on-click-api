<?php

namespace App\Domain\Org;

use App\Enums\DepartmentEnum;
use App\Enums\RoleEnum;
use App\Models\Department;
use App\Models\User;

/**
 * Who MUST belong to a department, which department they may belong to, and which departments are a contract with the
 * mobile app.
 *
 * A department is optional for everybody but the רמ"ד תו"ב (control officer) roles - TRANSPORTATION_CONTROL_OFFICER (6)
 * and OUT_UNIT_FOOD_CONTROL_OFFICER (7). Those two are scoped BY department: the officer sees and answers only their own
 * department's bookings (User::isDepartmentScopedControlOfficer), and the department travels to the mobile app with the
 * role in the users file. A control officer without a department would see every department on this side and none on the
 * other, so the role and the department are given together or not at all.
 *
 * A control officer's department must be one the mobile app knows (DepartmentEnum, ids 1-6, pinned by
 * SharedDepartmentSeeder on both sides). A department created on the organization screen gets a higher id the mobile app
 * has never heard of: it is fine for anybody else (it is an internal grouping), but it could not travel with a role, so
 * it cannot hold a רמ"ד תו"ב. Relaxing that is one line - isSharedWithMobile() below - and nothing else.
 */
final class DepartmentRules
{
    /** The roles whose holder must belong to a department. @return array<int, RoleEnum> */
    public static function rolesRequiringDepartment(): array
    {
        return RoleEnum::controlOfficerRoles();
    }

    /**
     * The assign-approver-role flags that demand a department_id in the same call, for the roles screen to read instead
     * of hard-coding role ids: ["is_transportation_control_officer", "is_out_unit_food_control_officer"].
     * @return array<int, string>
     */
    public static function flagsRequiringDepartment(): array
    {
        return array_map(fn (RoleEnum $role): string => 'is_' . $role->toSpatieRoleName(), self::rolesRequiringDepartment());
    }

    /** The department-requiring roles this person really holds (the control-officer permission of the role's own type). @return array<int, RoleEnum> */
    public static function heldRolesRequiringDepartment(User $user): array
    {
        $names = $user->validPermissionNames();

        return array_values(array_filter(self::rolesRequiringDepartment(), function (RoleEnum $role) use ($names): bool {
            $bookingTypeId = $role->controlOfficerBookingType()?->getBookingTypeId();

            return $bookingTypeId !== null && in_array($role->toPermissionEnum()->keyForId($bookingTypeId), $names, true);
        }));
    }

    /** Whether the mobile app knows this department: only such a department can travel in the users file. */
    public static function isSharedWithMobile(Department|int|null $department): bool
    {
        if ($department === null) {
            return false;
        }

        return DepartmentEnum::tryFrom($department instanceof Department ? (int) $department->id : $department) !== null;
    }

    /**
     * Hebrew error when this department cannot be the department of a person holding $heldRoles, null when it can:
     * nothing is demanded of a person who holds none of the roles, a control officer needs a department, and that
     * department must be one the mobile app knows.
     * @param array<int, RoleEnum> $heldRoles heldRolesRequiringDepartment() of the person AFTER the change
     */
    public static function refuseForControlOfficer(?Department $department, array $heldRoles): ?string
    {
        if ($heldRoles === []) {
            return null;
        }

        $roleNames = implode(' / ', array_unique(array_map(fn (RoleEnum $role): string => $role->getPermissionDisplayName(), $heldRoles)));

        if ($department === null) {
            return "{$roleNames} חייב להיות משויך למחלקה - יש לבחור מחלקה יחד עם ההרשאה";
        }

        if (!self::isSharedWithMobile($department)) {
            return "{$roleNames} יכול להיות משויך רק למחלקה המוכרת לאפליקציה: " . self::sharedDepartmentNames();
        }

        return null;
    }

    /**
     * Hebrew error when a change to a department shared with the mobile app is refused, null otherwise. The six שיתוף ids
     * are matched by id AND by name on both sides (SharedDepartmentSeeder refuses to run when a name moved), and the
     * mobile app keeps sending them, so a shared department is neither renamed nor switched off here.
     * @param array{name?: string, is_active?: bool} $data the fields of this request
     */
    public static function refuseSharedChange(Department $department, array $data): ?string
    {
        if (!self::isSharedWithMobile($department)) {
            return null;
        }

        $renamed = array_key_exists('name', $data) && trim((string) $data['name']) !== trim((string) $department->name);
        $switchedOff = array_key_exists('is_active', $data) && !$data['is_active'];

        if (!$renamed && !$switchedOff) {
            return null;
        }

        return 'מחלקת תו"ב משותפת עם האפליקציה: לא ניתן לשנות את שמה או להשבית אותה';
    }

    /** The names of the departments shared with the mobile app, for an error message. */
    private static function sharedDepartmentNames(): string
    {
        return implode(', ', array_map(fn (DepartmentEnum $department): string => $department->displayName(), DepartmentEnum::cases()));
    }
}
