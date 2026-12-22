<?php

namespace Database\Seeders\ProdSeeders;

use App\Models\Unit;

use Illuminate\Database\Seeder;

class UnitSeeder extends Seeder
{
    private const DISPLAY_NAMES = [
        'H' => 'חט"ל',
        'M' => 'מקטנא"ר',
    ];

    public function run(): void
    {
        foreach (['H', 'N', 'M', 'R'] as $index => $name) {
            $unit = Unit::unguarded(fn () => Unit::firstOrCreate(
                ['id' => $index + 1],
                ['name' => $name]
            ));

            if (blank($unit->internal_name) && isset(self::DISPLAY_NAMES[$name])) {
                $unit->internal_name = self::DISPLAY_NAMES[$name];
                $unit->save();
            }
        }
    }
}
