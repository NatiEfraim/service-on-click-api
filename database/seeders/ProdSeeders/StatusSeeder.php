<?php

namespace Database\Seeders\ProdSeeders;

use App\Enums\StatusBookingEnum;
use App\Models\Status;
use Illuminate\Database\Seeder;

class StatusSeeder extends Seeder
{
    public function run(): void
    {
        $statusTypes = [
            'received' => 'ההזמנה נשלחה',
            'processing' => 'ההזמנה התקבלה והחל טיפול',
            'approved' => 'ההזמנה אושרה וניתנת למימוש',
            'rejected' => 'נדחה ע"י גורם טכני',
            'completed' => 'סיום טיפול',
            'canceled_by_user' => 'בוטל ע"י משתמש',
            'canceled_by_approver' => 'בוטל ע"י גורם טכני',
            'pending_file' => 'ממתין לקבצים',
            'pending_processing' =>'בתהליך אישור מול חברת ספק',
            'pending_approved' => 'ממתין למספר ספק',
            'approved_by_barber' => 'טופל ע"י הספר',
            'canceled_by_barber' => 'בוטלה ע"י הספר',
            'canceled_by_changing_time' => 'בוטלה עקב שינויי זמנים במספרה',
            'processing_by_control_officer' => 'ההזמנה בטיפול רמ"ד תו"ב',
            'vice_approver_approved' => 'הועברה לאישור סופי',
            'vice_approver_rejected' => 'הועברה לביטול סופי',
            'control_officer_approved' => 'אושרה ע"י רמ"ד תו"ב',
            'control_officer_rejected' => 'נדחתה ע"י רמ"ד תו"ב',
            'waiting_for_external_party' => 'ממתין לגורם חיצוני',
            'waiting_for_cancellation_approval' => 'ממתין לאישור ביטול',
            'interview_assignment' => 'הקצאה לתחקיר',
            'interview_scheduled' => 'נקבע מול המועמד',
            'interviewed' => 'תוחקר',
            'awaiting_clearance' => 'ממתין לקבלת הכשר',
            'clearance_granted' => 'קיבל הכשר ביטחוני',
            'in_service_desk' => 'בטיפול המוקד',
            'awaiting_infosec_approval' => 'ממתין לאישור ביטחון מידע',
        ];

        foreach ($statusTypes as $statusType => $statusTypeDisplayName) {
            $status = StatusBookingEnum::fromStatusName($statusType);

            Status::unguarded(fn () => Status::updateOrCreate(
                ['id' => $status->value],
                [
                    'name' => $statusType,
                    'display_name' => $statusTypeDisplayName,
                    'position' => $status->getPosition(),
                ]
            ));
        }
    }
}
