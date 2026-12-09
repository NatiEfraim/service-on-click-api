<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\DigitalHatchSentFile;
use App\Models\Unit;
use App\Services\OrgExportService;
use App\Services\StorageService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;

/**
 * The organization file (r2b): every unit with its departments nested in it, built as a flag-driven delta
 * (units.is_exported / departments.is_exported) and sent either through the hatch (exportOrgJson:ftp) or to the bucket
 * alone (exportOrgJson:bucket). The seeded tree is 4 units (H, N, M, R) and 11 departments - 8 under H, 3 under M.
 * Every unit and department carries is_deleted (2026-12-09); a switched-off department is sent as deleted.
 */
class ExportOrgJsonTest extends HatchTestCase
{
    private const BASE = '/api/bookings-super-admin-management/digital-hatch';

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

    /** @return array<int, array<string, mixed>> the units in the day's file, in file order */
    private function fileUnits(): array
    {
        $content = json_decode($this->bucket()->get($this->bucketPath()), true);

        $this->assertSame(['units'], array_keys($content));

        return $content['units'];
    }

    /** @return array<string, mixed> one unit of the day's file, by its letter */
    private function fileUnit(string $codeName): array
    {
        $unit = collect($this->fileUnits())->firstWhere('code_name', $codeName);

        $this->assertNotNull($unit, "unit {$codeName} is not in the file");

        return $unit;
    }

    private function unitSent(string $codeName): bool
    {
        return (bool) Unit::where('name', $codeName)->value('is_exported');
    }

    private function departmentSent(string $name): bool
    {
        return (bool) Department::where('name', $name)->value('is_exported');
    }

    public function test_with_the_hatch_off_the_whole_tree_goes_in_the_bucket_file_and_is_marked(): void
    {
        $this->hatchOff();

        $result = app(OrgExportService::class)->exportToBucket();

        $this->assertSame([], $result['errors']);
        $this->assertTrue($result['built']['written']);
        $this->assertSame(self::UNITS, $result['built']['units']);
        $this->assertSame(self::DEPARTMENTS, $result['built']['departments']);
        $this->assertSame(self::UNITS, $result['built']['in_file']);
        $this->assertSame(self::UNITS + self::DEPARTMENTS, $result['marked']);

        $this->assertSame(['H', 'N', 'M', 'R'], array_column($this->fileUnits(), 'code_name'));
        $this->assertSame(0, Unit::where('is_exported', false)->count());
        $this->assertSame(0, Department::where('is_exported', false)->count());

        // Every department travels as the name the organization screen shows (e.g. "גבולות וחשיפה"), nothing else.
        $namesInFile = collect($this->fileUnits())
            ->flatMap(fn (array $unit): array => array_column($unit['departments'], 'name'))
            ->sort()->values()->all();

        $this->assertSame(Department::query()->pluck('name')->sort()->values()->all(), $namesInFile);

        // Nothing in the seeded tree is deleted or switched off, and every unit and every department says so.
        foreach ($this->fileUnits() as $unit) {
            $this->assertFalse($unit['is_deleted'], "unit {$unit['code_name']}");
            $this->assertSame([], array_filter(array_column($unit['departments'], 'is_deleted')), "departments of {$unit['code_name']}");
        }

        // The bucket is the only place it goes to.
        $this->assertSame([], $this->ftp()->allFiles());

        // Nothing is waiting any more: nothing is written.
        $again = app(OrgExportService::class)->exportToBucket();

        $this->assertFalse($again['built']['written']);
        $this->assertSame('nothing_waiting', $again['built']['reason']);
        $this->assertSame(0, $again['marked']);
    }

    public function test_a_unit_object_carries_its_code_pair_is_deleted_and_its_departments_by_name(): void
    {
        $this->hatchOff();

        Unit::where('name', 'M')->update(['code_num' => 777]);
        Department::where('name', 'תוא"ם')->update(['code_name' => 'TM', 'code_num' => 778]);

        app(OrgExportService::class)->exportToBucket();

        $unit = $this->fileUnit('M');

        $this->assertSame(['code_num', 'code_name', 'is_deleted', 'departments'], array_keys($unit));
        $this->assertSame(777, $unit['code_num']);
        $this->assertFalse($unit['is_deleted']);
        $this->assertSame(3, count($unit['departments']));

        // A department is its code_num, its NAME and is_deleted - its code_name ("TM") stays inside the system.
        foreach ($unit['departments'] as $department) {
            $this->assertSame(['code_num', 'name', 'is_deleted'], array_keys($department));
        }

        $this->assertContains(['code_num' => 778, 'name' => 'תוא"ם', 'is_deleted' => false], $unit['departments']);
        $this->assertStringNotContainsString('TM', $this->bucket()->get($this->bucketPath()));

        // A department nobody gave a code_num keeps the row id as its code, and travels with its name all the same.
        $maintenance = Department::where('name', 'אחזקה והפעלה')->firstOrFail();
        $this->assertContains(['code_num' => (int) $maintenance->id, 'name' => 'אחזקה והפעלה', 'is_deleted' => false], $unit['departments']);

        // A unit nobody gave a code_num keeps the row id as its code.
        $this->assertSame((int) Unit::where('name', 'H')->value('id'), $this->fileUnit('H')['code_num']);
    }

