<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingTypeHasStatement;
use App\Models\OptionField;
use App\Models\SystemReference;
use App\Models\User;
use Database\Seeders\DeploySeeder;
use Database\Seeders\ProdSeeder;
use Database\Seeders\ProdSeeders\OptionFieldSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** What a server seeds at start. The list changes per deploy, so the tests bring their own. */
class DeploySeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_its_list_names_only_production_seeders(): void
    {
        $production = array_filter(DeploySeeder::SEEDERS, fn (string $seeder): bool => str_starts_with($seeder, 'Database\\Seeders\\ProdSeeders\\'));

        $this->assertSame(DeploySeeder::SEEDERS, $production, 'a test seeder (people, made-up requests) never runs on a server');
    }

    public function test_a_database_in_use_gets_only_what_is_listed_and_keeps_what_managers_saved(): void
    {
        $this->seed(ProdSeeder::class);

        $stock = SystemReference::query()->where('name', 'total_car_stock_car_booking')->firstOrFail();
        $stock->update(['value' => json_encode(['stock_cars' => 7])]);
        $savedStock = $stock->fresh()->getRawOriginal('value');
        $statement = BookingTypeHasStatement::query()->where('booking_type_id', 1)->firstOrFail();
        $statement->update(['statement' => 'טקסט שמנהל ערך']);
        OptionField::query()->whereKey(368)->delete();

        $this->seed(EmptyDeploySeeder::class);
        $this->assertNull(OptionField::query()->find(368), 'an empty list runs nothing');

        $this->seed(OptionsDeploySeeder::class);
        $this->assertSame('סתימה בכיור', OptionField::query()->findOrFail(368)->name);
        $this->assertSame($savedStock, $stock->fresh()->getRawOriginal('value'));
        $this->assertSame('טקסט שמנהל ערך', $statement->fresh()->statement);
    }

    public function test_a_new_database_gets_everything_and_no_people(): void
    {
        $this->seed(DeploySeeder::class);

        $rows = fn (): array => [OptionField::query()->count(), SystemReference::query()->count(), BookingTypeHasStatement::query()->count()];
        $seeded = $rows();
        $this->assertNotContains(0, $seeded);
        $this->assertSame([0, 0], [User::query()->count(), Booking::query()->count()]);

        $this->seed(ProdSeeder::class);
        $this->assertSame($seeded, $rows());
    }

    public function test_it_does_nothing_while_another_instance_runs_it(): void
    {
        $otherInstance = Cache::lock('deploy-seeder', 60);
        $this->assertTrue($otherInstance->get());

        $this->seed(DeploySeeder::class);
        $this->assertSame(0, OptionField::query()->count());

        $otherInstance->release();
    }
}

class EmptyDeploySeeder extends DeploySeeder
{
    public const SEEDERS = [];
}

class OptionsDeploySeeder extends DeploySeeder
{
    public const SEEDERS = [OptionFieldSeeder::class];
}
