<?php

namespace App\Models;

use App\Traits\MarksExportedRows;
use Illuminate\Database\Eloquent\Model;

class Unit extends Model
{
    use MarksExportedRows;

    protected $fillable = [
        'name',
        'internal_name',
        'name_en',
        'code_num',
        'is_exported',
        'is_deleted',
        'created_at',
        'updated_at'
    ];

    protected $hidden = [
        'is_exported',
        'is_deleted',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'is_exported' => 'boolean',
        'is_deleted' => 'boolean',
    ];

    protected static function booted(): void
    {
        // A field the org file carries changed: the unit goes out again in the next org file - a deleted unit too, one
        // last time, with is_deleted true. markExported() writes with toBase(), which fires no event, so marking a unit
        // as sent does not reset it here.
        static::updating(function (Unit $unit): void {
            if ($unit->isDirty(['name', 'code_num', 'is_deleted']) && !$unit->isDirty('is_exported')) {
                $unit->is_exported = false;
            }
        });
    }

    /** Display name: the internal name, else the unit's letter. */
    public function displayName(): string
    {
        return $this->internal_name ?: $this->name;
    }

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
