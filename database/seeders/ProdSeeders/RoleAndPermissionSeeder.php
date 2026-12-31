<?php

namespace Database\Seeders\ProdSeeders;

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\BookingType;
use App\Models\BookingTypeHasRole;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleAndPermissionSeeder extends Seeder
{
    private const GUARD_NAME = 'passport';

    private const ROLES = [
        RoleEnum::SUPER_ADMIN,
        RoleEnum::ADMIN,
        RoleEnum::APPROVER,
        RoleEnum::VICE_APPROVER,
        RoleEnum::USER,
        RoleEnum::TRANSPORTATION_CONTROL_OFFICER,
        RoleEnum::OUT_UNIT_FOOD_CONTROL_OFFICER,
        RoleEnum::BARBER,
        RoleEnum::CONTROL_OFFICER,
        RoleEnum::INFOSEC_OFFICER,
        RoleEnum::ICT_HANDLER,
        RoleEnum::DEPARTMENT_SECURITY_OFFICER,
        RoleEnum::INTERVIEW_COORDINATOR,
        RoleEnum::ADMIN_ICT,
        RoleEnum::ADMIN_INFOSEC,
    ];

    public function run(): void
    {
        try {
            DB::beginTransaction();

            app()[PermissionRegistrar::class]->forgetCachedPermissions();

            $this->createRoles();
            (new BookingTypeHasRoleSeeder())->run();
            $this->createPermissions();

            app()[PermissionRegistrar::class]->forgetCachedPermissions();

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('RoleAndPermissionSeeder failed message:' . $e->getMessage());
            throw $e;
        }
    }

    private function createRoles(): void
    {
        foreach (self::ROLES as $roleEnum) {
            Role::unguarded(fn() => Role::updateOrCreate(
                [
                    'id' => $roleEnum->value,
                ],
                [
                    'name' => $roleEnum->toSpatieRoleName(),
                    'display_name' => $roleEnum->getPermissionDisplayName(),
                    'guard_name' => self::GUARD_NAME,
                ]
            ));
        }
    }

    private function createPermissions(): void
    {
        $bookingTypes = BookingType::query()->get(['id', 'display_name']);

        $roleIdsByBookingTypeId = BookingTypeHasRole::query()
            ->get(['booking_type_id', 'role_id'])
            ->groupBy('booking_type_id')
            ->map(fn($rows) => $rows->pluck('role_id')->map(fn($id) => (int) $id)->unique());

        $expected = [];

        foreach ($bookingTypes as $bookingType) {
            $roleIds = $roleIdsByBookingTypeId->get($bookingType->id) ?? collect();

            foreach ($roleIds as $roleId) {
                $roleEnum = RoleEnum::tryFrom($roleId);

                if (!$roleEnum) {
                    continue;
                }

                $permissionName = $roleEnum->toPermissionEnum()->keyForId($bookingType->id);

                if (!$permissionName) {
                    continue;
                }

                $expected[$permissionName] = true;

                Permission::updateOrCreate(
                    [
                        'name' => $permissionName,
                        'guard_name' => self::GUARD_NAME,
                    ],
                    [
                        'display_name' => $this->roleLabelForType($roleEnum, (int) $bookingType->id) . ' ' . $bookingType->display_name,
                    ]
                );
            }
        }

        foreach (Permission::query()->where('guard_name', self::GUARD_NAME)->get() as $permission) {
            if (PermissionEnum::parsePermissionName($permission->name) !== null && !isset($expected[$permission->name])) {
                Permission::query()->whereKey($permission->id)->delete();
            }
        }
    }

    private function roleLabelForType(RoleEnum $roleEnum, int $bookingTypeId): string
    {
        if ($roleEnum === RoleEnum::VICE_APPROVER && in_array($bookingTypeId, \App\Domain\Workflow\Routes\IctServiceDeskRoute::bookingTypeIds(), true)) {
            return 'נציג מוקד';
        }

        return $roleEnum->getPermissionDisplayName();
    }
}
