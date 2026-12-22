<?php

namespace Database\Seeders\ProdSeeders;

use App\Enums\DepartmentEnum;
use App\Enums\UnitEnum;
use App\Models\Department;
use Illuminate\Database\Seeder;

class InternalDepartmentSeeder extends Seeder
{
    public function run(): void
    {
        $this->bootstrap(UnitEnum::H->value, ['נס"א', 'לשכת רחט"ל']);
        $this->bootstrap(UnitEnum::M->value, ['אחזקה והפעלה', 'תוא"ם', 'לשכת מקטנא"ר']);
    }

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
