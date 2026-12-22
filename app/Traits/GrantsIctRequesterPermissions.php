<?php

namespace App\Traits;

use App\Enums\BookingTypeEnum;
use App\Enums\PermissionEnum;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Permission;

trait GrantsIctRequesterPermissions
{
    public function belongsToHatal(User $user): bool
    {
        $hatal = Unit::hatal();

        if ($hatal === null) {
            Log::notice('Login: no unit is linked to Vatican\'s "' . config('services.vatican.hatal_unit_name') . '", so no ביטחון מידע / תקשוב permissions were given automatically.');

            return false;
        }

        return $user->unit_id !== null && (int) $user->unit_id === (int) $hatal->id;
    }

    public function hatalOnlyBookingTypes(User $user): array
    {
        return $this->belongsToHatal($user) ? [] : [...BookingTypeEnum::infosecCases(), ...BookingTypeEnum::ictCases()];
    }

    protected function ensureIctRequesterPermissions(User $user): void
    {
        if (!$this->belongsToHatal($user)) {
            return;
        }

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
