<?php

namespace App\Services;

use App\Enums\StatusBookingEnum;
use App\Models\Booking;
use App\Models\SyncConflict;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class RetiredBookingConflictService
{
    public const REASON = 'המבקש אינו פעיל במערכת: הבקשה נשארת מבוטלת, כמו כל הבקשות שלו';
    public const MOVED_REASON = 'המבקש עבר ליחידה אחרת: הבקשה נשארת מבוטלת, כמו כל הבקשות שלו ביחידה הקודמת';
    public const CLOSED_HERE_REASON = 'המזמין ביקש לבטל בקשה שכבר נסגרה כאן: היא נשארת סגורה, והסטטוס נשלח שוב לאפליקציה';
    public const APPOINTMENT_CANCELED_REASON = 'התור כבר בוטל כאן ואינו נפתח שוב: הוא נשאר מבוטל, והסטטוס נשלח שוב לאפליקציה';
    public const DECIDED_HERE_REASON = 'כבר התקבלה כאן החלטה, והאפליקציה רק מקדמת בקשות: ההחלטה נשארת, והסטטוס נשלח שוב לאפליקציה';

    public function __construct(private readonly AuditService $audit)
    {
    }

    public function canceledWithItsOwner(Booking $booking): ?string
    {
        if ((int) $booking->status_id !== StatusBookingEnum::CANCELED_BY_USER->value) {
            return null;
        }

        return match (true) {
            $booking->user()->where('is_deleted', true)->exists() => self::REASON,
            $booking->comments()->where('user_id', $booking->user_id)->where('comment', OpenBookingCancellationService::MOVED_BOOKING_COMMENT)->exists() => self::MOVED_REASON,
            default => null,
        };
    }

    public function keepDecision(Booking $booking, int $externalStatusId, string $reason): void
    {
        $before = ['internal_status_id' => (int) $booking->status_id, 'external_status_id' => $externalStatusId];

        $booking->forceFill([
            'ext_status_id' => $externalStatusId,
            'status_source' => 'internal',
            'status_changed_at' => now(),
            'version' => (int) $booking->version + 1,
            'is_status_exported' => false,
        ])->save();

        SyncConflict::query()->where('booking_id', $booking->id)->where('state', SyncConflict::STATE_OPEN)->update([
            'state' => SyncConflict::STATE_RESOLVED,
            'resolution' => SyncConflict::KEEP_INTERNAL,
            'resolved_by' => 'sync:import',
            'resolution_reason' => $reason,
            'resolved_at' => now(),
        ]);

        $this->audit->record([
            'actor_type' => 'system',
            'actor_id' => 'sync:import',
            'source' => 'automation',
            'action' => 'sync.conflict.auto_resolve',
            'entity_type' => 'booking',
            'entity_id' => $booking->serial_number,
            'booking_serial' => $booking->serial_number,
            'unit_id' => $booking->unit_id,
            'booking_type_id' => $booking->booking_type_id,
            'before' => $before,
            'after' => ['resolution' => SyncConflict::KEEP_INTERNAL, 'status_id' => (int) $booking->status_id],
            'reason' => $reason,
        ]);
    }

    public function settleOpen(): int
    {
        $settled = 0;

        $conflicts = SyncConflict::query()
            ->where('state', SyncConflict::STATE_OPEN)
            ->whereHas('booking', fn (Builder $bookings) => $bookings->where('status_id', StatusBookingEnum::CANCELED_BY_USER->value))
            ->orderBy('id')
            ->get();

        foreach ($conflicts as $conflict) {
            DB::transaction(function () use ($conflict, &$settled): void {
                $booking = Booking::query()->lockForUpdate()->find($conflict->booking_id);

                $reason = $booking === null ? null : $this->canceledWithItsOwner($booking);

                if ($reason === null) {
                    return;
                }

                $this->keepDecision($booking, (int) ($conflict->external_status_id ?? $booking->ext_status_id), $reason);
                $settled++;
            });
        }

        return $settled;
    }
}
