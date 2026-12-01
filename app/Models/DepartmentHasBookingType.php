<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Which booking types a department is wired to (the org screen's choice); the shape of UnitHasBookingType, one level down. */
class DepartmentHasBookingType extends Model
{
    protected $fillable = [
        'department_id',
        'booking_type_id',
    ];

    protected $hidden = [
        'updated_at',
        'created_at',
    ];

    public function department()
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function bookingType()
    {
        return $this->belongsTo(BookingType::class, 'booking_type_id');
    }
}
