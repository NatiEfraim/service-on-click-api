<?php

namespace App\Models;

use App\Enums\SupplierDetailEnum;
use Illuminate\Database\Eloquent\Model;

class BookingSupplierDetail extends Model
{
    protected $fillable = [
        'booking_id',
        'reference_number',
        'work_order_number',
        'supplier_name',
        'supplier_phone',
        'operations_room_number',
        'user_id',
    ];

    public function valueOf(SupplierDetailEnum $detail): ?string
    {
        return $this->getAttribute($detail->value);
    }

    public function booking()
    {
        return $this->belongsTo(Booking::class, 'booking_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
