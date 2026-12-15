<?php

namespace App\Enums;

enum PermissionEnum: string
{
    case SUPER_ADMIN = 'super_admin_';
    case ADMIN = 'admin_';
    case APPROVER = 'approver_';
    case VICE_APPROVER = 'vice_approver_';
    case USER = 'user_';

    case TRANSPORTATION_CONTROL_OFFICER = 'transportation_control_officer_';
    case OUT_UNIT_FOOD_CONTROL_OFFICER = 'out_unit_food_control_officer_';

    case INFOSEC_OFFICER = 'infosec_officer_';
    case ICT_HANDLER = 'ict_handler_';

    case DEPARTMENT_SECURITY_OFFICER = 'department_security_officer_';
    case INTERVIEW_COORDINATOR = 'interview_coordinator_';

    case ADMIN_ICT = 'admin_ict_';
    case ADMIN_INFOSEC = 'admin_infosec_';

    /**
     * The three commander prefixes. parsePermissionName() walks the cases longest-first, so "admin_infosec_14" is read
     * as the infosec commander and never as ADMIN of a booking type called "infosec_14".
     *
     * @return array<int, self>
     */
    public static function commanderCases(): array
    {
        return array_map(fn (RoleEnum $role): self => $role->toPermissionEnum(), RoleEnum::commanderRoles());
    }

    /** @return array<int, string> ["admin_", "admin_ict_", "admin_infosec_"] */
    public static function commanderPrefixes(): array
    {
        return array_map(fn (self $permission): string => $permission->value, self::commanderCases());
    }

    public function trimSuffix(): string
    {
        return rtrim(string: $this->value, characters: '_');
    }

    /** Builds "admin_1", "approver_3", etc. */
    public function keyForId(int $bookingTypeId): ?string
    {
        return $this->value . $bookingTypeId;
    }

    public function keyForBooking(BookingTypeEnum $bookingType): ?string
    {
        $id = $bookingType->getBookingTypeId();
        return $id ? $this->keyForId($id) : null;
    }

    public static function casesByPrefixLength(): array
    {
        $cases = self::cases();

        usort(
            $cases,
            fn(self $first, self $second): int => strlen($second->value) <=> strlen($first->value)
        );

        return $cases;
    }

    public static function parsePermissionName(string $permissionName): ?array
    {
        $permissionName = trim($permissionName);

        foreach (self::casesByPrefixLength() as $permission) {
            if (!str_starts_with($permissionName, $permission->value)) {
                continue;
            }

            $bookingTypeId = substr($permissionName, strlen($permission->value));

            if ($bookingTypeId === '' || !ctype_digit($bookingTypeId)) {
                continue;
            }

            return [
                'permission' => $permission,
                'booking_type_id' => (int) $bookingTypeId,
            ];
        }

        return null;
    }

    public function toRoleEnum(): RoleEnum
    {
        return match ($this) {
            self::SUPER_ADMIN => RoleEnum::SUPER_ADMIN,
            self::ADMIN => RoleEnum::ADMIN,
            self::APPROVER => RoleEnum::APPROVER,
            self::VICE_APPROVER => RoleEnum::VICE_APPROVER,
            self::USER => RoleEnum::USER,
            self::TRANSPORTATION_CONTROL_OFFICER => RoleEnum::TRANSPORTATION_CONTROL_OFFICER,
            self::OUT_UNIT_FOOD_CONTROL_OFFICER => RoleEnum::OUT_UNIT_FOOD_CONTROL_OFFICER,
            self::INFOSEC_OFFICER => RoleEnum::INFOSEC_OFFICER,
            self::ICT_HANDLER => RoleEnum::ICT_HANDLER,
            self::DEPARTMENT_SECURITY_OFFICER => RoleEnum::DEPARTMENT_SECURITY_OFFICER,
            self::INTERVIEW_COORDINATOR => RoleEnum::INTERVIEW_COORDINATOR,
            self::ADMIN_ICT => RoleEnum::ADMIN_ICT,
            self::ADMIN_INFOSEC => RoleEnum::ADMIN_INFOSEC,
        };
    }

    public static function displayNameFromPermissionName(string $permissionName): ?string
    {
        $parsed = self::parsePermissionName($permissionName);

        if (!$parsed) {
            return null;
        }

        $displayName = \Spatie\Permission\Models\Permission::query()
            ->where('name', $permissionName)
            ->value('display_name');

        if (is_string($displayName) && trim($displayName) !== '') {
            return trim($displayName);
        }

        return self::buildDisplayName(
            permission: $parsed['permission'],
            bookingTypeId: $parsed['booking_type_id'],
        );
    }

    public static function buildDisplayName(self $permission, int $bookingTypeId): ?string
    {
        $bookingTypeDisplayName = \App\Models\BookingType::query()
            ->where('id', $bookingTypeId)
            ->value('display_name');

        if (!$bookingTypeDisplayName) {
            return null;
        }

        return trim(
            $permission->toRoleEnum()->getPermissionDisplayName()
            . ' '
            . $bookingTypeDisplayName
        );
    }
}
