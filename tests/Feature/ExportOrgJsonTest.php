<?php

namespace Tests\Feature;

use App\Enums\BookingTypeEnum;
use App\Models\BookingType;
use App\Models\Department;
use App\Models\DepartmentHasBookingType;
use App\Models\DigitalHatchSentFile;
use App\Models\Unit;
use App\Models\UnitHasBookingType;
use App\Models\User;
use App\Services\OrgExportService;
use App\Services\StorageService;
use Database\Seeders\ProdSeeders\UnitHasBookingTypeSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;

/**
 * The organization file (r2b): every unit with its departments nested in it, built as a flag-driven delta
 * (units.is_exported / departments.is_exported) and sent either through the hatch (exportOrgJson:ftp) or to the bucket
 * alone (exportOrgJson:bucket). Only the FTP export marks what it sent, so the tests of what waits again go through it;
 * the rule the two share is in ExportFlagRuleTest. The seeded tree is 4 units (H, N, M, R) and 11 departments - 8 under
 * H, 3 under M.
 * Every unit and department carries is_deleted (2026-12-09); a switched-off department is sent as deleted.
 *
 * Since 2026-12-10 the file speaks the application's language only, and no name of this system's own leaves it. Since
 * the evening of 2026-12-13 a unit, a department and a booking type all answer to the same keys: a unit is
 * {application_id, application_name, is_deleted, booking_types, departments}, a department {application_id,
 * application_name, is_deleted, booking_types} and a booking type {application_id, application_name, is_deleted} -
 * application_id being the row id until somebody sets another, and a booking type's application_name its name.
 */
class ExportOrgJsonTest extends HatchTestCase
{
    private const BASE = '/api/bookings-super-admin-management/digital-hatch';

    private const SUPER = '/api/bookings-super-admin-management';

    private const UNITS = 4;

    private const DEPARTMENTS = 11;

    protected function setUp(): void
    {
        parent::setUp();

        // Whatever the .env says about the bucket export.
        config(['app.export_json.enabled' => true]);
    }

    private function hatchOff(): void
    {
        config(['services.digital-hatch.enabled' => false]);
    }

    private function hatchOn(): void
    {
        config(['services.digital-hatch.enabled' => true]);
    }

    private function orgFileName(): string
    {
        return 'SrvOnClick_r2b_org_' . $this->today() . '.json';
    }

    private function bucketPath(): string
    {
        return 'export-json/org/' . $this->orgFileName();
    }

    /** exportOrgJson:ftp */
    private function send(): array
    {
        return app(OrgExportService::class)->export();
    }

    /** The day's file on the FTP. */
    private function sentFile(): string
    {
        return (string) $this->ftp()->get(self::RED_TO_BLACK . $this->orgFileName());
    }

    /** @return array<int, array<string, mixed>> the units in the day's file on the FTP, in file order */
    private function fileUnits(): array
    {
        $content = json_decode($this->sentFile(), true);

        $this->assertSame(['units'], array_keys($content));

        return $content['units'];
    }

    /** @return array<string, mixed> one unit of the day's file, by the name the application knows it by (its letter, unless a test renames it) */
    private function fileUnit(string $applicationName): array
    {
        $unit = collect($this->fileUnits())->firstWhere('application_name', $applicationName);

        $this->assertNotNull($unit, "unit {$applicationName} is not in the file");

        return $unit;
    }

    /** @return array<int, bool> is_deleted of each department of a unit of the day's file, by application_id */
    private function deletedFlags(string $applicationName): array
    {
        return array_column($this->fileUnit($applicationName)['departments'], 'is_deleted', 'application_id');
    }

    private function departmentId(string $name): int
    {
        return (int) Department::where('name', $name)->value('id');
    }

    /** A unit or a department object of the file without its booking_types (2026-12-13) - for the tests about the rest of it. */
    private function bare(array $row): array
    {
        unset($row['booking_types']);

        if (isset($row['departments'])) {
            $row['departments'] = array_map(fn (array $department): array => $this->bare($department), $row['departments']);
        }

        return $row;
    }

    private function unitSent(string $letter): bool
    {
        return (bool) Unit::where('name', $letter)->value('is_exported');
    }

    private function departmentSent(string $name): bool
    {
        return (bool) Department::where('name', $name)->value('is_exported');
    }

    public function test_the_whole_tree_goes_out_and_is_marked(): void
    {
        $result = $this->send();

        $this->assertSame([], $result['errors']);
        $this->assertTrue($result['built']['written']);
        $this->assertSame(self::UNITS, $result['built']['units']);
        $this->assertSame(self::DEPARTMENTS, $result['built']['departments']);
        $this->assertSame(self::UNITS, $result['built']['in_file']);
        $this->assertSame(self::UNITS + self::DEPARTMENTS, $result['marked']);

        // Nobody set an application id or name: a unit is known by its row id and its letter.
        $this->assertSame([1, 2, 3, 4], array_column($this->fileUnits(), 'application_id'));
        $this->assertSame(['H', 'N', 'M', 'R'], array_column($this->fileUnits(), 'application_name'));
        $this->assertSame(0, Unit::where('is_exported', false)->count());
        $this->assertSame(0, Department::where('is_exported', false)->count());

        // Every department travels as its application id - its row id, nobody set another - and with no name yet:
        // the name the organization screen shows (e.g. "גבולות וחשיפה") stays inside the system.
        $departments = collect($this->fileUnits())->flatMap(fn (array $unit): array => $unit['departments']);

        $this->assertSame(Department::query()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all(), $departments->pluck('application_id')->sort()->values()->all());
        $this->assertSame([null], $departments->pluck('application_name')->unique()->values()->all());

        $raw = $this->sentFile();
        $this->assertStringNotContainsString('גבולות וחשיפה', $raw, 'a department\'s own name');
        $this->assertStringNotContainsString('חט', $raw, 'a unit\'s own name');

        // Nothing in the seeded tree is deleted or switched off, and every unit and every department says so.
        foreach ($this->fileUnits() as $unit) {
            $this->assertFalse($unit['is_deleted'], "unit {$unit['application_name']}");
            $this->assertSame([], array_filter(array_column($unit['departments'], 'is_deleted')), "departments of {$unit['application_name']}");
        }

        // Nothing is waiting any more: nothing is written.
        $again = $this->send();

        $this->assertFalse($again['built']['written']);
        $this->assertSame('nothing_waiting', $again['built']['reason']);
        $this->assertSame(0, $again['marked']);
    }

