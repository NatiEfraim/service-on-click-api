<?php

namespace App\Services;

use App\Enums\ActionTypeEnum;
use App\Enums\BookingTypeEnum;
use App\Enums\StatusBookingEnum;
use App\Models\ApplicationLog;
use App\Models\BarberBooking;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Support\Str;

class BookingStatusRecorder
{
    public function apply(
        Booking $booking,
        StatusBookingEnum $target,
        ?User $actor,
        string $source = 'internal',
        ?string $correlationId = null,
        ?ActionTypeEnum $actionType = null,
        array $attributes = [],
    ): string {
        $correlationId ??= (string) Str::uuid();
        $now = now();
        $webOnly = BookingTypeEnum::isWebOnlyId((int) $booking->booking_type_id);

        $booking->forceFill([
            ...$attributes,
            'status_id' => $target->value,
            'parked_status_id' => $booking->parkedStatusFor($target),
            'status_source' => $webOnly && $source === 'system' ? 'system' : 'internal',
            'status_changed_at' => $now,
            'version' => (int) $booking->version + 1,
            'is_status_exported' => $webOnly ? (bool) $booking->is_status_exported : false,
        ])->save();

        $this->log($booking, $target, $actor, $source, $correlationId, $actionType);

        if ($target->freesBarberSlot()) {
            BarberBooking::query()->where('booking_id', $booking->id)->update(['is_deleted' => true]);
        }

        return $correlationId;
    }

    public function log(Booking $booking, StatusBookingEnum $status, ?User $actor, string $source, string $correlationId, ?ActionTypeEnum $actionType = null): ApplicationLog
    {
        return ApplicationLog::query()->create([
            'booking_id' => $booking->id,
            'action_type_id' => ($actionType ?? $status->getActionType())->value,
            'status_id' => $status->value,
            'source' => $source,
            'correlation_id' => $correlationId,
            'user_id' => $actor?->id,
            // Not an echo of an entry from the mobile app.
            'is_exported' => false,
        ]);
    }
}
