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
        return self::eachRoleOnce(self::rolesRequiringDepartmentByBookingType($user));
    }

    public static function rolesRequiringDepartmentByBookingType(User $user): array
    {
        $names = $user->validPermissionNames();
        $held = [];

        foreach (self::rolesRequiringDepartment() as $role) {
            foreach ($role->controlOfficerBookingTypeIds() as $bookingTypeId) {
                if (in_array($role->toPermissionEnum()->keyForId($bookingTypeId), $names, true)) {
                    $held[$bookingTypeId] = $role;
                }
            }
        }

        return $held;
    }

    public static function eachRoleOnce(array $roles): array
    {
        $byValue = [];

        foreach ($roles as $role) {
            $byValue[$role->value] = $role;
        }

        return array_values($byValue);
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
            return "{$roleNames} יכול להיות משויך רק למחלקה המוכרת לאפליקציה: " . implode(', ', self::sharedNames());
        }

        return null;
    }

    public static function refuseSharedSwitchOff(Department $department, array $data): ?string
    {
        $switchedOff = array_key_exists('is_active', $data) && !$data['is_active'];

        return $switchedOff && self::isSharedWithMobile($department) ? 'מחלקת תו"ב משותפת עם האפליקציה: לא ניתן להשבית אותה' : null;
    }

    public static function sharedByName(?string $name): ?DepartmentEnum
    {
        $wanted = DepartmentEnum::normalizeName($name);

        if ($wanted === '') {
            return null;
        }

        $id = array_search($wanted, array_map(DepartmentEnum::normalizeName(...), self::sharedNames()), true);

        return $id !== false ? DepartmentEnum::tryFrom((int) $id) : DepartmentEnum::fromName($name);
    }

    private static function sharedNames(): array
    {
        return Department::query()->whereIn('id', array_column(DepartmentEnum::cases(), 'value'))->orderBy('id')->pluck('name', 'id')->all();
    }
}
