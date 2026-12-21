<?php

namespace App\Enums;

enum RoleEnum: int
{
    case SUPER_ADMIN = 1;
    case ADMIN = 2;
    case APPROVER = 3;
    case VICE_APPROVER = 4;
    case USER = 5;

    case TRANSPORTATION_CONTROL_OFFICER = 6;
    case OUT_UNIT_FOOD_CONTROL_OFFICER = 7;


    case INFOSEC_OFFICER = 101;
    case ADMIN_INFOSEC = 102;
    case DEPARTMENT_SECURITY_OFFICER = 103;
    case INTERVIEW_COORDINATOR = 104;

    case ICT_HANDLER = 151;
    case ADMIN_ICT = 152;

    /** Hebrew display name of the role. */
    public function getPermissionDisplayName(): string
    {
        return match ($this) {
            self::SUPER_ADMIN => 'מנהל מערכת',
            self::ADMIN => 'מפקד מחנה',
            self::APPROVER => 'מפקד תחום',
            self::VICE_APPROVER => 'מש"ק תחום',
            self::USER => 'משתמש ',
            self::TRANSPORTATION_CONTROL_OFFICER => 'רמ"ד תו"ב',
            self::OUT_UNIT_FOOD_CONTROL_OFFICER => 'רמ"ד תו"ב',
            self::INFOSEC_OFFICER => 'קצין ביטחון מידע',
            self::ICT_HANDLER => 'מנהל תקשוב',
            self::DEPARTMENT_SECURITY_OFFICER => 'קב"ט מחלקתי',
            self::INTERVIEW_COORDINATOR => 'מתאם תחקיר',
            self::ADMIN_ICT => 'מפקד תקשוב',
            self::ADMIN_INFOSEC => 'מפקד ביטחון מידע',
        };
    }

    /**
     * The commander of a system: over the booking types of their own domain they hold what the super admin holds over
     * all of them - every step of every route, the settings, and the roles beneath them.
     *
     * @return array<int, self>
     */
    public static function commanderRoles(): array
    {
        return [self::ADMIN, self::ADMIN_ICT, self::ADMIN_INFOSEC];
    }

    public function commandedDomain(): ?SystemDomainEnum
    {
        return match ($this) {
            self::ADMIN => SystemDomainEnum::CAMP_COMMAND,
            self::ADMIN_ICT => SystemDomainEnum::ICT,
            self::ADMIN_INFOSEC => SystemDomainEnum::INFOSEC,
            default => null,
        };
    }

    public function isCommander(): bool
    {
        return in_array($this, self::commanderRoles(), true);
    }

    /**
     * The roles under this commander: whom they see and manage on the users screens (2026-12-21), besides the plain
     * requester (USER), who is under all three. VICE_APPROVER is under two of them - the מש"ק תחום of the camp's booking
     * types and, on the תקשוב types, the desk's handler (what ICT_HANDLER was before the desk) - so there the booking
     * types of the person's permissions tell whose they are: see User::scopeWorkingUnder().
     *
     * @return array<int, self>
     */
    public function rolesUnder(): array
    {
        return match ($this) {
            self::ADMIN => [
                self::APPROVER,
                self::VICE_APPROVER,
                self::TRANSPORTATION_CONTROL_OFFICER,
                self::OUT_UNIT_FOOD_CONTROL_OFFICER,
            ],
            self::ADMIN_ICT => [self::ICT_HANDLER, self::VICE_APPROVER],
            self::ADMIN_INFOSEC => [
                self::INFOSEC_OFFICER,
                self::DEPARTMENT_SECURITY_OFFICER,
                self::INTERVIEW_COORDINATOR,
            ],
            default => [],
        };
    }

    /** Maps a Spatie role name ("admin") to the enum. */
    public static function fromSpatieRole(string $roleName): ?self
    {
        return match ($roleName) {
            'super_admin' => self::SUPER_ADMIN,
            'admin' => self::ADMIN,
            'approver' => self::APPROVER,
            'vice_approver' => self::VICE_APPROVER,
            'user' => self::USER,
            'transportation_control_officer' => self::TRANSPORTATION_CONTROL_OFFICER,
            'out_unit_food_control_officer' => self::OUT_UNIT_FOOD_CONTROL_OFFICER,
            'infosec_officer' => self::INFOSEC_OFFICER,
            'ict_handler' => self::ICT_HANDLER,
            'department_security_officer' => self::DEPARTMENT_SECURITY_OFFICER,
            'interview_coordinator' => self::INTERVIEW_COORDINATOR,
            'admin_ict' => self::ADMIN_ICT,
            'admin_infosec' => self::ADMIN_INFOSEC,
            default => null,
        };
    }

