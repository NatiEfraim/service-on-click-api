<?php

use App\Enums\BookingTypeEnum;
use App\Enums\RoleEnum;
use App\Models\BookingType;
use App\Models\BookingTypeHasRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const GUARD_NAME = 'passport';

    private const NEW_ROLES = [RoleEnum::VICE_APPROVER, RoleEnum::BARBER];

    public function up(): void
    {
        $barberBooking = BookingType::query()->find(BookingTypeEnum::BARBER_BOOKING->getBookingTypeId());

        if ($barberBooking === null || !Role::query()->exists()) {
            return;
        }

        Role::unguarded(fn () => Role::query()->updateOrCreate(
            ['id' => RoleEnum::BARBER->value],
            [
                'name' => RoleEnum::BARBER->toSpatieRoleName(),
                'display_name' => RoleEnum::BARBER->getPermissionDisplayName(),
                'guard_name' => self::GUARD_NAME,
            ],
        ));

        foreach (self::NEW_ROLES as $role) {
            BookingTypeHasRole::query()->firstOrCreate(['booking_type_id' => $barberBooking->id, 'role_id' => $role->value]);

            Permission::query()->updateOrCreate(
                ['name' => $role->toPermissionEnum()->keyForId((int) $barberBooking->id), 'guard_name' => self::GUARD_NAME],
                ['display_name' => $role->getPermissionDisplayName() . ' ' . $barberBooking->display_name],
            );
        }
    }

    public function down(): void
    {
        $bookingTypeId = BookingTypeEnum::BARBER_BOOKING->getBookingTypeId();

        foreach (self::NEW_ROLES as $role) {
            $this->takeFromUnits($bookingTypeId, $role);
            Permission::query()->where('name', $role->toPermissionEnum()->keyForId($bookingTypeId))->delete();
            BookingTypeHasRole::query()->where('booking_type_id', $bookingTypeId)->where('role_id', $role->value)->delete();
        }

        Role::query()->whereKey(RoleEnum::BARBER->value)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function takeFromUnits(int $bookingTypeId, RoleEnum $role): void
    {
        if (!Schema::hasTable('user_unit_roles')) {
            return;
        }

        $held = DB::table('user_unit_roles')->where('booking_type_id', $bookingTypeId)->where('role_id', $role->value);
        $rowIds = (clone $held)->distinct()->pluck('user_unit_id');
        $held->delete();

        DB::table('user_units')
            ->whereIn('id', $rowIds)
            ->whereNotExists(fn (Builder $roles) => $roles->from('user_unit_roles')->whereColumn('user_unit_roles.user_unit_id', 'user_units.id'))
            ->delete();
    }
};