    public function test_only_a_change_the_file_carries_makes_a_unit_wait_again(): void
    {
        $this->hatchOff();
        app(OrgExportService::class)->exportToBucket();

        // The display name is not in the file: nobody waits for it.
        Unit::where('name', 'N')->firstOrFail()->update(['internal_name' => 'שם חדש']);
        $this->assertTrue($this->unitSent('N'));

        // The code_num is: that unit alone waits again.
        Unit::where('name', 'N')->firstOrFail()->update(['code_num' => 42]);

        $this->assertFalse($this->unitSent('N'));
        $this->assertTrue($this->unitSent('H') && $this->unitSent('M') && $this->unitSent('R'));

        $second = app(OrgExportService::class)->exportToBucket();

        $this->assertSame(1, $second['built']['units']);
        $this->assertSame(self::UNITS, $second['built']['in_file'], 'the units sent earlier today stay in the day\'s file');
        $this->assertSame(1, $second['marked']);
        $this->assertSame(42, $this->fileUnit('N')['code_num']);
        $this->assertSame(['H', 'M', 'R', 'N'], array_column($this->fileUnits(), 'code_name'), 'in the file by code_num: 1, 3, 4, then 42');
    }

    public function test_renaming_a_department_sends_its_whole_unit_again(): void
    {
        $this->hatchOff();
        app(OrgExportService::class)->exportToBucket();

        // The code_name is not in the file: nobody waits for it.
        Department::where('name', 'נס"א')->firstOrFail()->update(['code_name' => 'NSA']);
        $this->assertTrue($this->departmentSent('נס"א'));

        // The name is: that department waits, and it travels inside its unit's whole object.
        Department::where('name', 'נס"א')->firstOrFail()->update(['name' => 'נס"א ומיגון']);

        $this->assertFalse($this->departmentSent('נס"א ומיגון'));
        $this->assertTrue($this->unitSent('H'), 'the unit row itself did not change');

        $second = app(OrgExportService::class)->exportToBucket();

        $this->assertSame(1, $second['built']['units'], 'the department\'s unit, whole');
        $this->assertSame(8, $second['built']['departments']);
        $this->assertSame(1, $second['marked'], 'only the department flipped; its unit was already marked');
        $this->assertTrue($this->departmentSent('נס"א ומיגון'));

        $names = array_column($this->fileUnit('H')['departments'], 'name');
        $this->assertContains('נס"א ומיגון', $names);
        $this->assertNotContains('נס"א', $names, 'the unit object was replaced, so the old name is gone');
    }

    public function test_a_switched_off_department_stays_in_its_units_object_as_deleted_and_is_still_marked(): void
    {
        $this->hatchOff();
        app(OrgExportService::class)->exportToBucket();

        // The org screen's "השבתה" (DELETE org/departments/{id}) is is_active = false.
        Department::where('name', 'לשכת מקטנא"ר')->firstOrFail()->update(['is_active' => false]);

        $this->assertFalse($this->departmentSent('לשכת מקטנא"ר'));

        $second = app(OrgExportService::class)->exportToBucket();

        $this->assertSame(3, $second['built']['departments'], 'all three departments of M, the switched-off one among them');
        $this->assertSame(
            ['אחזקה והפעלה' => false, 'תוא"ם' => false, 'לשכת מקטנא"ר' => true],
            array_column($this->fileUnit('M')['departments'], 'is_deleted', 'name'),
        );
        $this->assertFalse($this->fileUnit('M')['is_deleted'], 'the unit itself is not deleted');
        $this->assertTrue($this->departmentSent('לשכת מקטנא"ר'), 'it went out flagged, so it never waits again');

        // And it does not drag its unit into every later round.
        $third = app(OrgExportService::class)->exportToBucket();
        $this->assertSame('nothing_waiting', $third['built']['reason']);

        // Switched on again ("הפעלה"): it goes out as not deleted.
        Department::where('name', 'לשכת מקטנא"ר')->firstOrFail()->update(['is_active' => true]);

        $fourth = app(OrgExportService::class)->exportToBucket();

        $this->assertSame(1, $fourth['built']['units']);
        $this->assertFalse(array_column($this->fileUnit('M')['departments'], 'is_deleted', 'name')['לשכת מקטנא"ר']);
    }

