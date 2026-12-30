<?php

namespace Database\Seeders;

use App\Models\BookingType;
use Database\Seeders\ProdSeeders\FormFieldSeeder;
use Database\Seeders\ProdSeeders\OptionFieldSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** The server runs this list on every start: add what a deploy needs, empty it in the next one. */
class DeploySeeder extends Seeder
{
    public const SEEDERS = [
        FormFieldSeeder::class,
        OptionFieldSeeder::class,
    ];

    public function run(): void
    {
        // Two instances starting together would insert the same rows twice.
        $lock = Cache::lock('deploy-seeder', 900);

        if (!$lock->get()) {
            $this->command?->warn('DeploySeeder is already running somewhere else - nothing was done here.');

            return;
        }

        try {
            DB::transaction(function (): void {
                $isNewDatabase = !BookingType::query()->exists();

                $this->call($isNewDatabase ? ProdSeeder::class : static::SEEDERS);
            });
        } finally {
            $lock->release();
        }
    }
}