    public function test_a_unit_and_a_department_travel_as_their_application_id_and_application_name(): void
    {
        Unit::where('name', 'M')->update(['application_id' => 777, 'name' => 'MK']);
        Department::where('name', 'תוא"ם')->update(['application_id' => 778, 'application_name' => 'TM', 'name_en' => 'Coordination']);

        $this->send();

        $unit = $this->fileUnit('MK');

        $this->assertSame(['application_id', 'application_name', 'is_deleted', 'booking_types', 'departments'], array_keys($unit));
        $this->assertSame(777, $unit['application_id']);
        $this->assertFalse($unit['is_deleted']);
        $this->assertSame(3, count($unit['departments']));

        foreach ($unit['departments'] as $department) {
            $this->assertSame(['application_id', 'application_name', 'is_deleted', 'booking_types'], array_keys($department));
        }

        $this->assertContains(['application_id' => 778, 'application_name' => 'TM', 'is_deleted' => false], $this->bare($unit)['departments']);

        // What stays inside the system: the unit's display name, the department's name and English name. The unit's letter
        // is its name in the application (2026-12-22).
        $raw = $this->sentFile();
        $this->assertStringNotContainsString('תוא', $raw);
        $this->assertStringNotContainsString('Coordination', $raw);
        $this->assertStringNotContainsString('מקטנא', $raw);

        // A department nobody named for the application keeps the row id as its id, and has no name there yet.
        $this->assertContains(['application_id' => $this->departmentId('אחזקה והפעלה'), 'application_name' => null, 'is_deleted' => false], $this->bare($unit)['departments']);

        // A unit nobody touched keeps the row id as its id and its letter as its name.
        $this->assertSame((int) Unit::where('name', 'H')->value('id'), $this->fileUnit('H')['application_id']);
    }

    public function test_only_a_change_the_file_carries_makes_a_unit_wait_again(): void
    {
        $this->send();

        // The display name and the English name are not in the file: nobody waits for them.
        Unit::where('name', 'N')->firstOrFail()->update(['internal_name' => 'שם חדש', 'name_en' => 'North']);
        $this->assertTrue($this->unitSent('N'));

        // The application id is: that unit alone waits again.
        Unit::where('name', 'N')->firstOrFail()->update(['application_id' => 42]);

        $this->assertFalse($this->unitSent('N'));
        $this->assertTrue($this->unitSent('H') && $this->unitSent('M') && $this->unitSent('R'));

        $second = $this->send();

        $this->assertSame(1, $second['built']['units']);
        $this->assertSame(1, $second['marked']);
        $this->assertSame(42, $this->fileUnit('N')['application_id']);

        // The day's file holds each unit once: the object N went out with this morning (under application_id 2) is gone, not
        // left beside the new one, and the units sent earlier today stay.
        $this->assertSame(self::UNITS, $second['built']['in_file']);
        $this->assertSame([1, 3, 4, 42], array_column($this->fileUnits(), 'application_id'));
        $this->assertSame(['H', 'M', 'R', 'N'], array_column($this->fileUnits(), 'application_name'), 'in the file by application_id');

        // The letter is in the file too: it is the unit's name there.
        Unit::where('name', 'N')->firstOrFail()->update(['name' => 'NO']);
        $this->assertFalse($this->unitSent('NO'));

        $this->send();

        $this->assertSame(42, $this->fileUnit('NO')['application_id']);
        $this->assertSame(self::UNITS, count($this->fileUnits()));
    }

    public function test_naming_a_department_for_the_application_sends_its_whole_unit_again_and_renaming_it_here_sends_nothing(): void
    {
        $this->send();

        // The department's own name and its English name are not in the file: nobody waits for them.
        Department::where('name', 'נס"א')->firstOrFail()->update(['name' => 'נס"א ומיגון', 'name_en' => 'NSA']);
        $this->assertTrue($this->departmentSent('נס"א ומיגון'));
        $this->assertSame('nothing_waiting', $this->send()['built']['reason']);

        // The application name is: that department waits, and it travels inside its unit's whole object.
        Department::where('name', 'נס"א ומיגון')->firstOrFail()->update(['application_name' => 'Unit 7']);

        $this->assertFalse($this->departmentSent('נס"א ומיגון'));
        $this->assertTrue($this->unitSent('H'), 'the unit row itself did not change');

        $second = $this->send();

        $this->assertSame(1, $second['built']['units'], 'the department\'s unit, whole');
        $this->assertSame(8, $second['built']['departments']);
        $this->assertSame(1, $second['marked'], 'only the department flipped; its unit was already marked');
        $this->assertTrue($this->departmentSent('נס"א ומיגון'));

        $this->assertContains(
            ['application_id' => $this->departmentId('נס"א ומיגון'), 'application_name' => 'Unit 7', 'is_deleted' => false],
            $this->bare($this->fileUnit('H'))['departments'],
        );

        // And so is the application id.
        Department::where('name', 'נס"א ומיגון')->firstOrFail()->update(['application_id' => 70]);
        $this->assertFalse($this->departmentSent('נס"א ומיגון'));

        $this->send();

        $ids = array_column($this->fileUnit('H')['departments'], 'application_id');
        $this->assertContains(70, $ids);
        $this->assertNotContains($this->departmentId('נס"א ומיגון'), $ids, 'the unit object was replaced, so the old id is gone');
    }

