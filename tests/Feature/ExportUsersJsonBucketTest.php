<?php

namespace Tests\Feature;

use App\Enums\DepartmentEnum;
use App\Enums\UnitEnum;
use App\Models\User;
use App\Services\StorageService;
use App\Services\UsersExportService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The second way out of the users file: exportUsersJson:bucket writes the day's file to the bucket alone, for when the digital hatch is off.
 * It follows the same rule as digital-hatch:send-users - only the people with users.is_exported_role = 0 go out, and they are marked 1 once
 * the file is out - and the two share one flag, so only the one the HATCH_ENABLED switch picks works.
 */
class ExportUsersJsonBucketTest extends HatchTestCase
{
    /** booking_type_roles of a person with no role left on the app's booking types: USER on 9999, "no booking type". */
    private const NO_ROLES_LEFT = [['role_id' => 5, 'booking_type_ids' => [9999]]];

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

    private function sent(string $personalNumber): bool
    {
        return (bool) User::where('personal_number', $personalNumber)->value('is_exported_role');
    }

    /** The admin (all the people of these tests are in their unit) grants or takes away approver roles. @param array<int, array<string, mixed>> $assignments */
    private function grantApprover(string $personalNumber, array $assignments): void
    {
        $this->app['auth']->forgetGuards();

        $this->actingAsPersonalNumber(self::ADMIN)
            ->postJson('/api/bookings-admin-management/assign-approver-role', [
                'uuid' => User::where('personal_number', $personalNumber)->value('uuid'),
                'role_assignments' => $assignments,
            ])
            ->assertOk();
    }

    /** @return array<int, array<string, mixed>> the people in the day's users file in the bucket, in file order */
    private function bucketRows(): array
    {
        $content = json_decode($this->bucket()->get('export-json/users/' . $this->usersFileName()), true);

        $this->assertSame(['users'], array_keys($content));

        return $content['users'];
    }

    /** @return array<int, string> */
    private function bucketPeople(): array
    {
        return array_column($this->bucketRows(), 'personal_id');
    }

    /** @return array<string, mixed> the person's row in the day's users file */
    private function bucketRow(string $personalId): array
    {
        return collect($this->bucketRows())->firstWhere('personal_id', $personalId);
    }

    public function test_with_the_hatch_off_the_waiting_people_go_in_the_bucket_file_and_are_marked(): void
    {
        $this->hatchOff();

        $result = app(UsersExportService::class)->exportToBucket();

        $this->assertSame([], $result['errors']);
        $this->assertTrue($result['built']['written']);
        $this->assertSame(3, $result['marked']);
        $this->assertSame(['000000001', '123456789', '223456789'], $this->bucketPeople());
        $this->assertTrue($this->sent(self::SUPER_ADMIN) && $this->sent(self::VICE_APPROVER) && $this->sent(self::PLAIN_USER));
        $this->assertFalse($this->sent(self::ADMIN), 'no ID number: never in the file, so still waiting');

        // The bucket is the only place it goes to.
        $this->assertSame([], $this->ftp()->allFiles());

        // Nobody is waiting any more: nothing is written.
        $again = app(UsersExportService::class)->exportToBucket();

        $this->assertFalse($again['built']['written']);
        $this->assertSame('nothing_waiting', $again['built']['reason']);
        $this->assertSame(0, $again['marked']);
    }

    public function test_only_the_people_with_the_flag_at_zero_go_out_by_the_bucket_too(): void
    {
        $this->hatchOff();
        User::where('personal_number', self::SUPER_ADMIN)->toBase()->update(['is_exported_role' => true]);

        $result = app(UsersExportService::class)->exportToBucket();

        $this->assertSame(2, $result['marked']);
        $this->assertSame(['123456789', '223456789'], $this->bucketPeople());
        $this->assertTrue($this->sent(self::SUPER_ADMIN), 'sent before, still sent');
    }