    /** The matching PermissionEnum prefix, e.g. ADMIN -> "admin_". */
    public function toPermissionEnum(): PermissionEnum
    {
        return match ($this) {
            self::SUPER_ADMIN => PermissionEnum::SUPER_ADMIN,
            self::ADMIN => PermissionEnum::ADMIN,
            self::APPROVER => PermissionEnum::APPROVER,
            self::VICE_APPROVER => PermissionEnum::VICE_APPROVER,
            self::USER => PermissionEnum::USER,
            self::TRANSPORTATION_CONTROL_OFFICER => PermissionEnum::TRANSPORTATION_CONTROL_OFFICER,
            self::OUT_UNIT_FOOD_CONTROL_OFFICER => PermissionEnum::OUT_UNIT_FOOD_CONTROL_OFFICER,
            self::INFOSEC_OFFICER => PermissionEnum::INFOSEC_OFFICER,
            self::ICT_HANDLER => PermissionEnum::ICT_HANDLER,
            self::DEPARTMENT_SECURITY_OFFICER => PermissionEnum::DEPARTMENT_SECURITY_OFFICER,
            self::INTERVIEW_COORDINATOR => PermissionEnum::INTERVIEW_COORDINATOR,
            self::ADMIN_ICT => PermissionEnum::ADMIN_ICT,
            self::ADMIN_INFOSEC => PermissionEnum::ADMIN_INFOSEC,
        };
    }

    public function toPermissionEnumForBookingType(int $bookingTypeId): PermissionEnum
    {
        $controlOfficerBookingType = $this->controlOfficerBookingType();

        if ($controlOfficerBookingType !== null) {
            return $bookingTypeId === $controlOfficerBookingType->getBookingTypeId()
                ? $this->toPermissionEnum()
                : PermissionEnum::VICE_APPROVER;
        }

        return $this->toPermissionEnum();
    }

    public static function controlOfficerRoles(): array
    {
        return [
            self::TRANSPORTATION_CONTROL_OFFICER,
            self::OUT_UNIT_FOOD_CONTROL_OFFICER,
        ];
    }

    public function controlOfficerBookingType(): ?BookingTypeEnum
    {
        return match ($this) {
            self::TRANSPORTATION_CONTROL_OFFICER => BookingTypeEnum::TRANSPORTATION_BOOKING,
            self::OUT_UNIT_FOOD_CONTROL_OFFICER => BookingTypeEnum::OUT_UNIT_FOOD_BOOKING,
            default => null,
        };
    }

    public static function controlOfficerRoleForBookingType(int $bookingTypeId): ?self
    {
        foreach (self::controlOfficerRoles() as $controlOfficerRole) {
            if ($controlOfficerRole->controlOfficerBookingType()?->getBookingTypeId() === $bookingTypeId) {
                return $controlOfficerRole;
            }
        }

        return null;
    }

    /** The Spatie role name, e.g. ADMIN -> "admin". */
    public function toSpatieRoleName(): string
    {
        return match ($this) {
            self::SUPER_ADMIN => 'super_admin',
            self::ADMIN => 'admin',
            self::APPROVER => 'approver',
            self::VICE_APPROVER => 'vice_approver',
            self::USER => 'user',
            self::TRANSPORTATION_CONTROL_OFFICER => 'transportation_control_officer',
            self::OUT_UNIT_FOOD_CONTROL_OFFICER => 'out_unit_food_control_officer',
            self::INFOSEC_OFFICER => 'infosec_officer',
            self::ICT_HANDLER => 'ict_handler',
            self::DEPARTMENT_SECURITY_OFFICER => 'department_security_officer',
            self::INTERVIEW_COORDINATOR => 'interview_coordinator',
            self::ADMIN_ICT => 'admin_ict',
            self::ADMIN_INFOSEC => 'admin_infosec',
        };
    }

    public function isDomainHandler(): bool
    {
        return in_array($this, [self::INFOSEC_OFFICER, self::ICT_HANDLER, self::INTERVIEW_COORDINATOR], true);
    }

    public function isRequesterRole(): bool
    {
        return in_array($this, [self::USER, self::DEPARTMENT_SECURITY_OFFICER], true);
    }

    public function isWebOnly(): bool
    {
        return $this->value >= self::INFOSEC_OFFICER->value;
    }
}
