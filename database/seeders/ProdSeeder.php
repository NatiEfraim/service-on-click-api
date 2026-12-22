<?php

namespace Database\Seeders;

use Database\Seeders\ProdSeeders\ActionTypeSeeder;
use Database\Seeders\ProdSeeders\BookingTypeHasStatementSeeder;
use Database\Seeders\ProdSeeders\BookingTypeHasStatusSeeder;
use Database\Seeders\ProdSeeders\BookingTypeSeeder;
use Database\Seeders\ProdSeeders\FieldTypeSeeder;
use Database\Seeders\ProdSeeders\FormFieldSeeder;
use Database\Seeders\ProdSeeders\IctFormFieldSeeder;
use Database\Seeders\ProdSeeders\IctOptionFieldSeeder;
use Database\Seeders\ProdSeeders\InfosecFormFieldSeeder;
use Database\Seeders\ProdSeeders\InfosecOptionFieldSeeder;
use Database\Seeders\ProdSeeders\InternalDepartmentSeeder;
use Database\Seeders\ProdSeeders\OptionFieldSeeder;
use Database\Seeders\ProdSeeders\RoleAndPermissionSeeder;
use Database\Seeders\ProdSeeders\SharedDepartmentSeeder;
use Database\Seeders\ProdSeeders\StatusSeeder;
use Database\Seeders\ProdSeeders\SystemDomainContractSeeder;
use Database\Seeders\ProdSeeders\SystemReferencesSeeder;
use Database\Seeders\ProdSeeders\UnitHasBookingTypeSeeder;
use Database\Seeders\ProdSeeders\UnitSeeder;
use Database\Seeders\ProdSeeders\ViceApproverHandlerFieldSeeder;
use Illuminate\Database\Seeder;

class ProdSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            BookingTypeSeeder::class,
            RoleAndPermissionSeeder::class,
            UnitSeeder::class,
            SharedDepartmentSeeder::class,
            InternalDepartmentSeeder::class,
            ActionTypeSeeder::class,
            FieldTypeSeeder::class,
            StatusSeeder::class,
            BookingTypeHasStatusSeeder::class,
            FormFieldSeeder::class,
            OptionFieldSeeder::class,
            ViceApproverHandlerFieldSeeder::class,
            InfosecFormFieldSeeder::class,
            InfosecOptionFieldSeeder::class,
            IctFormFieldSeeder::class,
            IctOptionFieldSeeder::class,
            SystemReferencesSeeder::class,
            UnitHasBookingTypeSeeder::class,
            BookingTypeHasStatementSeeder::class,
            SystemDomainContractSeeder::class,
        ]);
    }
}
