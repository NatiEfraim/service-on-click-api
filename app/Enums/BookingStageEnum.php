<?php

namespace App\Enums;

enum BookingStageEnum: string
{
    case CONTROL_OFFICER = 'control_officer';
    case VICE_APPROVER = 'vice_approver';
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

    public function label(): string
    {
        return match ($this) {
            self::CONTROL_OFFICER => 'ממתין לרמ"ד תו"ב',
            self::VICE_APPROVER => 'ממתין לגורם מטפל',
            self::APPROVER => 'ממתין להחלטת מפקד תחום',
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
            self::CONTROL_OFFICER, self::VICE_APPROVER, self::APPROVER, self::BARBER => 'approval',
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

    public function actingRole(): ?RoleEnum
    {
        return match ($this) {
            self::CONTROL_OFFICER => RoleEnum::TRANSPORTATION_CONTROL_OFFICER,
            self::VICE_APPROVER => RoleEnum::VICE_APPROVER,
            self::APPROVER, self::REALIZATION, self::EXTERNAL_PARTY => RoleEnum::APPROVER,
            self::BARBER => RoleEnum::BARBER,
            self::INTERVIEW_ASSIGNMENT, self::INTERVIEWED => RoleEnum::INTERVIEW_COORDINATOR,
            self::AWAITING_CLEARANCE, self::INFOSEC_APPROVAL => RoleEnum::INFOSEC_OFFICER,
            self::SERVICE_DESK_QUEUE, self::SERVICE_DESK_HANDLING => RoleEnum::VICE_APPROVER,
            default => null,
        };
    }
}
