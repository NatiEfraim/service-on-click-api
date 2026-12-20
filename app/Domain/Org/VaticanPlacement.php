<?php

namespace App\Domain\Org;

use App\Models\Department;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The unit and the department of the person a request is about (מתן סיווג, form 14), who may serve in any unit at all.
 *
 *   the unit         one Vatican knows, by the name Vatican gives it - the very name the person lookup fills in
 *   the department   one of the departments the super admin gave that unit on the organization screen; typed for a unit
 *                    that has none
 *
 * What Vatican holds for the person wins, as long as the unit's own departments allow it (departmentFor()).
 */
final class VaticanPlacement
{
    /** form_fields.options_source of the two fields. */
    public const UNITS = 'vatican_units';

    public const DEPARTMENTS = 'vatican_unit_departments';

    /** @return Collection<int, Unit> */
    public static function units(): Collection
    {
        return Unit::withVatican()->whereNotNull('vatican_id')->where('is_active', true)->orderBy('vatican_name')->get();
    }

    /** @return Collection<int, Department> the departments of all those units, each with its unit */
    public static function departments(): Collection
    {
        return self::departmentsQuery()->with('unit')->orderBy('unit_id')->orderBy('name')->get();
    }

    /** @return array<int, string> the names of one unit's departments, by the unit's Vatican name */
    public static function departmentsOf(?string $unitName): array
    {
        return self::departmentsQuery($unitName ?? '')->orderBy('name')->pluck('name')->all();
    }

    /**
     * What the department Vatican gives a person becomes on the request: as it is for a unit without departments of its own,
     * and for the others the one of them it names. Null - not one of them, or no unit to look in - leaves it to the requester.
     */
    public static function departmentFor(?string $unitName, string $department): ?string
    {
        if ($unitName === null || trim($unitName) === '') {
            return null;
        }

        $own = self::departmentsOf($unitName);

        if ($own === []) {
            return $department;
        }

        foreach ($own as $name) {
            if (self::plain($name) === self::plain($department)) {
                return $name;
            }
        }

        return null;
    }

    private static function departmentsQuery(?string $unitName = null): Builder
    {
        return Department::query()
            ->where('is_active', true)
            ->where('is_deleted', false)
            ->whereHas('unit', fn (Builder $unit) => $unit
                ->whereNotNull('vatican_id')
                ->where('is_active', true)
                ->where('is_deleted', false)
                ->when($unitName !== null, fn (Builder $query) => $query->where('vatican_name', $unitName)));
    }

    /** Quotes, gershayim and spaces aside: לשכת רחט"ל and לשכת רחט״ל are one department. */
    private static function plain(string $name): string
    {
        return (string) preg_replace('/[\s"\'״׳“”]+/u', '', $name);
    }
}
