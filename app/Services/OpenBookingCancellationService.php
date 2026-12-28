<?php

namespace App\Services;

use App\Enums\StatusBookingEnum;
use App\Models\Booking;
use App\Models\Comment;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class OpenBookingCancellationService
{
    public const RETIRED_BOOKING_COMMENT = 'בקשה בוטלה באופן אוטומטי עקב משתמש שאינו פעיל במערכת';
    public const MOVED_BOOKING_COMMENT = 'בקשה זו בוטלה עקב משתמש שאינו זמין במערכת.';

    public function __construct(
        private readonly BookingStatusRecorder $recorder,
        private readonly AuditService $audit,
    ) {
    }

    public function openOf(array $userIds): Builder
    {
        return Booking::query()->whereIn('user_id', $userIds)->whereNotIn('status_id', StatusBookingEnum::terminalIds());
    }

    public function cancelOfWhoLeft(User $user, string $reason): array
    {
        return $this->cancel($user, self::RETIRED_BOOKING_COMMENT, 'booking.canceled_requester_inactive', $reason);
    }

    public function cancelOfWhoMoved(User $user, Unit $to): array
    {
        return $this->cancel($user, self::MOVED_BOOKING_COMMENT, 'booking.canceled_requester_moved', "המבקש עבר ליחידה {$to->displayName()}");
    }

    private function cancel(User $user, string $comment, string $action, string $reason): array
    {
        $serials = [];

        foreach ($this->openOf([(int) $user->id])->orderBy('id')->lockForUpdate()->get() as $booking) {
            $before = ['status_id' => (int) $booking->status_id, 'version' => (int) $booking->version];
            $correlationId = $this->recorder->apply($booking, StatusBookingEnum::CANCELED_BY_USER, $user, 'system');
            Comment::query()->create(['booking_id' => $booking->id, 'user_id' => $user->id, 'comment' => $comment]);

            $this->audit->record([
                'action' => $action,
                'entity_type' => 'booking',
                'entity_id' => $booking->serial_number,
                'booking_serial' => $booking->serial_number,
                'unit_id' => $booking->unit_id,
                'booking_type_id' => $booking->booking_type_id,
                'source' => 'automation',
                'before' => $before,
                'after' => ['status_id' => StatusBookingEnum::CANCELED_BY_USER->value, 'version' => (int) $booking->version],
                'reason' => $reason,
                'correlation_id' => $correlationId,
            ]);

            $serials[] = $booking->serial_number === null ? (int) $booking->id : (int) $booking->serial_number;
        }

        return $serials;
    }
}