    public function test_a_department_whose_is_deleted_is_set_goes_out_as_deleted_even_while_active(): void
    {
        $this->hatchOff();
        app(OrgExportService::class)->exportToBucket();

        // No endpoint sets departments.is_deleted yet. Set by hand, it makes the department wait like any other change.
        Department::where('name', 'נס"א')->firstOrFail()->update(['is_deleted' => true]);

        $this->assertFalse($this->departmentSent('נס"א'));
        $this->assertTrue((bool) Department::where('name', 'נס"א')->value('is_active'));

        $second = app(OrgExportService::class)->exportToBucket();

        $this->assertSame(1, $second['built']['units']);
        $this->assertSame(1, $second['marked'], 'only the department flipped; its unit was already marked');

        $flags = array_column($this->fileUnit('H')['departments'], 'is_deleted', 'name');
        $this->assertTrue($flags['נס"א']);
        $this->assertSame(['נס"א'], array_keys(array_filter($flags)), 'its siblings are untouched');
    }

    public function test_a_deleted_unit_goes_out_one_more_time_flagged_as_deleted(): void
    {
        $this->hatchOff();
        app(OrgExportService::class)->exportToBucket();

        $this->assertFalse($this->fileUnit('R')['is_deleted']);

        // Deleted the way the org screen deletes it: R has no people and no departments, so the API lets it go.
        $id = (int) Unit::where('name', 'R')->value('id');
        $this->actingAsPersonalNumber(self::SUPER_ADMIN)
            ->deleteJson("/api/bookings-super-admin-management/org/units/{$id}")
            ->assertOk();

        $this->assertFalse($this->unitSent('R'), 'deleting a unit makes it wait again');

        $second = app(OrgExportService::class)->exportToBucket();

        $this->assertSame(1, $second['built']['units']);
        $this->assertSame(1, $second['marked']);
        $this->assertSame(self::UNITS, $second['built']['in_file'], 'the deleted unit replaced its own object; nothing left the file');
        $this->assertSame(['code_num' => $id, 'code_name' => 'R', 'is_deleted' => true, 'departments' => []], $this->fileUnit('R'));

        // Out once, flagged: it does not go out again.
        $this->assertSame('nothing_waiting', app(OrgExportService::class)->exportToBucket()['built']['reason']);
    }

    public function test_the_live_migration_adds_the_column_and_sends_the_whole_tree_once_more(): void
    {
        $this->hatchOff();
        app(OrgExportService::class)->exportToBucket();
        $this->assertSame(0, Unit::where('is_exported', false)->count() + Department::where('is_exported', false)->count());

        // A live database from before 2026-12-09: no departments.is_deleted, and the whole tree already sent.
        Schema::table('departments', fn (Blueprint $table) => $table->dropColumn('is_deleted'));
        $migration = require database_path('migrations/2026_12_09_120000_add_is_deleted_to_departments.php');

        $migration->up();

        $this->assertTrue(Schema::hasColumn('departments', 'is_deleted'));
        $this->assertSame(self::UNITS, Unit::where('is_exported', false)->count(), 'every unit waits again');
        $this->assertSame(self::DEPARTMENTS, Department::where('is_exported', false)->count(), 'every department waits again');
        $this->assertSame(0, Department::where('is_deleted', true)->count(), 'the column starts as not deleted');

        $again = app(OrgExportService::class)->exportToBucket();

        $this->assertSame(self::UNITS, $again['built']['units'], 'the whole day\'s file is rewritten in the new shape');
        $this->assertSame(self::UNITS + self::DEPARTMENTS, $again['marked']);

        // A database that already has the column (a fresh install builds it in the create migration): nothing happens.
        $migration->up();

        $this->assertSame(0, Unit::where('is_exported', false)->count() + Department::where('is_exported', false)->count());
    }

