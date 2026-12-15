<?php

namespace App\Models;

use App\Traits\HasApplicationId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BookingType extends Model
{
    // application_id (2026-12-13): what the mobile application knows the booking type by - the row id until somebody
    // sets another. The org file carries it with the name, as it carries a unit's and a department's.
    use HasApplicationId;

    protected $fillable = [
        'name',
        'application_id',
        'display_name',
        'description',
        'icon',
        'is_outsource',
        'url',
        'position',
        'has_group',
        'requires_attachment',
    ];


    protected $hidden = [
        // Only the org file needs it; no screen reads it.
        'application_id',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'requires_attachment' => 'boolean',
    ];

    protected static function booted(): void
    {
        // Every unit and every department of the org file lists the application's booking types by application_id and
        // name: a change to either goes out to the whole tree. (The deploy seeder rewrites a type under its own name,
        // so it changes nothing here.)
        static::updated(function (BookingType $bookingType): void {
            if ($bookingType->wasChanged(['application_id', 'name'])) {
                Unit::markWaiting(Unit::query()->pluck('id')->all());
            }
        });
    }

    public function booking()
    {
        return $this->hasMany(Booking::class);
    }

    public function systemReference()
    {
        return $this->hasMany(SystemReference::class);
    }

    public function formField()
    {
        return $this->hasMany(FormField::class);
    }
    public function bookingFilter()
    {
        return $this->hasMany(BookingFilter::class);
    }
    public function unitHasBookingType()
    {
        return $this->hasMany(UnitHasBookingType::class);
    }
    public function bookingTypeHasStatements()
    {
        return $this->hasMany(BookingTypeHasStatement::class);
    }
    public function groupBookingTypeHasBookingType()
    {
        return $this->hasMany(GroupBookingTypeHasBookingType::class);
    }
    public function groupBookingTypes()
    {
        return $this->belongsToMany(GroupBookingType::class, 'group_booking_type_has_booking_types', 'booking_type_id', 'group_booking_id');
    }

    public function bookingTypeHasStatuses()
    {
        return $this->hasMany(BookingTypeHasStatus::class);
    }

    public function statuses()
    {
        return $this->belongsToMany(Status::class, 'booking_type_has_statuses', 'booking_type_id', 'status_id');
    }

    public function bookingTypeHasRoles()
    {
        return $this->hasMany(BookingTypeHasRole::class);
    }

    public function roles()
    {
        return $this->belongsToMany(\Spatie\Permission\Models\Role::class, 'booking_type_has_roles', 'booking_type_id', 'role_id');
    }

    public function bookingRestrictionDates(): HasMany
    {
        return $this->hasMany(BookingRestrictionDate::class);
    }
}