    public function test_a_switched_off_department_stays_in_its_units_object_as_deleted_and_is_still_marked(): void
    {
        $this->send();

        // The org screen's "השבתה" (DELETE org/departments/{id}) is is_active = false.
        Department::where('name', 'לשכת מקטנא"ר')->firstOrFail()->update(['is_active' => false]);

        $this->assertFalse($this->departmentSent('לשכת מקטנא"ר'));

        $second = $this->send();

        $this->assertSame(3, $second['built']['departments'], 'all three departments of M, the switched-off one among them');
        $this->assertSame(
            [$this->departmentId('אחזקה והפעלה') => false, $this->departmentId('תוא"ם') => false, $this->departmentId('לשכת מקטנא"ר') => true],
            $this->deletedFlags('M'),
        );
        $this->assertFalse($this->fileUnit('M')['is_deleted'], 'the unit itself is not deleted');
        $this->assertTrue($this->departmentSent('לשכת מקטנא"ר'), 'it went out flagged, so it never waits again');

        // And it does not drag its unit into every later round.
        $third = $this->send();
        $this->assertSame('nothing_waiting', $third['built']['reason']);

        // Switched on again ("הפעלה"): it goes out as not deleted.
        Department::where('name', 'לשכת מקטנא"ר')->firstOrFail()->update(['is_active' => true]);

        $fourth = $this->send();

        $this->assertSame(1, $fourth['built']['units']);
        $this->assertFalse($this->deletedFlags('M')[$this->departmentId('לשכת מקטנא"ר')]);
    }

    public function test_a_department_whose_is_deleted_is_set_goes_out_as_deleted_even_while_active(): void
    {
        $this->send();

        // No endpoint sets departments.is_deleted yet. Set by hand, it makes the department wait like any other change.
        Department::where('name', 'נס"א')->firstOrFail()->update(['is_deleted' => true]);

        $this->assertFalse($this->departmentSent('נס"א'));
        $this->assertTrue((bool) Department::where('name', 'נס"א')->value('is_active'));

        $second = $this->send();

        $this->assertSame(1, $second['built']['units']);
        $this->assertSame(1, $second['marked'], 'only the department flipped; its unit was already marked');

        $flags = $this->deletedFlags('H');
        $this->assertTrue($flags[$this->departmentId('נס"א')]);
        $this->assertSame([$this->departmentId('נס"א')], array_keys(array_filter($flags)), 'its siblings are untouched');
    }

    public function test_a_deleted_unit_goes_out_one_more_time_flagged_as_deleted(): void
    {
        $this->send();

        $this->assertFalse($this->fileUnit('R')['is_deleted']);

        // Deleted the way the org screen deletes it: R has no people and no departments, so the API lets it go.
        $id = (int) Unit::where('name', 'R')->value('id');
        $this->actingAsPersonalNumber(self::SUPER_ADMIN)
            ->deleteJson(self::SUPER . "/org/units/{$id}")
            ->assertOk();

        $this->assertFalse($this->unitSent('R'), 'deleting a unit makes it wait again');

        $second = $this->send();

        $this->assertSame(1, $second['built']['units']);
        $this->assertSame(1, $second['marked']);
        $this->assertSame(self::UNITS, $second['built']['in_file'], 'the deleted unit replaced its own object; nothing left the file');
        $this->assertSame(['application_id' => $id, 'application_name' => 'R', 'is_deleted' => true, 'departments' => []], $this->bare($this->fileUnit('R')));

        // Out once, flagged: it does not go out again.
        $this->assertSame('nothing_waiting', $this->send()['built']['reason']);
    }

    public function test_the_organization_screen_sets_what_the_application_knows_a_unit_and_a_department_by(): void
    {
        $this->send();

        // The super admin gives unit N another application id and name, and names a department of M for the application.
        $unitId = (int) Unit::where('name', 'N')->value('id');
        $departmentId = $this->departmentId('תוא"ם');

        $this->actingAsPersonalNumber(self::SUPER_ADMIN)
            ->putJson(self::SUPER . "/org/units/{$unitId}", ['code' => 'NO', 'name' => 'נשר', 'application_id' => 20])
            ->assertOk()
            ->assertJsonPath('data.application_id', 20)
            ->assertJsonPath('data.application_name', 'NO');

        $this->app['auth']->forgetGuards();
        $this->actingAsPersonalNumber(self::SUPER_ADMIN)
            ->putJson(self::SUPER . "/org/departments/{$departmentId}", ['application_id' => 30, 'application_name' => 'תיאום'])
            ->assertOk()
            ->assertJsonPath('data.application_id', 30)
            ->assertJsonPath('data.application_name', 'תיאום');

        $second = $this->send();

        $this->assertSame(2, $second['built']['units'], 'N itself, and M for its department');
        $this->assertSame(['application_id' => 20, 'application_name' => 'NO', 'is_deleted' => false, 'departments' => []], $this->bare($this->fileUnit('NO')));
        $this->assertContains(['application_id' => 30, 'application_name' => 'תיאום', 'is_deleted' => false], $this->bare($this->fileUnit('M'))['departments']);
        $this->assertSame([1, 3, 4, 20], array_column($this->fileUnits(), 'application_id'));
    }

    public function test_a_renamed_shared_department_goes_out_under_its_new_name_to_the_ftp_and_to_the_bucket(): void
    {
        $this->send();

        $this->actingAsPersonalNumber(self::SUPER_ADMIN)
            ->putJson(self::SUPER . '/org/departments/6', ['name' => 'אדר״ת צפון', 'application_name' => 'אדר״ת צפון'])
            ->assertOk();

        app(OrgExportService::class)->exportToBucket();
        $this->send();

        foreach (['bucket' => (string) $this->bucket()->get($this->bucketPath()), 'ftp' => $this->sentFile()] as $destination => $json) {
            $departments = collect(json_decode($json, true)['units'])->firstWhere('application_name', 'H')['departments'];
            $this->assertSame('אדר"ת צפון', collect($departments)->firstWhere('application_id', 6)['application_name'], $destination);
        }
    }

