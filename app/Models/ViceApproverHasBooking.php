<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ViceApproverHasBooking extends Model
{
    protected $fillable = [
        'user_id',
        'booking_id',
        'approved_by_vice_approver',
        'is_deleted',
    ];

    protected $hidden = [
        'updated_at',
        'created_at',
    ];

    public static function remember(int $bookingId, int $userId, bool $approved, ?\DateTimeInterface $answeredAt = null): void
    {
        $answeredAt = Carbon::instance($answeredAt ?? now());
        $row = static::query()->firstOrNew(['booking_id' => $bookingId, 'user_id' => $userId]);

        if ($row->exists && $row->updated_at?->gt($answeredAt)) {
            return;
        }

        $row->fill(['approved_by_vice_approver' => $approved, 'is_deleted' => false]);
        $row->created_at ??= $answeredAt;
        $row->updated_at = $answeredAt;

        static::withoutTimestamps(fn () => $row->save());
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'booking_id');
    }
}
