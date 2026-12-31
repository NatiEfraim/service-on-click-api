<?php

use App\Domain\Org\DepartmentRules;
use App\Enums\BookingTypeEnum;
use App\Enums\RoleEnum;
use App\Models\BookingType;
use App\Models\BookingTypeHasRole;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const GUARD_NAME = 'passport';

    private const MANAGERS = [RoleEnum::ADMIN, RoleEnum::APPROVER, RoleEnum::VICE_APPROVER, RoleEnum::BARBER];

    public function up(): void
    {
        if (!Role::query()->exists()) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Role::unguarded(fn () => Role::query()->updateOrCreate(
            ['id' => RoleEnum::CONTROL_OFFICER->value],
            [
                'name' => RoleEnum::CONTROL_OFFICER->toSpatieRoleName(),
                'display_name' => RoleEnum::CONTROL_OFFICER->getPermissionDisplayName(),
                'guard_name' => self::GUARD_NAME,
            ],
        ));

        $types = BookingType::query()->whereIn('id', RoleEnum::CONTROL_OFFICER->controlOfficerBookingTypeIds())->get(['id', 'display_name']);

        foreach ($types as $type) {
            BookingTypeHasRole::query()->firstOrCreate(['booking_type_id' => $type->id, 'role_id' => RoleEnum::CONTROL_OFFICER->value]);

            Permission::query()->updateOrCreate(
                ['name' => RoleEnum::CONTROL_OFFICER->toPermissionEnum()->keyForId((int) $type->id), 'guard_name' => self::GUARD_NAME],
                ['display_name' => RoleEnum::CONTROL_OFFICER->getPermissionDisplayName() . ' ' . $type->display_name],
            );
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->giveItToTodaysOfficers($types->pluck('id')->map(fn ($id): int => (int) $id)->all());
        User::markWaiting($this->holdersOf([...self::MANAGERS, ...RoleEnum::controlOfficerRoles()], BookingTypeEnum::mobileSyncedIds()));
    }

    public function down(): void
    {
        $names = array_map(RoleEnum::CONTROL_OFFICER->toPermissionEnum()->keyForId(...), RoleEnum::CONTROL_OFFICER->controlOfficerBookingTypeIds());

        User::markWaiting($this->holdersOf([RoleEnum::CONTROL_OFFICER], RoleEnum::CONTROL_OFFICER->controlOfficerBookingTypeIds()));
        Permission::query()->whereIn('name', $names)->delete();
        BookingTypeHasRole::query()->where('role_id', RoleEnum::CONTROL_OFFICER->value)->delete();
        Role::query()->whereKey(RoleEnum::CONTROL_OFFICER->value)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function giveItToTodaysOfficers(array $typeIds): void
    {
        $typeIdsByUnit = DB::table('unit_has_booking_types')
            ->whereIn('booking_type_id', $typeIds)
            ->get(['unit_id', 'booking_type_id'])
            ->groupBy('unit_id')
            ->map(fn ($links): array => $links->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->all());

        foreach (RoleEnum::controlOfficerRolesWithStage() as $role) {
            foreach (User::query()->whereIn('id', $this->holdersOf([$role], $role->controlOfficerBookingTypeIds()))->get() as $officer) {
                $ofTheUnit = $typeIdsByUnit[$officer->unit_id] ?? [];

                if ($officer->is_deleted || $ofTheUnit === [] || !DepartmentRules::isSharedWithMobile($officer->department)) {
                    continue;
                }

                $officer->assignRole(RoleEnum::CONTROL_OFFICER->value);
                $officer->givePermissionTo(array_map(RoleEnum::CONTROL_OFFICER->toPermissionEnum()->keyForId(...), $ofTheUnit));
            }
        }
    }

    private function holdersOf(array $roles, array $typeIds): array
    {
        $names = [];

        foreach ($roles as $role) {
            foreach ($typeIds as $typeId) {
                $names[] = $role->toPermissionEnum()->keyForId($typeId);
            }
        }

        return DB::table('model_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'model_has_permissions.permission_id')
            ->where('model_has_permissions.model_type', (new User())->getMorphClass())
            ->whereIn('permissions.name', $names)
            ->distinct()
            ->pluck('model_has_permissions.model_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }
};
