<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BookingView extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'booking_id',
        'seen_at',
    ];

    protected $casts = [
        'seen_at' => 'datetime',
    ];

    public function scopeOpenedByThePersonOrEverybody(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $query): Builder => $query->where('user_id', $user->id)->orWhereNull('user_id'));
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function booking()
    {
        return $this->belongsTo(Booking::class, 'booking_id');
    }
}
