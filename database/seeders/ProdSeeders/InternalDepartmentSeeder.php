<?php

namespace Database\Seeders\ProdSeeders;

use App\Enums\DepartmentEnum;
use App\Enums\UnitEnum;
use App\Models\Department;
use Illuminate\Database\Seeder;

/**
 * The INTERNAL departments the product named (2026-12-01): under חט"ל (H) two beside the shared six, and the three of
 * מקטנא"ר (M). Internal means the mobile app never hears of them - their ids land above the shared block, they export
 * as null in the users file, and a רמ"ד תו"ב cannot belong to them (DepartmentRules). N and R get none: the super
 * admin fills those units on the web.
 *
 * A BOOTSTRAP, not a sync: each unit is seeded only while it has NO internal department rows at all, so whatever the
 * super admin later renames, archives or deletes on the org screen is never fought or resurrected by a re-run.
 */
class InternalDepartmentSeeder extends Seeder
{
    public function run(): void
    {
        $this->bootstrap(UnitEnum::H->value, ['נס"א', 'לשכת רחט"ל']);
        $this->bootstrap(UnitEnum::M->value, ['אחזקה והפעלה', 'תוא"ם', 'לשכת מקטנא"ר']);
    }

    /** @param array<int, string> $names */
    private function bootstrap(int $unitId, array $names): void
    {
        $sharedIds = array_map(fn (DepartmentEnum $department): int => $department->value, DepartmentEnum::cases());

        $hasInternalRows = Department::query()
            ->where('unit_id', $unitId)
            ->whereNotIn('id', $sharedIds)
            ->exists();

        if ($hasInternalRows) {
            return;
        }

        foreach ($names as $name) {
            Department::query()->create(['unit_id' => $unitId, 'name' => $name, 'is_active' => true]);
        }
    }
}
