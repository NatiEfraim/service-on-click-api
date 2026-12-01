<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Unit extends Model
{
    protected $fillable = [
        'name',
        'internal_name',
        'name_en',
        'code_num',
        'is_deleted',
        'created_at',
        'updated_at'
    ];

    protected $hidden = [
        'is_deleted',
        'created_at',
        'updated_at',
    ];

    /** Display name: the internal name, else the unit's letter. */
    public function displayName(): string
    {
        return $this->internal_name ?: $this->name;
    }

    /** The stable numeric code for the future export schema: what was set, else the row id. */
    public function codeNum(): int
    {
        return (int) ($this->code_num ?? $this->id);
    }

    public function departments()
    {
        return $this->hasMany(Department::class);
    }

    public function user()
    {
        return $this->hasMany(User::class);
    }

    public function booking()
    {
        return $this->hasMany(Booking::class);
    }

    public function formField()
    {
        return $this->hasMany(FormField::class);
    }

    public function bookingFilter()
    {
        return $this->hasMany(BookingFilter::class);
    }

    public function systemReference()
    {
        return $this->hasMany(SystemReference::class);
    }

    public function unitHasBookingType()
    {
        return $this->hasMany(UnitHasBookingType::class);
    }
    public function bookingTypeHasStatements()
    {
        return $this->hasMany(BookingTypeHasStatement::class);
    }
}
