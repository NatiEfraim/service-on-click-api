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

    public function __construct(private readonly AuditService $audit)
    {
    }

    public function ownerLeft(Booking $booking): bool
    {
        return (int) $booking->status_id === StatusBookingEnum::CANCELED_BY_USER->value
            && $booking->user()->where('is_deleted', true)->exists();
    }

    public function keepCancel(Booking $booking, int $externalStatusId): void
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
            'resolution_reason' => self::REASON,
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
            'reason' => self::REASON,
        ]);
    }

    public function settleOpen(): int
    {
        $settled = 0;

        $conflicts = SyncConflict::query()
            ->where('state', SyncConflict::STATE_OPEN)
            ->whereHas('booking', fn (Builder $bookings) => $bookings
                ->where('status_id', StatusBookingEnum::CANCELED_BY_USER->value)
                ->whereHas('user', fn (Builder $owners) => $owners->where('is_deleted', true)))
            ->orderBy('id')
            ->get();

        foreach ($conflicts as $conflict) {
            DB::transaction(function () use ($conflict, &$settled): void {
                $booking = Booking::query()->lockForUpdate()->find($conflict->booking_id);

                if ($booking === null || !$this->ownerLeft($booking)) {
                    return;
                }

                $this->keepCancel($booking, (int) ($conflict->external_status_id ?? $booking->ext_status_id));
                $settled++;
            });
        }

        return $settled;
    }
}
