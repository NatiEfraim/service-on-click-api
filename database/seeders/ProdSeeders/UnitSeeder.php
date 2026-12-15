<?php

namespace Database\Seeders\ProdSeeders;

use App\Models\Unit;

use Illuminate\Database\Seeder;

class UnitSeeder extends Seeder
{
    /** The display names the product named (2026-12-01). N and R deliberately stay nameless - the super admin fills them on the web. */
    private const DISPLAY_NAMES = [
        'H' => 'חט"ל',
        'M' => 'מקטנא"ר',
    ];

    public function run(): void
    {
        // Ids are pinned to UnitEnum (H = 1, N = 2, M = 3, R = 4); other seeders rely on them. The letter is given only
        // when the unit is created: the super admin may change it on the organization screen (2026-12-13), and UnitEnum
        // finds the four units by these ids, not by their letters - so a later run never puts the old letter back.
        foreach (['H', 'N', 'M', 'R'] as $index => $name) {
            $unit = Unit::unguarded(fn () => Unit::firstOrCreate(
                ['id' => $index + 1],
                ['name' => $name]
            ));

            // A bootstrap only: a display name the super admin set (or cleared to something else) on the web is never overwritten.
            if (blank($unit->internal_name) && isset(self::DISPLAY_NAMES[$name])) {
                $unit->internal_name = self::DISPLAY_NAMES[$name];
                $unit->save();
            }
        }
    }
}
