<?php

namespace Database\Seeders;

use Database\Seeders\ProdSeeders\ActionTypeSeeder;
use Database\Seeders\ProdSeeders\BookingTypeHasStatusSeeder;
use Database\Seeders\ProdSeeders\BookingTypeSeeder;
use Database\Seeders\ProdSeeders\IctFormFieldSeeder;
use Database\Seeders\ProdSeeders\IctOptionFieldSeeder;
use Database\Seeders\ProdSeeders\InfosecFormFieldSeeder;
use Database\Seeders\ProdSeeders\InfosecOptionFieldSeeder;
use Database\Seeders\ProdSeeders\RoleAndPermissionSeeder;
use Database\Seeders\ProdSeeders\StatusSeeder;
use Database\Seeders\ProdSeeders\UnitHasBookingTypeSeeder;
use Illuminate\Database\Seeder;

class InfosecIctSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            BookingTypeSeeder::class,
            RoleAndPermissionSeeder::class,
            StatusSeeder::class,
            ActionTypeSeeder::class,
            BookingTypeHasStatusSeeder::class,
            InfosecFormFieldSeeder::class,
            IctFormFieldSeeder::class,
            InfosecOptionFieldSeeder::class,
            IctOptionFieldSeeder::class,
            UnitHasBookingTypeSeeder::class,
        ]);
    }
}
