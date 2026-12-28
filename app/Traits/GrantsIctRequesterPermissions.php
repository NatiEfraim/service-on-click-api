<?php

namespace App\Traits;

use App\Enums\BookingTypeEnum;
use App\Enums\PermissionEnum;
use App\Models\User;
use Spatie\Permission\Models\Permission;

trait GrantsIctRequesterPermissions
{
    protected function ensureIctRequesterPermissions(User $user): void
    {
        $typeIds = array_values(array_filter(array_map(
            fn (BookingTypeEnum $type): ?int => $type->getBookingTypeId(),
            BookingTypeEnum::ictCases(),
        )));

        if ($typeIds === []) {
            return;
        }

        $needed  = array_map(fn (int $id): string => PermissionEnum::USER->keyForId($id), $typeIds);
        $owned   = $user->getAllPermissions()->pluck('name')->all();
        $missing = array_diff($needed, $owned);

        if ($missing === []) {
            return;
        }

        $permissions = Permission::query()->whereIn('name', array_values($missing))->get();

        if ($permissions->isEmpty()) {
            return;
        }

        $user->givePermissionTo($permissions);
    }
}