    /** One name outside the schema's list has the whole file refused, so none ever leaves - however it got into the table. */
    public function test_no_name_the_schema_refuses_ever_leaves(): void
    {
        Unit::where('name', 'M')->toBase()->update(['application_name' => 'חט״ל 99']);
        Unit::where('name', 'N')->toBase()->update(['application_name' => 'כנף, צפון']);
        Unit::where('name', 'R')->toBase()->update(['application_name' => str_repeat('א', 41)]);
        Department::whereKey(5)->toBase()->update(['application_name' => 'לי״ד']);
        Department::whereKey(6)->toBase()->update(['application_name' => 'אדר"ת & מטה']);

        $this->send();

        $units = array_column($this->fileUnits(), null, 'application_id');
        $departments = array_column($units[1]['departments'], 'application_name', 'application_id');

        $this->assertSame(['H', 'N', 'M', 'R'], array_column($units, 'application_name'), 'a unit goes out as its letter, whatever the column holds');
        $this->assertSame('לי"ד', $departments[5]);
        $this->assertNull($departments[6], 'null: the application keeps the name it has');

        // ORG_NAME_PATTERN and NAME_MAX_LENGTH of the mobile's UnitsJsonValidationService.
        $pattern = '~^[א-תA-Za-z0-9 _.\'"/():!@#$%-]+$~uD';

        foreach ($units as $unit) {
            foreach ([$unit['application_name'], ...array_filter(array_column($unit['departments'], 'application_name'))] as $name) {
                $this->assertMatchesRegularExpression($pattern, $name);
                $this->assertLessThanOrEqual(40, mb_strlen($name));
            }
        }
    }

    public function test_the_2026_12_22_migration_names_every_unit_by_its_letter_and_sends_the_ones_it_changed(): void
    {
        $this->send();
        Unit::where('name', 'M')->toBase()->update(['application_name' => 'חט"ל 200 (צפון)']);
        Unit::where('name', 'R')->toBase()->update(['application_name' => null]);

        (require database_path('migrations/2026_12_22_120000_unit_application_name_is_its_letter.php'))->up();

        $this->assertSame(['H', 'N', 'M', 'R'], Unit::query()->orderBy('id')->pluck('application_name')->all());
        $this->assertSame(['M', 'R'], Unit::query()->where('is_exported', false)->orderBy('id')->pluck('name')->all(), 'only the ones it changed wait');

        // Run again, it changes nothing.
        $this->send();
        (require database_path('migrations/2026_12_22_120000_unit_application_name_is_its_letter.php'))->up();
        $this->assertSame(0, Unit::query()->where('is_exported', false)->count());
    }

    public function test_a_days_file_in_the_shape_of_before_is_rewritten_whole_in_the_new_one(): void
    {
        // What went out earlier the same day, before the upgrades: units by code_num / code_name (before 2026-12-10), and by
        // unit_id / department_id / booking_type_id (until the evening of 2026-12-13).
        $this->bucket()->put('export-json/ftp/org/' . $this->orgFileName(), json_encode(['units' => [
            ['code_num' => 1, 'code_name' => 'H', 'is_deleted' => false, 'departments' => [['code_num' => 1, 'name' => 'גבולות וחשיפה', 'is_deleted' => false]]],
            ['code_num' => 2, 'code_name' => 'N', 'is_deleted' => false, 'departments' => []],
            ['unit_id' => 3, 'application_name' => 'M', 'is_deleted' => false, 'booking_types' => [['booking_type_id' => 1, 'booking_type_name' => 'car_booking', 'is_deleted' => true]], 'departments' => []],
        ]]));

        $result = $this->send();

        $this->assertTrue($result['built']['written']);
        $this->assertSame(self::UNITS, $result['built']['in_file']);

        foreach ($this->fileUnits() as $unit) {
            $this->assertSame(['application_id', 'application_name', 'is_deleted', 'booking_types', 'departments'], array_keys($unit));
            $this->assertSame(['application_id', 'application_name', 'is_deleted'], array_keys($unit['booking_types'][0]));

            foreach ($unit['departments'] as $department) {
                $this->assertSame(['application_id', 'application_name', 'is_deleted', 'booking_types'], array_keys($department));
            }
        }

        $raw = $this->sentFile();

        foreach (['code_num', 'unit_id', 'department_id', 'booking_type_id', 'booking_type_name', 'גבולות וחשיפה'] as $gone) {
            $this->assertStringNotContainsString($gone, $raw);
        }
    }

    public function test_the_live_migration_adds_the_column_and_sends_the_whole_tree_once_more(): void
    {
        $this->send();
        $this->assertSame(0, Unit::where('is_exported', false)->count() + Department::where('is_exported', false)->count());

        // A live database from before 2026-12-09: no departments.is_deleted, and the whole tree already sent.
        Schema::table('departments', fn (Blueprint $table) => $table->dropColumn('is_deleted'));
        $migration = require database_path('migrations/2026_12_09_120000_add_is_deleted_to_departments.php');

        $migration->up();

        $this->assertTrue(Schema::hasColumn('departments', 'is_deleted'));
        $this->assertSame(self::UNITS, Unit::where('is_exported', false)->count(), 'every unit waits again');
        $this->assertSame(self::DEPARTMENTS, Department::where('is_exported', false)->count(), 'every department waits again');
        $this->assertSame(0, Department::where('is_deleted', true)->count(), 'the column starts as not deleted');

        $again = $this->send();

        $this->assertSame(self::UNITS, $again['built']['units'], 'the whole day\'s file is rewritten in the new shape');
        $this->assertSame(self::UNITS + self::DEPARTMENTS, $again['marked']);

        // A database that already has the column (a fresh install builds it in the create migration): nothing happens.
        $migration->up();

        $this->assertSame(0, Unit::where('is_exported', false)->count() + Department::where('is_exported', false)->count());
    }

