<?php

namespace Tests\Feature;

use App\Models\Unit;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Every unit answers to an application_id - the units of Vatican's list included (2026-12-14): its own id by default,
 * never null. Those rows are never sent to the application, so a unit of the system always comes first: the number it
 * wants, a row of the list gives up (and moves on to the first number above everything in use).
 */
class VaticanUnitApplicationIdTest extends ManagementTestCase
{
    private const SUPER = '/api/bookings-super-admin-management';

    private const MIGRATION = '2026_12_14_140000_give_the_units_of_vaticans_list_an_application_id.php';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.vatican.url' => 'http://vatican.test', 'services.vatican.token' => 'vatican-secret']);
        Log::spy();
    }

    /** Vatican answering with these units, as VaticanSyncTest fakes it. */
    private function fakeVaticanUnits(array $units): void
    {
        Http::fake(fn (Request $request) => match (parse_url($request->url(), PHP_URL_PATH)) {
            '/api/systems/login' => Http::response(['access_token' => 'vatican-token']),
            '/api/units' => Http::response($units),
            default => Http::response(['message' => 'not found'], 404),
        });
    }

    /** A row of Vatican's list, as vatican:sync-units left it. */
    private function listed(string $vaticanId): Unit
    {
        return Unit::withVatican()->where('vatican_id', $vaticanId)->firstOrFail();
    }

    private function asSuperAdmin(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber(self::SUPER_ADMIN);
    }

    private function systemRows(): array
    {
        return DB::table('units')->where('in_system', true)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
    }

    public function test_every_unit_of_vaticans_list_answers_to_its_own_id(): void
    {
        $this->fakeVaticanUnits([
            ['value' => '8001', 'name' => 'כנף צפון 12'],
            ['value' => '8002', 'name' => 'כנף דרום 7'],
            ['value' => '8003', 'name' => 'בסיס מרכז'],
        ]);
        $this->artisan('vatican:sync-units')->assertSuccessful();

        foreach (['8001', '8002', '8003'] as $vaticanId) {
            $row = $this->listed($vaticanId);
            $this->assertFalse($row->in_system);
            $this->assertSame((int) $row->id, (int) $row->application_id, "{$vaticanId}: its own id");
            $this->assertTrue($row->is_exported, "{$vaticanId}: waits for no org file - it is never in one");
        }

        $this->assertSame(0, Unit::withVatican()->whereNull('application_id')->count(), 'no unit without a number');
    }

    public function test_a_row_of_the_list_whose_own_id_a_unit_of_the_system_answers_to_takes_the_first_number_above_everything(): void
    {
        $unit = Unit::query()->orderBy('id')->firstOrFail();
        Unit::query()->whereKey($unit->id)->toBase()->update(['application_id' => 777]);
        $expected = max(777, (int) Unit::withVatican()->max('application_id'), (int) Unit::withVatican()->max('id')) + 1;

        // A row of Vatican's list that happens to get the id 777, which unit 1 answers to.
        $row = Unit::withVatican()->forceCreate(['id' => 777, 'name' => '', 'vatican_id' => 'v-777', 'vatican_name' => 'יחידה 777', 'in_system' => false, 'is_exported' => true, 'is_deleted' => false]);

        $this->assertSame($expected, (int) $row->fresh()->application_id);
        $this->assertSame(777, (int) Unit::query()->whereKey($unit->id)->value('application_id'), 'the unit of the system keeps its number');
    }

    public function test_a_unit_of_the_system_takes_a_number_a_row_of_the_list_holds_and_that_row_moves_on(): void
    {
        $this->fakeVaticanUnits([['value' => '8001', 'name' => 'כנף צפון 12']]);
        $this->artisan('vatican:sync-units')->assertSuccessful();
        $row = $this->listed('8001');
        $number = (int) $row->application_id;
        $unit = Unit::query()->where('name', 'N')->firstOrFail();

        // Typed on the organization screen: the unique index would have refused it, had the row not given it up.
        $this->asSuperAdmin()
            ->putJson(self::SUPER . "/org/units/{$unit->id}", ['code' => 'N', 'name' => 'נשר', 'application_id' => $number])
            ->assertOk()
            ->assertJsonPath('data.application_id', $number);

        $moved = $row->fresh();
        $this->assertNotNull($moved->application_id, 'never null');
        $this->assertNotSame($number, (int) $moved->application_id, 'it gave its number up');
        $this->assertGreaterThan((int) Unit::withVatican()->max('id'), (int) $moved->application_id, 'the first number above everything in use');
        $this->assertSame(1, Unit::withVatican()->where('application_id', $moved->application_id)->count());
        $this->assertTrue($moved->is_exported, 'still waits for no org file');
    }

    public function test_a_unit_made_from_the_list_keeps_its_own_id_and_one_from_far_down_the_list_gets_one_in_range(): void
    {
        $this->fakeVaticanUnits([['value' => '8001', 'name' => 'כנף צפון 12'], ['value' => '8002', 'name' => 'כנף דרום 7']]);
        $this->artisan('vatican:sync-units')->assertSuccessful();
        $near = $this->listed('8001');
        $far = $this->listed('8002');

        // The second came after twelve thousand others: its row - and so its number - is past 9,999.
        Unit::withVatican()->whereKey($far->id)->toBase()->update(['id' => 12000, 'application_id' => 12000]);

        $this->asSuperAdmin()
            ->postJson(self::SUPER . '/org/units', ['code' => 'Q', 'vatican_id' => '8001'])
            ->assertCreated()
            ->assertJsonPath('data.application_id', (int) $near->id);

        $number = (int) $this->asSuperAdmin()
            ->postJson(self::SUPER . '/org/units', ['code' => 'X', 'vatican_id' => '8002'])
            ->assertCreated()
            ->json('data.application_id');

        $this->assertGreaterThanOrEqual(1, $number);
        $this->assertLessThanOrEqual(9999, $number, 'the application\'s range');
        $this->assertSame($number, (int) Unit::query()->whereKey(12000)->value('application_id'));
        $this->assertSame(0, Unit::withVatican()->whereNull('application_id')->count());
        $this->assertSame(Unit::withVatican()->count(), Unit::withVatican()->distinct()->count('application_id'), 'two rows never share a number');
    }

    public function test_the_migration_numbers_the_rows_of_the_list_that_have_none_and_down_empties_them_again(): void
    {
        // A unit of the system answers to 4000.
        $first = Unit::query()->orderBy('id')->firstOrFail();
        Unit::query()->whereKey($first->id)->toBase()->update(['application_id' => 4000]);

        // Rows of Vatican's list as 2026_12_14_130000 left them: no number. One of them has the id 4000.
        $now = now();

        foreach ([3000, 4000, 5000] as $id) {
            DB::table('units')->insert([
                'id' => $id, 'name' => '', 'vatican_id' => "v-{$id}", 'vatican_name' => "יחידה {$id}", 'in_system' => false,
                'is_active' => true, 'is_exported' => true, 'is_deleted' => false, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $system = $this->systemRows();
        $listed = fn (): array => DB::table('units')->where('in_system', false)->orderBy('id')->pluck('application_id', 'id')
            ->map(fn ($number): ?int => $number === null ? null : (int) $number)->all();

        $migration = require database_path('migrations/' . self::MIGRATION);
        $migration->up();

        $this->assertSame([3000 => 3000, 4000 => 5001, 5000 => 5000], $listed(), 'its own id - or, taken, the first number above everything in use');
        $this->assertSame($system, $this->systemRows(), 'the units of the system are untouched');
        $this->assertSame(3, DB::table('units')->where('in_system', false)->where('is_exported', true)->count(), 'nothing waits for an org file');

        $migration->up();
        $this->assertSame([3000 => 3000, 4000 => 5001, 5000 => 5000], $listed(), 'a second run changes nothing');

        $migration->down();

        $this->assertSame([3000 => null, 4000 => null, 5000 => null], $listed());
        $this->assertSame($system, $this->systemRows());
    }
}
