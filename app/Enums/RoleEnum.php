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

    case BARBER = 8;

    case CONTROL_OFFICER = 9;

    case INFOSEC_OFFICER = 101;
    case ADMIN_INFOSEC = 102;
    case DEPARTMENT_SECURITY_OFFICER = 103;
    case INTERVIEW_COORDINATOR = 104;

    case ICT_HANDLER = 151;
    case ADMIN_ICT = 152;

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
            self::BARBER => 'ספר',
            self::CONTROL_OFFICER => 'רמ"ד תו"ב',
            self::INFOSEC_OFFICER => 'קצין ביטחון מידע',
            self::ICT_HANDLER => 'מנהל תקשוב',
            self::DEPARTMENT_SECURITY_OFFICER => 'קב"ט מחלקתי',
            self::INTERVIEW_COORDINATOR => 'מתאם תחקיר',
            self::ADMIN_ICT => 'מפקד תקשוב',
            self::ADMIN_INFOSEC => 'מפקד ביטחון מידע',
        };
    }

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

    public function rolesUnder(): array
    {
        return match ($this) {
            self::ADMIN => [
                self::APPROVER,
                self::VICE_APPROVER,
                self::TRANSPORTATION_CONTROL_OFFICER,
                self::OUT_UNIT_FOOD_CONTROL_OFFICER,
                self::CONTROL_OFFICER,
                self::BARBER,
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
            'barber' => self::BARBER,
            'control_officer' => self::CONTROL_OFFICER,
            'infosec_officer' => self::INFOSEC_OFFICER,
            'ict_handler' => self::ICT_HANDLER,
            'department_security_officer' => self::DEPARTMENT_SECURITY_OFFICER,
            'interview_coordinator' => self::INTERVIEW_COORDINATOR,
            'admin_ict' => self::ADMIN_ICT,
            'admin_infosec' => self::ADMIN_INFOSEC,
            default => null,
        };
    }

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
            self::BARBER => PermissionEnum::BARBER,
            self::CONTROL_OFFICER => PermissionEnum::CONTROL_OFFICER,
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
        $isControlOfficer = in_array($this, self::controlOfficerRoles(), true);

        return $isControlOfficer && !in_array($bookingTypeId, $this->controlOfficerBookingTypeIds(), true)
            ? PermissionEnum::VICE_APPROVER
            : $this->toPermissionEnum();
    }

    public static function controlOfficerRolesWithStage(): array
    {
        return [
            self::TRANSPORTATION_CONTROL_OFFICER,
            self::OUT_UNIT_FOOD_CONTROL_OFFICER,
        ];
    }

    public static function controlOfficerRoles(): array
    {
        return [...self::controlOfficerRolesWithStage(), self::CONTROL_OFFICER];
    }

    public function controlOfficerBookingTypes(): array
    {
        return match ($this) {
            self::TRANSPORTATION_CONTROL_OFFICER => [BookingTypeEnum::TRANSPORTATION_BOOKING],
            self::OUT_UNIT_FOOD_CONTROL_OFFICER => [BookingTypeEnum::OUT_UNIT_FOOD_BOOKING],
            self::CONTROL_OFFICER => [
                BookingTypeEnum::CAR_BOOKING,
                BookingTypeEnum::CAR_MAINTENANCE_BOOKING,
                BookingTypeEnum::EQUIPMENT_BOOKING_MALE,
                BookingTypeEnum::EQUIPMENT_BOOKING_FEMALE,
                BookingTypeEnum::BARBER_BOOKING,
                BookingTypeEnum::IN_UNIT_FOOD_BOOKING,
                BookingTypeEnum::CONSTRUCTION_BOOKING,
            ],
            default => [],
        };
    }

    public function controlOfficerBookingTypeIds(): array
    {
        return array_map(fn (BookingTypeEnum $type): int => (int) $type->getBookingTypeId(), $this->controlOfficerBookingTypes());
    }

    public static function controlOfficerRoleForBookingType(int $bookingTypeId): ?self
    {
        foreach (self::controlOfficerRoles() as $controlOfficerRole) {
            if (in_array($bookingTypeId, $controlOfficerRole->controlOfficerBookingTypeIds(), true)) {
                return $controlOfficerRole;
            }
        }

        return null;
    }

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
            self::BARBER => 'barber',
            self::CONTROL_OFFICER => 'control_officer',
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