    public function test_the_live_migration_moves_the_codes_into_the_application_columns_and_sends_everything_once_more(): void
    {
        $migration = require database_path('migrations/2026_12_10_120000_rename_org_codes_to_application_id_and_name.php');

        // A live database from before 2026-12-10: code_num / code_name, empty unless somebody typed a value in.
        $migration->down();

        $this->assertTrue(Schema::hasColumns('units', ['code_num']) && Schema::hasColumns('departments', ['code_num', 'code_name']));
        $this->assertFalse(Schema::hasColumn('units', 'application_id') || Schema::hasColumn('units', 'application_name'));
        $this->assertFalse(Schema::hasColumn('departments', 'application_id') || Schema::hasColumn('departments', 'application_name'));

        $unitM = (int) DB::table('units')->where('name', 'M')->value('id');
        $coordination = $this->departmentId('תוא"ם');
        $maintenance = $this->departmentId('אחזקה והפעלה');
        $office = $this->departmentId('לשכת מקטנא"ר');

        DB::table('units')->update(['code_num' => null]);
        DB::table('departments')->update(['code_num' => null, 'code_name' => null]);
        DB::table('units')->where('id', $unitM)->update(['code_num' => 777]);
        DB::table('departments')->where('id', $coordination)->update(['code_num' => 778, 'code_name' => 'TM']);
        // Typed in by hand before a department with that very id existed: the two would answer to one number.
        DB::table('departments')->where('id', $office)->update(['code_num' => $maintenance]);

        // Everything was sent already, and two people sit where the application id is not the row id.
        DB::table('units')->update(['is_exported' => true]);
        DB::table('departments')->update(['is_exported' => true]);
        DB::table('users')->update(['is_exported_role' => true]);
        DB::table('users')->where('personal_number', self::VICE_APPROVER)->update(['unit_id' => $unitM]);
        DB::table('users')->where('personal_number', self::PLAIN_USER)->update(['department_id' => $coordination]);

        $migration->up();

        $this->assertFalse(Schema::hasColumn('units', 'code_num') || Schema::hasColumn('departments', 'code_num') || Schema::hasColumn('departments', 'code_name'));
        $this->assertTrue(Schema::hasIndex('units', ['application_id'], 'unique') && Schema::hasIndex('departments', ['application_id'], 'unique'));

        // The numbers and the name somebody typed in are carried over...
        $this->assertSame(777, (int) DB::table('units')->where('id', $unitM)->value('application_id'));
        $this->assertSame([778, 'TM'], [(int) DB::table('departments')->where('id', $coordination)->value('application_id'), DB::table('departments')->where('id', $coordination)->value('application_name')]);
        $this->assertSame($maintenance, (int) DB::table('departments')->where('id', $office)->value('application_id'));

        // ...every other row holds its own id now, a unit is named by its letter, and no two rows share a number.
        $this->assertSame(0, DB::table('units')->where('id', '!=', $unitM)->whereColumn('application_id', '!=', 'id')->count());
        $this->assertSame(['H', 'N', 'M', 'R'], DB::table('units')->orderBy('id')->pluck('application_name')->all());
        $this->assertSame(779, (int) DB::table('departments')->where('id', $maintenance)->value('application_id'), 'its id was taken: the first number above everything in use');
        $this->assertSame(0, DB::table('departments')->whereNotIn('id', [$coordination, $maintenance, $office])->whereColumn('application_id', '!=', 'id')->count());
        $this->assertSame(self::DEPARTMENTS, DB::table('departments')->distinct()->count('application_id'));
        $this->assertSame(self::DEPARTMENTS - 1, DB::table('departments')->whereNull('application_name')->count());

        // The whole tree waits again, and so do exactly the people whose unit_id / department_id the users file now writes differently.
        $this->assertSame(self::UNITS, Unit::where('is_exported', false)->count());
        $this->assertSame(self::DEPARTMENTS, Department::where('is_exported', false)->count());
        $this->assertEqualsCanonicalizing(
            [self::VICE_APPROVER, self::PLAIN_USER],
            User::where('is_exported_role', false)->pluck('personal_number')->all(),
        );

        $built = $this->send();

        $this->assertSame(self::UNITS + self::DEPARTMENTS, $built['marked']);
        $this->assertSame(777, $this->fileUnit('M')['application_id']);
        $this->assertContains(['application_id' => 778, 'application_name' => 'TM', 'is_deleted' => false], $this->bare($this->fileUnit('M'))['departments']);

        // A database that already has the new columns (a fresh install builds them in the create migration): nothing happens.
        $migration->up();

        $this->assertSame(0, Unit::where('is_exported', false)->count() + Department::where('is_exported', false)->count());
        $this->assertSame(777, (int) DB::table('units')->where('id', $unitM)->value('application_id'));
    }

    public function test_a_department_moved_to_another_unit_sends_both_units(): void
    {
        $this->send();

        $department = Department::where('name', 'נס"א')->firstOrFail();
        $department->update(['unit_id' => Unit::where('name', 'N')->value('id')]);

        $this->assertFalse($this->unitSent('H'), 'lost a department');
        $this->assertFalse($this->unitSent('N'), 'gained one');

        $second = $this->send();

        $this->assertSame(2, $second['built']['units']);
        $this->assertSame(7, count($this->fileUnit('H')['departments']));
        $this->assertSame(1, count($this->fileUnit('N')['departments']));
    }

    public function test_a_new_department_waits_by_itself(): void
    {
        $this->send();

        Department::query()->create(['unit_id' => Unit::where('name', 'R')->value('id'), 'name' => 'מחלקה חדשה', 'application_name' => 'NEW', 'is_active' => true]);

        $second = $this->send();

        $this->assertSame(1, $second['built']['units']);
        $this->assertSame([['application_id' => $this->departmentId('מחלקה חדשה'), 'application_name' => 'NEW', 'is_deleted' => false]], $this->bare($this->fileUnit('R'))['departments']);
    }

    //----------------------------- booking_types (2026-12-13) ------------------------//

    /** @return array<int, int> the booking type ids a unit or a department object of the file has linked (is_deleted false) */
    private function linkedIn(array $owner): array
    {
        return array_values(array_column(array_filter($owner['booking_types'], fn (array $row): bool => !$row['is_deleted']), 'application_id'));
    }