    public function test_both_ways_write_the_same_file_for_the_same_people(): void
    {
        $this->hatchOff();
        app(UsersExportService::class)->exportToBucket();
        $viaBucket = $this->bucket()->get('export-json/users/' . $this->usersFileName());

        // The same people wait again and the file is gone; this time the hatch sends them.
        User::query()->toBase()->update(['is_exported_role' => false]);
        $this->bucket()->delete('export-json/users/' . $this->usersFileName());
        $this->hatchOn();

        app(UsersExportService::class)->export();

        $this->assertSame($viaBucket, $this->bucket()->get('export-json/users/' . $this->usersFileName()), 'same rule, same file');
        $this->assertSame($viaBucket, $this->ftp()->get(self::RED_TO_BLACK . $this->usersFileName()));
    }

    public function test_with_the_hatch_on_the_bucket_export_steps_aside_and_the_people_keep_waiting(): void
    {
        $this->hatchOn();

        $this->assertSame(['skipped' => 'digital_hatch'], app(UsersExportService::class)->exportToBucket());

        $this->assertSame([], $this->bucket()->files('export-json/users'));
        $this->assertFalse($this->sent(self::VICE_APPROVER), 'only the hatch clears the flag');
    }

    public function test_the_export_switch_stops_it_and_the_people_keep_waiting(): void
    {
        $this->hatchOff();
        config(['app.export_json.enabled' => false]);

        $this->assertSame(['skipped' => 'export_json_disabled'], app(UsersExportService::class)->exportToBucket());

        $this->assertSame([], $this->bucket()->files('export-json/users'));
        $this->assertFalse($this->sent(self::VICE_APPROVER));
    }

    public function test_a_role_change_makes_the_person_wait_again_and_the_days_file_keeps_the_others(): void
    {
        $this->hatchOff();
        app(UsersExportService::class)->exportToBucket();

        // The admin makes the vice approver the approver of booking type 2 as well: only they wait again.
        $this->grantApprover(self::VICE_APPROVER, [['booking_type_id' => 2, 'is_approver' => true, 'is_vice_approver' => true]]);

        $this->assertFalse($this->sent(self::VICE_APPROVER));
        $this->assertTrue($this->sent(self::PLAIN_USER));

        $second = app(UsersExportService::class)->exportToBucket();

        $this->assertSame(1, $second['built']['users']);
        $this->assertSame(3, $second['built']['in_file'], 'the people sent earlier today stay in the day\'s file');
        $this->assertSame(1, $second['marked']);
        $this->assertSame(['000000001', '123456789', '223456789'], $this->bucketPeople());

        $viceApprover = collect($this->bucketRows())->firstWhere('personal_id', '123456789');
        $this->assertSame([3, 4], array_column($viceApprover['booking_type_roles'], 'role_id'));
    }

    /** The app rebuilds a person from their row alone, so the row is always the whole list, however small the change. */
    public function test_every_role_change_sends_the_whole_list_again(): void
    {
        $this->hatchOff();
        User::where('personal_number', self::NO_ROLE)->update(['personal_id' => '323456789']);

        $this->grantApprover(self::NO_ROLE, [
            ['booking_type_id' => 2, 'is_approver' => true, 'is_vice_approver' => false, 'is_user' => true],
            ['booking_type_id' => 3, 'is_approver' => true, 'is_vice_approver' => false, 'is_user' => true],
        ]);
        app(UsersExportService::class)->exportToBucket();
        $this->assertSame([
            ['role_id' => 3, 'booking_type_ids' => [2, 3]],
            ['role_id' => 5, 'booking_type_ids' => [2, 3]],
        ], $this->bucketRow('323456789')['booking_type_roles']);

        $this->grantApprover(self::NO_ROLE, [
            ['booking_type_id' => 1, 'is_approver' => false, 'is_vice_approver' => true, 'is_user' => true],
            ['booking_type_id' => 2, 'is_approver' => false, 'is_vice_approver' => true, 'is_user' => true],
            ['booking_type_id' => 3, 'is_approver' => false, 'is_vice_approver' => true, 'is_user' => true],
        ]);
        app(UsersExportService::class)->exportToBucket();
        $this->assertSame([
            ['role_id' => 4, 'booking_type_ids' => [1, 2, 3]],
            ['role_id' => 5, 'booking_type_ids' => [1, 2, 3]],
        ], $this->bucketRow('323456789')['booking_type_roles']);

        $this->grantApprover(self::NO_ROLE, [['booking_type_id' => 2, 'is_approver' => false, 'is_vice_approver' => false]]);
        app(UsersExportService::class)->exportToBucket();
        $this->assertSame([
            ['role_id' => 4, 'booking_type_ids' => [1, 3]],
            ['role_id' => 5, 'booking_type_ids' => [1, 2, 3]],
        ], $this->bucketRow('323456789')['booking_type_roles']);
    }