    public function test_a_department_moved_to_another_unit_sends_both_units(): void
    {
        $this->hatchOff();
        app(OrgExportService::class)->exportToBucket();

        $department = Department::where('name', 'נס"א')->firstOrFail();
        $department->update(['unit_id' => Unit::where('name', 'N')->value('id')]);

        $this->assertFalse($this->unitSent('H'), 'lost a department');
        $this->assertFalse($this->unitSent('N'), 'gained one');

        $second = app(OrgExportService::class)->exportToBucket();

        $this->assertSame(2, $second['built']['units']);
        $this->assertSame(7, count($this->fileUnit('H')['departments']));
        $this->assertSame(1, count($this->fileUnit('N')['departments']));
    }

    public function test_a_new_department_waits_by_itself(): void
    {
        $this->hatchOff();
        app(OrgExportService::class)->exportToBucket();

        Department::query()->create(['unit_id' => Unit::where('name', 'R')->value('id'), 'name' => 'מחלקה חדשה', 'code_name' => 'NEW', 'is_active' => true]);

        $second = app(OrgExportService::class)->exportToBucket();

        $this->assertSame(1, $second['built']['units']);
        $this->assertSame([['code_num' => (int) Department::where('name', 'מחלקה חדשה')->value('id'), 'name' => 'מחלקה חדשה', 'is_deleted' => false]], $this->fileUnit('R')['departments']);
    }

    public function test_both_ways_write_the_same_file_and_only_the_ftp_way_touches_the_hatch(): void
    {
        $this->hatchOff();
        app(OrgExportService::class)->exportToBucket();
        $viaBucket = $this->bucket()->get($this->bucketPath());

        // The same tree waits again and the file is gone; this time the hatch sends it.
        Unit::query()->toBase()->update(['is_exported' => false]);
        Department::query()->toBase()->update(['is_exported' => false]);
        $this->bucket()->delete($this->bucketPath());
        DigitalHatchSentFile::query()->delete();
        $this->hatchOn();

        $result = app(OrgExportService::class)->export();

        $this->assertSame([], $result['errors']);
        $this->assertSame($this->orgFileName(), $result['file']);
        $this->assertSame(self::UNITS + self::DEPARTMENTS, $result['marked']);
        $this->assertSame($viaBucket, $this->bucket()->get($this->bucketPath()), 'same rule, same file');
        $this->assertSame($viaBucket, $this->ftp()->get(self::RED_TO_BLACK . $this->orgFileName()));

        // A copy of what crossed the hatch is kept, and the content is in the ledger for both destinations.
        $this->assertSame(1, DigitalHatchSentFile::where('destination', DigitalHatchSentFile::DESTINATION_BUCKET)->count());
        $this->assertSame(1, DigitalHatchSentFile::where('destination', '!=', DigitalHatchSentFile::DESTINATION_BUCKET)->count());
        $this->assertNotEmpty($this->bucket()->files('digital-hatch/export/json'));
    }

    public function test_with_the_hatch_on_the_bucket_export_steps_aside_and_the_tree_keeps_waiting(): void
    {
        $this->hatchOn();

        $this->assertSame(['skipped' => 'digital_hatch'], app(OrgExportService::class)->exportToBucket());

        $this->assertSame([], $this->bucket()->files('export-json/org'));
        $this->assertFalse($this->unitSent('H'), 'only the hatch clears the flag');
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
        $this->assertSame(0, $failed['marked']);
        $this->assertFalse($this->unitSent('H'), 'not written, so not marked');

        $this->artisan('exportOrgJson:bucket', ['--sync' => true])->expectsOutputToContain('bucket full')->assertExitCode(1);

        // The bucket is back: the same tree was still waiting.
        $this->app->forgetInstance(StorageService::class);
        $ok = app(OrgExportService::class)->exportToBucket();

        $this->assertSame([], $ok['errors']);
        $this->assertSame(self::UNITS + self::DEPARTMENTS, $ok['marked']);
        $this->assertSame(['H', 'N', 'M', 'R'], array_column($this->fileUnits(), 'code_name'));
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

        // With the hatch on, the whole tree waiting again, the file goes out.
        Unit::query()->toBase()->update(['is_exported' => false]);
        Department::query()->toBase()->update(['is_exported' => false]);
        $this->hatchOn();

        $this->artisan('exportOrgJson:ftp', ['--sync' => true, '--force' => true])->assertExitCode(0);
        $this->assertTrue($this->ftp()->exists(self::RED_TO_BLACK . $this->orgFileName()));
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
