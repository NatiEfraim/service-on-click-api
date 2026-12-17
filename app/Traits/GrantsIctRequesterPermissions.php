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
    /**
     * Whether the login may hand out the ביטחון מידע and תקשוב requester permissions on its own: only to a person of
     * חט"ל (Unit::hatal()). A super admin may still grant them to anyone by hand. When חט"ל cannot be found, nobody
     * gets them automatically (and it is logged), rather than everybody.
     */
    public function belongsToHatal(User $user): bool
    {
        $hatal = Unit::hatal();

        if ($hatal === null) {
            Log::notice('Login: no unit is linked to Vatican\'s "' . config('services.vatican.hatal_unit_name') . '", so no ביטחון מידע / תקשוב permissions were given automatically.');

            return false;
        }

        return $user->unit_id !== null && (int) $user->unit_id === (int) $hatal->id;
    }

    /** The automatic ביטחון מידע and תקשוב types a login leaves out for a person who is not of חט"ל. @return array<int, BookingTypeEnum> */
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