    /** The website saves one person in two requests; here the export reads them in between, all within one second. */
    public function test_a_second_save_in_the_same_second_still_goes_out(): void
    {
        $this->hatchOff();
        $this->freezeSecond();
        User::where('personal_number', self::NO_ROLE)->update(['personal_id' => '323456789']);

        $this->grantApprover(self::NO_ROLE, [['booking_type_id' => 2, 'is_approver' => true, 'is_vice_approver' => false]]);

        $waiting = [];
        app(UsersExportService::class)->run($waiting);

        $this->grantApprover(self::NO_ROLE, [['booking_type_id' => 3, 'is_approver' => true, 'is_vice_approver' => false]]);
        User::markRolesExported($waiting);

        $this->assertFalse($this->sent(self::NO_ROLE), 'the second save is not in that file');

        app(UsersExportService::class)->exportToBucket();
        $this->assertSame([['role_id' => 3, 'booking_type_ids' => [2, 3]]], $this->bucketRow('323456789')['booking_type_roles']);
        $this->assertTrue($this->sent(self::NO_ROLE));
    }

    /** A save loads a person who is still waiting, and the export marks them as sent before the save is done. */
    public function test_a_save_that_is_running_while_the_export_marks_still_goes_out(): void
    {
        $this->hatchOff();
        User::where('personal_number', self::NO_ROLE)->update(['personal_id' => '323456789']);
        $this->grantApprover(self::NO_ROLE, [['booking_type_id' => 2, 'is_approver' => true, 'is_vice_approver' => false]]);

        $waiting = [];
        app(UsersExportService::class)->run($waiting);

        $loaded = User::where('personal_number', self::NO_ROLE)->firstOrFail();
        User::markRolesExported($waiting);
        $this->assertTrue($this->sent(self::NO_ROLE));

        $loaded->givePermissionTo('approver_3');
        $loaded->markRolesChanged();

        $this->assertFalse($this->sent(self::NO_ROLE), 'what this save gave is in no file yet');

        app(UsersExportService::class)->exportToBucket();
        $this->assertSame([['role_id' => 3, 'booking_type_ids' => [2, 3]]], $this->bucketRow('323456789')['booking_type_roles']);
    }

    /** The same for the person's own fields: an edit loads them while they wait, and is saved after the export marked them as sent. */
    public function test_an_edit_that_is_running_while_the_export_marks_still_goes_out(): void
    {
        $this->hatchOff();
        $changes = ['phone' => '0509999999', 'department_id' => DepartmentEnum::cases()[0]->value, 'unit_id' => UnitEnum::M->value, 'personal_id' => '423456789'];

        foreach ($changes as $field => $value) {
            $waiting = [];
            app(UsersExportService::class)->run($waiting);

            $loaded = User::where('personal_number', self::PLAIN_USER)->firstOrFail();
            User::markRolesExported($waiting);
            $this->assertTrue($this->sent(self::PLAIN_USER));

            $loaded->update([$field => $value]);

            $this->assertFalse($this->sent(self::PLAIN_USER), "the new {$field} is in no file yet");
        }

        app(UsersExportService::class)->exportToBucket();
        $this->assertSame('0509999999', $this->bucketRow('423456789')['phone']);
        $this->assertTrue($this->sent(self::PLAIN_USER));
    }

