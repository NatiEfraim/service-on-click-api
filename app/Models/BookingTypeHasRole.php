<?php

namespace App\Models;

use App\Enums\RoleEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Role;

class BookingTypeHasRole extends Model
{
    protected $fillable = [
        'booking_type_id',
        'role_id',
    ];

    protected $hidden = [
        'updated_at',
        'created_at',
    ];

    public function bookingType()
    {
        return $this->belongsTo(BookingType::class, 'booking_type_id');
    }

    public function role()
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    public static function approverManagementRoleEnums(): Collection
    {
        // Commanders are appointed on the super admin's screen, never handed out from the roles screen; the plain
        // requester flag (USER) has its own switch there.
        $excludedRoleIds = [
            RoleEnum::SUPER_ADMIN->value,
            RoleEnum::USER->value,
            ...array_map(fn (RoleEnum $commander): int => $commander->value, RoleEnum::commanderRoles()),
        ];

        return static::query()
            ->whereNotIn('role_id', $excludedRoleIds)
            ->distinct()
            ->pluck('role_id')
            ->map(fn($roleId) => RoleEnum::tryFrom((int) $roleId))
            ->filter()
            ->values();
    }
}
