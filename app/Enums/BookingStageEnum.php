<?php

namespace App\Enums;

enum BookingStageEnum: string
{
    case CONTROL_OFFICER = 'control_officer';
    case APPROVER = 'approver';
    case BARBER = 'barber';
    case SUPPLIER_FILES = 'supplier_files';
    case SUPPLIER_APPROVAL = 'supplier_approval';
    case SUPPLIER_NUMBER = 'supplier_number';
    case EXTERNAL_PARTY = 'external_party';
    case REALIZATION = 'realization';
    case CLOSED = 'closed';
    case INTERVIEW_ASSIGNMENT = 'interview_assignment';
    case INTERVIEW_SCHEDULED = 'interview_scheduled';
    case INTERVIEWED = 'interviewed';
    case AWAITING_CLEARANCE = 'awaiting_clearance';
    case SERVICE_DESK_QUEUE = 'service_desk_queue';
    case SERVICE_DESK_HANDLING = 'service_desk_handling';
    case INFOSEC_APPROVAL = 'infosec_approval';

    private const FILTER_OF_THE_TWO_STATIONS_BEFORE = 'vice_approver';

    public static function fromFilter(string $stage): ?self
    {
        return $stage === self::FILTER_OF_THE_TWO_STATIONS_BEFORE ? self::APPROVER : self::tryFrom($stage);
    }

    public function label(): string
    {
        return match ($this) {
            self::CONTROL_OFFICER => 'ממתין לרמ"ד תו"ב',
            self::APPROVER => 'ממתין לאישור סופי',
            self::BARBER => 'ממתין לספר',
            self::SUPPLIER_FILES => 'ממתין לקבצים מהלקוח',
            self::SUPPLIER_APPROVAL => 'ממתין לאישור ספק',
            self::SUPPLIER_NUMBER => 'ממתין למספר ספק',
            self::EXTERNAL_PARTY => 'ממתין לגורם חיצוני',
            self::REALIZATION => 'אושרה - ממתינה למימוש וסגירה',
            self::CLOSED => 'סגורה',
            self::INTERVIEW_ASSIGNMENT => 'ממתין להקצאה ולתיאום תחקיר',
            self::INTERVIEW_SCHEDULED => 'תחקיר נקבע - ממתין למועד',
            self::INTERVIEWED => 'תוחקר - ממתין להעברה להכשר',
            self::AWAITING_CLEARANCE => 'ממתין לקבלת הכשר',
            self::SERVICE_DESK_QUEUE => 'ממתין לנציג מוקד',
            self::SERVICE_DESK_HANDLING => 'בטיפול נציג מוקד',
            self::INFOSEC_APPROVAL => 'ממתין לאישור ביטחון מידע',
        };
    }

    public function waitKind(): ?string
    {
        return match ($this) {
            self::CONTROL_OFFICER, self::APPROVER, self::BARBER => 'approval',
            self::SUPPLIER_FILES => 'customer_info',
            self::SUPPLIER_APPROVAL, self::SUPPLIER_NUMBER, self::EXTERNAL_PARTY => 'supplier',
            self::REALIZATION => 'realization',
            self::CLOSED => null,
            self::INTERVIEW_ASSIGNMENT, self::INTERVIEWED => 'approval',
            self::INTERVIEW_SCHEDULED, self::AWAITING_CLEARANCE => 'realization',
            self::SERVICE_DESK_QUEUE, self::INFOSEC_APPROVAL => 'approval',
            self::SERVICE_DESK_HANDLING => 'realization',
        };
    }

    public function isWait(): bool
    {
        return in_array($this, [self::SUPPLIER_FILES, self::SUPPLIER_APPROVAL, self::SUPPLIER_NUMBER, self::EXTERNAL_PARTY], true);
    }

    public function actingRoles(): array
    {
        return match ($this) {
            self::CONTROL_OFFICER => [RoleEnum::TRANSPORTATION_CONTROL_OFFICER],
            self::APPROVER, self::REALIZATION, self::EXTERNAL_PARTY => [RoleEnum::VICE_APPROVER, RoleEnum::APPROVER],
            self::BARBER => [RoleEnum::BARBER],
            self::INTERVIEW_ASSIGNMENT, self::INTERVIEWED => [RoleEnum::INTERVIEW_COORDINATOR],
            self::AWAITING_CLEARANCE, self::INFOSEC_APPROVAL => [RoleEnum::INFOSEC_OFFICER],
            self::SERVICE_DESK_QUEUE, self::SERVICE_DESK_HANDLING => [RoleEnum::VICE_APPROVER],
            default => [],
        };
    }
}