    /** updated_at tells the versions of a person apart: here for the export, in the app for two files that wait together. */
    public function test_two_edits_in_the_same_second_go_out_as_two_versions(): void
    {
        $this->hatchOff();
        $this->freezeSecond();
        User::where('personal_number', self::PLAIN_USER)->firstOrFail()->update(['phone' => '0508888888']);

        $waiting = [];
        app(UsersExportService::class)->run($waiting);
        $first = $this->bucketRow('223456789');

        User::where('personal_number', self::PLAIN_USER)->firstOrFail()->update(['phone' => '0509999999']);
        User::markRolesExported($waiting);

        $this->assertFalse($this->sent(self::PLAIN_USER), 'the second phone is not in that file');

        app(UsersExportService::class)->exportToBucket();
        $second = $this->bucketRow('223456789');

        $this->assertSame(['0508888888', '0509999999'], [$first['phone'], $second['phone']]);
        $this->assertGreaterThan((int) $first['updated_at'], (int) $second['updated_at']);
    }

    /** A save the file does not care about (a name, a rank) may not take the person back to a version an export has already read. */
    public function test_a_save_of_another_field_in_the_same_second_hides_no_change(): void
    {
        $this->hatchOff();
        $this->travelTo(now()->addMinute()->startOfSecond());
        $person = fn (): User => User::where('personal_number', self::PLAIN_USER)->firstOrFail();
        $person()->markRolesChanged();

        $waiting = [];
        app(UsersExportService::class)->run($waiting);

        $this->grantApprover(self::PLAIN_USER, [['booking_type_id' => 3, 'is_approver' => true, 'is_vice_approver' => false]]);
        $person()->update(['full_name' => 'שם אחר']);
        User::markRolesExported($waiting);

        $this->assertFalse($this->sent(self::PLAIN_USER), 'the role given meanwhile is in no file yet');

        app(UsersExportService::class)->exportToBucket();
        $this->assertContains(['role_id' => 3, 'booking_type_ids' => [3]], $this->bucketRow('223456789')['booking_type_roles']);
    }

    /** @return array<string, array{0: string, 1: bool}> the migration, and whether the column is there before it */
    public static function migrationsThatMarkEverybody(): array
    {
        return [
            'a database without in_app' => ['2026_12_16_090000_add_in_app_to_users.php', false],
            'one where it was added for some of the people' => ['2026_12_16_120000_mark_everybody_in_app.php', true],
        ];
    }

    /** The app holds a super admin (a role, no permission) and whoever lost their last role before in_app was there. */
    #[DataProvider('migrationsThatMarkEverybody')]
    public function test_whoever_was_here_before_in_app_is_cleared_in_the_app_too(string $migration, bool $columnIsThere): void
    {
        $this->hatchOff();
        User::where('personal_number', self::NO_ROLE)->update(['personal_id' => '323456789']);
        app(UsersExportService::class)->exportToBucket();

        if ($columnIsThere) {
            User::query()->toBase()->update(['in_app' => false]);
        } else {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('in_app'));
        }

        $versions = User::orderBy('id')->toBase()->pluck('updated_at', 'id');
        (require database_path('migrations/' . $migration))->up();

        $this->assertSame(0, User::where('in_app', false)->count(), 'everybody');
        $this->assertEquals($versions, User::orderBy('id')->toBase()->pluck('updated_at', 'id'), 'nobody is sent again because of it');

        $superAdmin = User::where('personal_number', self::SUPER_ADMIN)->firstOrFail();
        $superAdmin->syncRoles([]);
        $superAdmin->markRolesChanged();
        app(UsersExportService::class)->exportToBucket();

