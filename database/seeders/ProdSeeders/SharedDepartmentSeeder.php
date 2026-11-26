<?php

namespace Database\Seeders\ProdSeeders;

use App\Enums\DepartmentEnum;
use App\Enums\UnitEnum;
use App\Models\Department;
use Illuminate\Database\Seeder;

/**
 * The departments of the רמ"ד תו"ב under unit H, PINNED to the ids shared with the mobile app (DepartmentEnum): the users
 * file, the bookings file and the xlsx all carry these raw ids. Safe to run again. Every row is checked BEFORE anything is
 * written: an id taken by another department, or one of these names sitting at another id, stops the run with the exact
 * conflict - nothing is renumbered silently. Departments created on the organization screen keep their own (higher) ids.
 */
class SharedDepartmentSeeder extends Seeder
{
    public function run(): void
    {
        $unitId = UnitEnum::H->value;
        $conflicts = [];

        foreach (DepartmentEnum::cases() as $department) {
            $occupant = Department::query()->find($department->value);

            if ($occupant && ((int) $occupant->unit_id !== $unitId || DepartmentEnum::fromName($occupant->name) !== $department)) {
                $conflicts[] = "id {$department->value} is taken by \"{$occupant->name}\" (unit {$occupant->unit_id}), it must be \"{$department->displayName()}\"";
            }

            $sameName = Department::query()
                ->where('unit_id', $unitId)
                ->where('id', '!=', $department->value)
                ->get(['id', 'name'])
                ->first(fn (Department $row): bool => DepartmentEnum::fromName($row->name) === $department);

            if ($sameName) {
                $conflicts[] = "\"{$department->displayName()}\" sits at id {$sameName->id}, it must be id {$department->value}";
            }
        }

        if ($conflicts !== []) {
            throw new \RuntimeException(
                'SharedDepartmentSeeder: the shared department ids are taken - nothing was written: ' . implode('; ', $conflicts)
                . '. Move those rows (and the users pointing at them) first - see the guide, section "Before you start".'
            );
        }

        foreach (DepartmentEnum::cases() as $department) {
            $row = Department::query()->find($department->value) ?? new Department();
            $row->id = $department->value;

            $row->fill([
                'unit_id' => $unitId,
                'name' => $department->displayName(),
                'is_active' => true,
            ])->save();
        }
    }
}