    private function putBookingTypes(string $path, array $ids): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber(self::SUPER_ADMIN)->putJson(self::SUPER . $path, ['booking_type_ids' => $ids])->assertOk();
    }

    public function test_every_unit_and_department_carries_the_applications_nine_booking_types_whole(): void
    {
        $this->send();

        $applicationTypes = BookingType::query()->whereIn('id', BookingTypeEnum::mobileSyncedIds())->orderBy('id')->pluck('name', 'id')->all();
        $this->assertSame([1, 2, 3, 4, 5, 8, 10, 11, 13], array_keys($applicationTypes), 'the nine מפקדת מחנה types the application has');

        $whole = fn (bool $deleted): array => array_map(
            fn (int $id, string $name): array => ['application_id' => $id, 'application_name' => $name, 'is_deleted' => $deleted],
            array_keys($applicationTypes),
            array_values($applicationTypes),
        );

        // חט"ל and each of its eight departments: the nine, every one linked (the seeded wiring).
        $this->assertSame($whole(false), $this->fileUnit('H')['booking_types']);
        $this->assertSame('car_booking', $this->fileUnit('H')['booking_types'][0]['application_name'], 'booking_types.name - the same on both sides');

        foreach ($this->fileUnit('H')['departments'] as $department) {
            $this->assertSame($whole(false), $department['booking_types'], "department {$department['application_id']}");
        }

        // Nobody linked a type to M, N or R: the whole list goes out all the same, every row deleted.
        foreach (['M', 'N', 'R'] as $letter) {
            $this->assertSame($whole(true), $this->fileUnit($letter)['booking_types'], "unit {$letter}");
        }

        foreach ($this->fileUnit('M')['departments'] as $department) {
            $this->assertSame($whole(true), $department['booking_types'], "department {$department['application_id']}");
        }

        // ביטחון מידע and תקשוב never leave the web, though H has them.
        $this->assertTrue(UnitHasBookingType::where('unit_id', 1)->where('booking_type_id', 20)->exists());

        $sent = collect($this->fileUnits())
            ->flatMap(fn (array $unit): array => [$unit, ...$unit['departments']])
            ->flatMap(fn (array $owner): array => array_column($owner['booking_types'], 'application_name'))
            ->unique()->sort()->values()->all();

        $this->assertSame(collect($applicationTypes)->sort()->values()->all(), $sent, 'the nine, nothing else');

        foreach (BookingType::query()->whereIn('id', BookingTypeEnum::webOnlyIds())->pluck('name') as $name) {
            $this->assertNotContains($name, $sent, "web-only type {$name}");
        }
    }

    public function test_a_booking_type_taken_away_from_a_department_goes_out_with_its_unit(): void
    {
        $this->send();

        $department = $this->departmentId('נס"א');
        $all = UnitHasBookingType::where('unit_id', 1)->orderBy('booking_type_id')->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->all();

        // The organization screen takes the barber (5) away from one department of H.
        $this->putBookingTypes("/org/departments/{$department}/booking-types", array_values(array_diff($all, [5])));

        $this->assertFalse($this->departmentSent('נס"א'));
        $this->assertTrue($this->unitSent('H'), 'the unit row itself did not change');

        $second = $this->send();

        $this->assertSame(1, $second['built']['units'], 'the department\'s unit, whole');

        $departments = collect($this->fileUnit('H')['departments'])->keyBy('application_id');

        $this->assertSame([1, 2, 3, 4, 8, 10, 11, 13], $this->linkedIn($departments[$department]), 'the barber is sent as deleted');
        $this->assertContains(['application_id' => 5, 'application_name' => 'barber_booking', 'is_deleted' => true], $departments[$department]['booking_types']);
        $this->assertSame([1, 2, 3, 4, 5, 8, 10, 11, 13], $this->linkedIn($departments[$this->departmentId('לשכת רחט"ל')]), 'its siblings keep it');
        $this->assertSame([1, 2, 3, 4, 5, 8, 10, 11, 13], $this->linkedIn($this->fileUnit('H')), 'and so does the unit');

        // A web-only type taken away as well: nothing the application sees changed, so nothing waits.
        $this->putBookingTypes("/org/departments/{$department}/booking-types", array_values(array_diff($all, [5, 20])));
        $this->assertTrue($this->departmentSent('נס"א'));

        // Given back: out again, linked.
        $this->putBookingTypes("/org/departments/{$department}/booking-types", $all);
        $this->assertFalse($this->departmentSent('נס"א'));

        $this->send();

        $this->assertSame([1, 2, 3, 4, 5, 8, 10, 11, 13], $this->linkedIn(collect($this->fileUnit('H')['departments'])->firstWhere('application_id', $department)));
    }

    public function test_a_booking_type_given_to_a_unit_reaches_its_departments_and_the_file(): void
    {
        $this->send();

        $unitM = (int) Unit::where('name', 'M')->value('id');
        $coordination = $this->departmentId('תוא"ם');

        // The super admin gives M the shared car (1) and construction (13): each of its three departments gets them too.
        $this->putBookingTypes("/org/units/{$unitM}/booking-types", [1, 13])->assertJsonPath('data.added_to_departments', 6);

        $this->assertFalse($this->unitSent('M'));

        $second = $this->send();

        $this->assertSame(1, $second['built']['units']);
        $this->assertSame([1, 13], $this->linkedIn($this->fileUnit('M')));

        foreach ($this->fileUnit('M')['departments'] as $department) {
            $this->assertSame([1, 13], $this->linkedIn($department), "department {$department['application_id']}");
        }

        // One department of M gives the car back: only that department changes.
        $this->putBookingTypes("/org/departments/{$coordination}/booking-types", [13]);
        $this->send();

        $departments = collect($this->fileUnit('M')['departments'])->keyBy('application_id');
        $this->assertSame([13], $this->linkedIn($departments[$coordination]));
        $this->assertSame([1, 13], $this->linkedIn($departments[$this->departmentId('אחזקה והפעלה')]));

        // A web-only type given to the unit: nothing waits.
        $this->putBookingTypes("/org/units/{$unitM}/booking-types", [1, 13, 20]);
        $this->assertTrue($this->unitSent('M'));

        // The unit gives the car back: it leaves the unit and every department of it.
        $this->putBookingTypes("/org/units/{$unitM}/booking-types", [13, 20]);
        $this->assertFalse($this->unitSent('M'));

        $this->send();

        $this->assertSame([13], $this->linkedIn($this->fileUnit('M')));

        foreach ($this->fileUnit('M')['departments'] as $department) {
            $this->assertSame([13], $this->linkedIn($department), "department {$department['application_id']}");
        }
    }

    public function test_a_department_is_never_sent_with_a_type_its_unit_does_not_have(): void
    {
        // An old row the organization screen would never write: a department of M with the car, while M has no type.
        DepartmentHasBookingType::query()->create(['department_id' => $this->departmentId('תוא"ם'), 'booking_type_id' => 1]);

        $this->send();

        $department = collect($this->fileUnit('M')['departments'])->firstWhere('application_id', $this->departmentId('תוא"ם'));

        $this->assertSame([], $this->linkedIn($department));
    }

    public function test_a_link_the_deploy_seeder_writes_goes_out_in_the_next_file(): void
    {
        $this->send();

        // A type of the application missing from H - as after a release that brings a new one.
        UnitHasBookingType::where('unit_id', 1)->where('booking_type_id', 5)->delete();
        $this->assertTrue($this->unitSent('H'));

        $this->seed(UnitHasBookingTypeSeeder::class);

        $this->assertTrue(UnitHasBookingType::where('unit_id', 1)->where('booking_type_id', 5)->exists());
        $this->assertFalse($this->unitSent('H'), 'the seeder linked a type of the application: H goes out again');

        // A run with nothing to add makes nobody wait.
        $this->send();
        $this->seed(UnitHasBookingTypeSeeder::class);

        $this->assertTrue($this->unitSent('H'));
        $this->assertSame(0, Department::where('is_exported', false)->count());
    }

    public function test_the_2026_12_13_migration_sends_the_whole_tree_once_more_with_its_booking_types(): void
    {
        $this->send();
        $this->assertSame(0, Unit::where('is_exported', false)->count() + Department::where('is_exported', false)->count());

        $versions = Unit::query()->orderBy('id')->pluck('updated_at', 'id')->all();

        (require database_path('migrations/2026_12_13_120000_send_the_org_file_again_with_booking_types.php'))->up();

        $this->assertSame(self::UNITS, Unit::where('is_exported', false)->count(), 'every unit waits again');
        $this->assertSame(self::DEPARTMENTS, Department::where('is_exported', false)->count(), 'every department waits again');
        $this->assertEquals($versions, Unit::query()->orderBy('id')->pluck('updated_at', 'id')->all(), 'updated_at stays as it was');

        $again = $this->send();

        $this->assertSame(self::UNITS, $again['built']['units']);
        $this->assertSame(self::UNITS + self::DEPARTMENTS, $again['marked']);
    }

    //----------------------------- a booking type's application_id (evening of 2026-12-13) ------------------------//

    public function test_a_booking_type_travels_as_its_application_id_and_its_name(): void
    {
        // Every booking type answers to its own row id until somebody sets another - held in the column, not only read so.
        $this->assertSame(BookingType::query()->count(), BookingType::query()->whereColumn('application_id', 'id')->count());

        $this->send();

        // The barber gets another number: every unit waits again, as every unit and department lists it.
        BookingType::query()->findOrFail(5)->update(['application_id' => 55]);

        $this->assertSame(self::UNITS, Unit::where('is_exported', false)->count());

        $this->send();

        foreach ($this->fileUnits() as $unit) {
            foreach ([$unit, ...$unit['departments']] as $owner) {
                $this->assertSame(55, collect($owner['booking_types'])->firstWhere('application_name', 'barber_booking')['application_id']);
                $this->assertNull(collect($owner['booking_types'])->firstWhere('application_id', 5), 'the old number is gone');
            }
        }

        $this->assertFalse(collect($this->fileUnit('H')['booking_types'])->firstWhere('application_id', 55)['is_deleted'], 'H still has it');

        // What the file does not carry - the Hebrew name - sends nothing.
        BookingType::query()->findOrFail(5)->update(['display_name' => 'מספרה ראשית']);

        $this->assertSame(0, Unit::where('is_exported', false)->count());
    }

    public function test_a_new_booking_type_answers_to_its_own_id(): void
    {
        $type = BookingType::query()->create(['name' => 'new_booking', 'display_name' => 'חדש', 'icon' => '1', 'position' => '99']);

        $this->assertSame((int) $type->id, (int) $type->fresh()->application_id);
        $this->assertArrayNotHasKey('application_id', $type->fresh()->toArray(), 'no screen reads it');
    }

    public function test_the_application_id_migration_numbers_every_booking_type_and_sends_the_tree_once_more(): void
    {
        $this->send();

        // A live database from before the evening of 2026-12-13: no booking_types.application_id, the tree already sent.
        $migration = require database_path('migrations/2026_12_13_130000_add_application_id_to_booking_types.php');
        $migration->down();

        $this->assertFalse(Schema::hasColumn('booking_types', 'application_id'));
        $this->assertSame(0, Unit::where('is_exported', false)->count() + Department::where('is_exported', false)->count());

        $migration->up();

        $this->assertTrue(Schema::hasIndex('booking_types', ['application_id'], 'unique'));
        $this->assertSame(BookingType::query()->count(), DB::table('booking_types')->whereColumn('application_id', 'id')->count(), 'every type under its own id');
        $this->assertSame(self::UNITS, Unit::where('is_exported', false)->count(), 'every unit waits again');
        $this->assertSame(self::DEPARTMENTS, Department::where('is_exported', false)->count(), 'every department waits again');

        $again = $this->send();

        $this->assertSame(self::UNITS + self::DEPARTMENTS, $again['marked']);
        $this->assertSame([1, 2, 3, 4, 5, 8, 10, 11, 13], array_column($this->fileUnit('H')['booking_types'], 'application_id'));

        // A database that already has the column (a fresh install builds it in the create migration): nothing happens.
        $migration->up();

        $this->assertSame(0, Unit::where('is_exported', false)->count() + Department::where('is_exported', false)->count());
    }

    public function test_both_ways_write_the_same_file_and_only_the_ftp_way_touches_the_hatch(): void
    {
        app(OrgExportService::class)->exportToBucket();
        $viaBucket = $this->bucket()->get($this->bucketPath());
        $this->assertSame([], $this->ftp()->allFiles());

        // The tree still waits: the hatch sends the very same rows.
        $result = $this->send();

        $this->assertSame([], $result['errors']);
        $this->assertSame($this->orgFileName(), $result['file']);
        $this->assertSame(self::UNITS + self::DEPARTMENTS, $result['marked']);
        $this->assertSame($viaBucket, $this->sentFile(), 'same rule, same file');

        // A copy of what crossed the hatch is kept, and the content is in the ledger for both destinations.
        $this->assertSame(1, DigitalHatchSentFile::where('destination', DigitalHatchSentFile::DESTINATION_BUCKET)->count());
        $this->assertSame(1, DigitalHatchSentFile::where('destination', '!=', DigitalHatchSentFile::DESTINATION_BUCKET)->count());
        $this->assertNotEmpty($this->bucket()->files('digital-hatch/export/json'));
    }

    public function test_the_export_switch_stops_it_and_the_tree_keeps_waiting(): void
    {
        $this->hatchOff();
        config(['app.export_json.enabled' => false]);

        $this->assertSame(['skipped' => 'export_json_disabled'], app(OrgExportService::class)->exportToBucket());

        $this->assertSame([], $this->bucket()->files('export-json/org'));
        $this->assertFalse($this->unitSent('H'));
    }

    public function test_the_two_ways_take_the_same_lock(): void
    {
        $lock = Cache::lock('digital-hatch:send-org', 30);
        $this->assertTrue($lock->get());

        $this->hatchOff();
        $this->assertSame(['skipped' => 'busy'], app(OrgExportService::class)->exportToBucket());
        $this->assertFalse($this->unitSent('H'));

        $this->hatchOn();
        $this->assertTrue(app(OrgExportService::class)->export()['busy']);

        $lock->release();
        $this->assertSame([], app(OrgExportService::class)->export()['errors']);
        $this->assertTrue($this->unitSent('H'));
    }

    public function test_a_bucket_that_cannot_be_written_keeps_the_tree_waiting(): void
    {
        $this->hatchOff();
        $this->partialMock(StorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('putJsonToBucket')->andThrow(new \RuntimeException('bucket full'));
        });

        $failed = app(OrgExportService::class)->exportToBucket();

        $this->assertStringContainsString('bucket full', $failed['errors'][0]);
        $this->assertFalse($this->unitSent('H'));

        $this->artisan('exportOrgJson:bucket', ['--sync' => true])->expectsOutputToContain('bucket full')->assertExitCode(1);

        // The bucket is back: the same tree was still waiting.
        $this->app->forgetInstance(StorageService::class);
        $ok = app(OrgExportService::class)->exportToBucket();

        $this->assertSame([], $ok['errors']);
        $units = json_decode($this->bucket()->get($this->bucketPath()), true)['units'];
        $this->assertSame(['H', 'N', 'M', 'R'], array_column($units, 'application_name'));
    }

    public function test_the_commands_run_both_ways(): void
    {
        $this->hatchOff();

        $this->artisan('exportOrgJson:bucket', ['--sync' => true])->assertExitCode(0);
        $this->assertTrue($this->bucket()->exists($this->bucketPath()));

        // The hatch is off: the :ftp command sends nothing and says so.
        $this->artisan('exportOrgJson:ftp', ['--sync' => true])
            ->expectsOutputToContain('Nothing sent')
            ->assertExitCode(0);
        $this->assertSame([], $this->ftp()->allFiles());

        // With the hatch on it goes out: the bucket export left the whole tree waiting.
        $this->hatchOn();

        $this->artisan('exportOrgJson:ftp', ['--sync' => true])->assertExitCode(0);
        $this->assertTrue($this->ftp()->exists(self::RED_TO_BLACK . $this->orgFileName()));
        $this->assertTrue($this->unitSent('H'));
    }

    public function test_the_endpoint_runs_the_bucket_channel_even_while_the_hatch_is_on(): void
    {
        $this->hatchOn();

        $data = $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::BASE . '/export-org?channel=bucket')->assertOk()->json('data');

        $this->assertSame('bucket', $data['channel']);
        $this->assertFalse($data['queued']);
        $this->assertArrayNotHasKey('skipped', $data['result']);
        $this->assertTrue($data['result']['built']['written']);
        $this->assertSame(self::UNITS, $data['result']['built']['units']);
        $this->assertSame(self::DEPARTMENTS, $data['result']['built']['departments']);
        $this->assertSame([], $this->ftp()->allFiles(), 'the bucket channel never touches the FTP');
    }

    public function test_the_endpoint_runs_the_ftp_channel_and_refuses_an_unknown_one(): void
    {
        $this->hatchOn();

        $data = $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::BASE . '/export-org?channel=ftp')->assertOk()->json('data');

        $this->assertSame('ftp', $data['channel']);
        $this->assertTrue($data['result']['built']['written']);
        $this->assertSame($this->orgFileName(), $data['result']['file']);
        $this->assertTrue($this->ftp()->exists(self::RED_TO_BLACK . $this->orgFileName()));

        $this->app['auth']->forgetGuards();
        $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::BASE . '/export-org?channel=minio')->assertUnprocessable();
    }

    public function test_the_endpoint_is_for_the_super_admin_alone(): void
    {
        $this->hatchOff();

        $this->actingAsPersonalNumber(self::ADMIN)->postJson(self::BASE . '/export-org?channel=bucket')->assertForbidden();

        $this->assertSame([], $this->bucket()->files('export-json/org'));
        $this->assertFalse($this->unitSent('H'));
    }

    public function test_a_queued_run_dispatches_the_job_of_the_channel(): void
    {
        $this->hatchOn();
        \Illuminate\Support\Facades\Queue::fake();

        $bucket = $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::BASE . '/export-org', ['channel' => 'bucket', 'sync' => 0])->assertAccepted()->json('data');
        $this->assertSame('ExportOrgJsonBucketJob', $bucket['job']);

        $this->app['auth']->forgetGuards();
        $ftp = $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::BASE . '/export-org', ['channel' => 'ftp', 'sync' => 0])->assertAccepted()->json('data');
        $this->assertSame('SendHatchOrgJob', $ftp['job']);

        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\ExportOrgJsonBucketJob::class);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\SendHatchOrgJob::class);
    }
}
