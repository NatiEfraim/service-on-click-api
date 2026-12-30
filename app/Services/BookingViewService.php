<?php

namespace App\Services;

use App\Exceptions\DomainError;
use App\Models\ApplicationLog;
use App\Models\Booking;
use App\Models\BookingView;
use App\Models\User;
use App\Support\AccessScope;

class BookingViewService
{
    private const CHUNK = 1000;

    public function markSeen(AccessScope $scope, int $serial): void
    {
        $booking = Booking::query()->where('serial_number', $serial)->first();

        if ($booking === null || !$scope->canSee($booking)) {
            throw new DomainError('לא נמצא', 404);
        }

        BookingView::query()->insertOrIgnore([
            'user_id' => $scope->user->id,
            'booking_id' => $booking->id,
            'seen_at' => now(),
        ]);
    }

    public function seenIds(User $user, array $bookingIds): array
    {
        $seen = [];

        foreach (array_chunk($bookingIds, self::CHUNK) as $chunk) {
            $opened = BookingView::query()->openedByThePersonOrEverybody($user)->whereIn('booking_id', $chunk)->select('booking_id');
            $handled = ApplicationLog::query()->where('user_id', $user->id)->whereIn('booking_id', $chunk)->select('booking_id');

            foreach ($opened->toBase()->union($handled->toBase())->pluck('booking_id') as $bookingId) {
                $seen[(int) $bookingId] = true;
            }
        }

        return $seen;
    }
}
