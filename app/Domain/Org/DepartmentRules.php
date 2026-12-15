<?php

namespace App\Domain\Org;

use App\Enums\DepartmentEnum;
use App\Enums\RoleEnum;
use App\Models\Department;
use App\Models\User;

final class DepartmentRules
{
    public static function rolesRequiringDepartment(): array
    {
        return RoleEnum::controlOfficerRoles();
    }

    public static function flagsRequiringDepartment(): array
    {
        return array_map(fn (RoleEnum $role): string => 'is_' . $role->toSpatieRoleName(), self::rolesRequiringDepartment());
    }

    public static function heldRolesRequiringDepartment(User $user): array
    {
        $names = $user->validPermissionNames();

        return array_values(array_filter(self::rolesRequiringDepartment(), function (RoleEnum $role) use ($names): bool {
            $bookingTypeId = $role->controlOfficerBookingType()?->getBookingTypeId();

            return $bookingTypeId !== null && in_array($role->toPermissionEnum()->keyForId($bookingTypeId), $names, true);
        }));
    }

    public static function isSharedWithMobile(Department|int|null $department): bool
    {
        if ($department === null) {
            return false;
        }

        return DepartmentEnum::tryFrom($department instanceof Department ? (int) $department->id : $department) !== null;
    }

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

    private static function sharedDepartmentNames(): string
    {
        return implode(', ', array_map(fn (DepartmentEnum $department): string => $department->displayName(), DepartmentEnum::cases()));
    }
}