        $this->assertSame(self::NO_ROLES_LEFT, $this->bucketRow('000000001')['booking_type_roles'], 'no longer a super admin there either');
        $this->assertSame(self::NO_ROLES_LEFT, $this->bucketRow('323456789')['booking_type_roles'], 'nor somebody who lost everything earlier');
    }

    public function test_a_person_who_loses_every_role_goes_out_as_user_on_no_booking_type(): void
    {
        $this->hatchOff();
        User::where('personal_number', self::NO_ROLE)->update(['personal_id' => '323456789']);

        app(UsersExportService::class)->exportToBucket();
        $this->assertNotContains('323456789', $this->bucketPeople(), 'nothing to give and never in the app: no row');

        $this->grantApprover(self::NO_ROLE, [['booking_type_id' => 1, 'is_approver' => true, 'is_vice_approver' => false]]);
        app(UsersExportService::class)->exportToBucket();
        $before = $this->bucketRow('323456789');
        $this->assertSame([['role_id' => 3, 'booking_type_ids' => [1]]], $before['booking_type_roles']);

        $this->grantApprover(self::NO_ROLE, [['booking_type_id' => 1, 'is_approver' => false, 'is_vice_approver' => false]]);
        $this->assertSame(1, app(UsersExportService::class)->exportToBucket()['marked']);
        $after = $this->bucketRow('323456789');

        // Only the value says it: the keys, their order and the rest of the row are those of any other person.
        $this->assertSame(self::NO_ROLES_LEFT, $after['booking_type_roles']);
        $this->assertSame(array_keys($before), array_keys($after));
        $this->assertSame(
            array_diff_key($before, ['booking_type_roles' => 1, 'updated_at' => 1]),
            array_diff_key($after, ['booking_type_roles' => 1, 'updated_at' => 1])
        );

        $this->assertSame('nothing_waiting', app(UsersExportService::class)->exportToBucket()['built']['reason'], 'sent once, like everybody');
    }

    public function test_a_person_without_roles_is_still_known_to_the_app_and_goes_out_on_the_next_change(): void
    {
        $this->hatchOff();
        User::where('personal_number', self::NO_ROLE)->update(['personal_id' => '323456789']);
        $this->grantApprover(self::NO_ROLE, [['booking_type_id' => 1, 'is_approver' => true, 'is_vice_approver' => false]]);
        app(UsersExportService::class)->exportToBucket();
        $this->grantApprover(self::NO_ROLE, [['booking_type_id' => 1, 'is_approver' => false, 'is_vice_approver' => false]]);
        app(UsersExportService::class)->exportToBucket();

        User::where('personal_number', self::NO_ROLE)->firstOrFail()->update(['phone' => '0509999999']);
        app(UsersExportService::class)->exportToBucket();

        $this->assertSame('0509999999', $this->bucketRow('323456789')['phone']);
        $this->assertSame(self::NO_ROLES_LEFT, $this->bucketRow('323456789')['booking_type_roles']);

        // A role given later stands alone, with no "no booking type" beside it.
        $this->grantApprover(self::NO_ROLE, [['booking_type_id' => 2, 'is_approver' => true, 'is_vice_approver' => false]]);
        app(UsersExportService::class)->exportToBucket();

        $this->assertSame([['role_id' => 3, 'booking_type_ids' => [2]]], $this->bucketRow('323456789')['booking_type_roles']);
    }

    public function test_a_person_left_with_web_only_roles_goes_out_as_one_without_roles(): void
    {
        $this->hatchOff();
        User::where('personal_number', self::NO_ROLE)->update(['personal_id' => '323456789']);
        User::where('personal_number', self::NO_ROLE)->firstOrFail()->givePermissionTo('admin_ict_20');
        $this->grantApprover(self::NO_ROLE, [['booking_type_id' => 1, 'is_approver' => true, 'is_vice_approver' => false]]);
        app(UsersExportService::class)->exportToBucket();

        $this->grantApprover(self::NO_ROLE, [['booking_type_id' => 1, 'is_approver' => false, 'is_vice_approver' => false]]);
        app(UsersExportService::class)->exportToBucket();

        $this->assertTrue(User::where('personal_number', self::NO_ROLE)->firstOrFail()->hasPermissionTo('admin_ict_20'), 'they keep it here');
        $this->assertSame(self::NO_ROLES_LEFT, $this->bucketRow('323456789')['booking_type_roles'], 'the app has no תקשוב types');
    }

    public function test_switching_the_hatch_in_the_middle_of_the_day_loses_nobody(): void
    {
        // Hatch off: the bucket way sends the three people. Then a role changes and the hatch is switched on.
        $this->hatchOff();
        app(UsersExportService::class)->exportToBucket();

        $this->grantApprover(self::VICE_APPROVER, [['booking_type_id' => 2, 'is_approver' => true, 'is_vice_approver' => true]]);
        $this->hatchOn();

        $viaHatch = app(UsersExportService::class)->export();

        $this->assertSame([], $viaHatch['errors']);
        $this->assertSame(1, $viaHatch['built']['users']);
        $this->assertSame(1, $viaHatch['marked']);
        $this->assertSame(
            ['000000001', '123456789', '223456789'],
            array_column(json_decode($this->ftp()->get(self::RED_TO_BLACK . $this->usersFileName()), true)['users'], 'personal_id'),
            'the FTP gets the whole day\'s file, with the two people only the bucket way had sent'
        );

        // And back: another change, the hatch off again.
        $this->grantApprover(self::PLAIN_USER, [['booking_type_id' => 1, 'is_approver' => true, 'is_vice_approver' => true]]);
        $this->hatchOff();

        $back = app(UsersExportService::class)->exportToBucket();

        $this->assertSame(1, $back['built']['users']);
        $this->assertSame(3, $back['built']['in_file']);
        $this->assertSame(1, $back['marked']);
    }

    public function test_a_bucket_that_cannot_be_written_keeps_the_people_waiting(): void
    {
        $this->hatchOff();
        $this->partialMock(StorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('putJsonToBucket')->andThrow(new \RuntimeException('bucket full'));
        });

        $failed = app(UsersExportService::class)->exportToBucket();

        $this->assertStringContainsString('bucket full', $failed['errors'][0]);
        $this->assertSame(0, $failed['marked']);
        $this->assertFalse($this->sent(self::VICE_APPROVER), 'not written, so not marked');

        $this->artisan('exportUsersJson:bucket', ['--sync' => true])->expectsOutputToContain('bucket full')->assertExitCode(1);

        // The bucket is back: the same people were still waiting.
        $this->app->forgetInstance(StorageService::class);
        $ok = app(UsersExportService::class)->exportToBucket();

        $this->assertSame([], $ok['errors']);
        $this->assertSame(3, $ok['marked']);
        $this->assertSame(['000000001', '123456789', '223456789'], $this->bucketPeople());
    }

    public function test_the_two_ways_take_the_same_lock(): void
    {
        $lock = Cache::lock('digital-hatch:send-users', 30);
        $this->assertTrue($lock->get());

        $this->hatchOff();
        $this->assertSame(['skipped' => 'busy'], app(UsersExportService::class)->exportToBucket());
        $this->assertFalse($this->sent(self::VICE_APPROVER));

        $this->hatchOn();
        $this->assertTrue(app(UsersExportService::class)->export()['busy']);

        $lock->release();
        $this->assertSame([], app(UsersExportService::class)->export()['errors']);
        $this->assertTrue($this->sent(self::VICE_APPROVER));
    }

    public function test_the_command_says_what_it_did(): void
    {
        $this->hatchOff();

        $this->artisan('exportUsersJson:bucket')->assertExitCode(0);

        $this->artisan('exportUsersJson:bucket')->assertExitCode(0);

        $this->hatchOn();

        $this->artisan('exportUsersJson:bucket')->assertExitCode(0);
    }
}
