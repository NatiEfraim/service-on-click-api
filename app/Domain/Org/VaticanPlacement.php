<?php

namespace App\Domain\Org;

use App\Models\Department;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final class VaticanPlacement
{
    public const UNITS = 'vatican_units';

    public const DEPARTMENTS = 'vatican_unit_departments';

    public static function units(): Collection
    {
        return Unit::withVatican()->whereNotNull('vatican_id')->where('is_active', true)->orderBy('vatican_name')->get();
    }

    public static function departments(): Collection
    {
        return self::departmentsQuery()->with('unit')->orderBy('unit_id')->orderBy('name')->get();
    }

    public static function departmentsOf(?string $unitName): array
    {
        return self::departmentsQuery($unitName ?? '')->orderBy('name')->pluck('name')->all();
    }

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

    private static function plain(string $name): string
    {
        return (string) preg_replace('/[\s"\'״׳“”]+/u', '', $name);
    }
}
