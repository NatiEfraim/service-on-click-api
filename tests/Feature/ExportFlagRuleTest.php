<?php

namespace Tests\Feature;

use App\Enums\DigitalHatchFileEnum;
use App\Models\Booking;
use App\Models\BookingRestrictionDate;
use App\Models\Department;
use App\Models\DigitalHatchSentFile;
use App\Models\SystemReference;
use App\Models\Unit;
use App\Models\User;
use App\Services\BookingStatusExportService;
use App\Services\BookingStatusSnapshotService;
use App\Services\ImportBookingService;
use App\Services\OrgExportService;
use App\Services\SystemReferencesExportService;
use App\Services\UsersExportService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The one rule of the four r2b exports - users, units with their departments, system references, booking statuses:
 *
 *   false      the row waits. The bucket export and the FTP export send the waiting rows, and no others.
 *   true       the FTP export sent the row. The bucket export never turns it, so the FTP export still finds the row.
 *   a change   to something the file carries turns it back to false, whenever the change is made.
 *
 * The flags: users.is_exported_role, units / departments / system_references.is_exported, bookings.is_status_exported.
 */
class ExportFlagRuleTest extends HatchTestCase
{
    private const SETTINGS = '/api/bookings-approver-management/system-references';

    protected function setUp(): void
    {
        parent::setUp();

        // Whatever the .env says about the bucket export.
        config(['app.export_json.enabled' => true]);
    }

    /** @return array<string, array{0: string}> */
    public static function streams(): array
    {
        return [
            'users' => ['users'],
            'units and departments' => ['org'],
            'system references' => ['system_references'],
            'booking statuses' => ['booking_status'],
        ];
    }

    //----------------------------- One vocabulary for the four files ------------------------------------//

    /** Two rows of the stream wait and the rest was sent. @return array<int, int|string> the two, by what the file calls them */
    private function twoWait(string $stream): array
    {
        if ($stream === 'users') {
            User::where('personal_number', self::SUPER_ADMIN)->toBase()->update(['is_exported_role' => true]);

            return ['123456789', '223456789'];
        }

        if ($stream === 'org') {
            Department::query()->toBase()->update(['is_exported' => true]);
            Unit::query()->whereNotIn('name', ['N', 'R'])->toBase()->update(['is_exported' => true]);

            return [2, 4];
        }

        if ($stream === 'system_references') {
            $ids = [$this->referenceId('contact_phone_car_booking'), $this->referenceId('restriction_dates_car_booking')];
            SystemReference::query()->whereKey($ids)->toBase()->update(['is_exported' => false]);
            sort($ids);

            return $ids;
        }

        $this->putBookingFile([$this->foodBooking(5201), $this->foodBooking(5202), $this->foodBooking(5203)]);
        app(ImportBookingService::class)->importFromBucket(sync: true);
        $this->decide(5201, self::VICE_APPROVER, 15, 1);
        $this->decide(5202, self::VICE_APPROVER, 15, 1);

        return [5201, 5202];
    }

    /** Changes one of the two, as its screen does. @return int|string the row, by what the file calls it */
    private function change(string $stream): int|string
    {
        if ($stream === 'users') {
            User::where('personal_id', '123456789')->firstOrFail()->update(['phone' => '0509999999']);

            return '123456789';
        }

        if ($stream === 'org') {
            Unit::findOrFail(2)->update(['name' => 'NO']);

            return 2;
        }

        if ($stream === 'system_references') {
            $this->saveSetting('contact_phone_car_booking', ['contact_phone' => '0501234567']);

            return $this->referenceId('contact_phone_car_booking');
        }

        $this->decide(5201, self::APPROVER, 3, 2);

        return 5201;
    }

    private function toBucket(string $stream): array
    {
        return match ($stream) {
            'users' => app(UsersExportService::class)->exportToBucket(),
            'org' => app(OrgExportService::class)->exportToBucket(),
            'system_references' => app(SystemReferencesExportService::class)->exportToBucket(),
            'booking_status' => app(BookingStatusExportService::class)->exportStatus(),
        };
    }

    private function toFtp(string $stream): array
    {
        return match ($stream) {
            'users' => app(UsersExportService::class)->export(),
            'org' => app(OrgExportService::class)->export(),
            'system_references' => app(SystemReferencesExportService::class)->export(),
            'booking_status' => app(BookingStatusSnapshotService::class)->export(),
        };
    }

    private function waits(string $stream, int|string $row): bool
    {
        return !match ($stream) {
            'users' => User::where('personal_id', $row)->value('is_exported_role'),
            'org' => Unit::where('application_id', $row)->value('is_exported'),
            'system_references' => SystemReference::whereKey($row)->value('is_exported'),
            'booking_status' => Booking::where('serial_number', $row)->value('is_status_exported'),
        };
    }

    private function fileName(string $stream): string
    {
        return "SrvOnClick_r2b_{$stream}_{$this->today()}.json";
    }

    /** @return array<int, int|string> the rows of the day's file in the bucket export's folder */
    private function inBucket(string $stream): array
    {
        return $this->rowsOf($stream, $this->bucket()->get(DigitalHatchFileEnum::from($stream)->bucketDirectory() . '/' . $this->fileName($stream)));
    }

    /** @return array<int, int|string> the rows of the day's file on the FTP */
    private function onFtp(string $stream): array
    {
        return $this->rowsOf($stream, $this->ftp()->get(self::RED_TO_BLACK . $this->fileName($stream)));
    }

    private function rowsOf(string $stream, ?string $json): array
    {
        [$root, $column] = match ($stream) {
            'users' => ['users', 'personal_id'],
            'org' => ['units', 'application_id'],
            'system_references' => ['system_references', 'id'],
            'booking_status' => ['bookings', 'serial_number'],
        };

        $rows = array_column(json_decode((string) $json, true)[$root] ?? [], $column);
        sort($rows);

        return $rows;
    }

    private function referenceId(string $name): int
    {
        return (int) SystemReference::where('name', $name)->where('unit_id', 1)->value('id');
    }

    private function saveSetting(string $name, array $details): void
    {
        $this->app['auth']->forgetGuards();

        $this->actingAsPersonalNumber(self::APPROVER)
            ->putJson(self::SETTINGS, ['booking_type_id' => 1, 'details_values' => [$this->referenceId($name) => $details]])
            ->assertOk();
    }

    private function decide(int $serial, string $by, int $statusId, int $version): void
    {
        $this->app['auth']->forgetGuards();

        $this->actingAsPersonalNumber($by)
            ->postJson("/api/bookings-approver-management/bookings/{$serial}/status", ['status_id' => $statusId, 'version' => $version])
            ->assertOk();
    }

    /** What an export does after it sent the rows it read: marks those that are still as it read them. */
    private function mark(string $model, array $versions): void
    {
        $model::markExported($versions);
    }

    /** @return array<int, ?string> every row of the table with the version an export reads now */
    private function versions(string $model): array
    {
        return $model::query()->toBase()->pluck('updated_at', 'id')->all();
    }

    //----------------------------- The bucket ------------------------------------//

    #[DataProvider('streams')]
    public function test_the_bucket_export_sends_the_waiting_rows_alone_and_they_keep_waiting(string $stream): void
    {
        [$first, $second] = $this->twoWait($stream);

        $result = $this->toBucket($stream);

        $this->assertSame([$first, $second], $this->inBucket($stream));
        $this->assertTrue($this->waits($stream, $first) && $this->waits($stream, $second), 'only the FTP export turns the flag');
        $this->assertArrayNotHasKey('marked', $result, 'the bucket export marks nothing');
        $this->assertSame([], $this->ftp()->allFiles());

        // Still waiting, so a second run has the same rows.
        $this->toBucket($stream);

        $this->assertSame([$first, $second], $this->inBucket($stream));
        $this->assertTrue($this->waits($stream, $first) && $this->waits($stream, $second));
    }

    #[DataProvider('streams')]
    public function test_the_bucket_export_works_the_same_with_the_hatch_off(string $stream): void
    {
        $rows = $this->twoWait($stream);
        config(['services.digital-hatch.enabled' => false]);

        $this->toBucket($stream);

        $this->assertSame($rows, $this->inBucket($stream));
        $this->assertTrue($this->waits($stream, $rows[0]) && $this->waits($stream, $rows[1]));
    }

    //----------------------------- The FTP ------------------------------------//

    #[DataProvider('streams')]
    public function test_the_ftp_export_still_finds_what_the_bucket_export_took_and_turns_it_true(string $stream): void
    {
        [$first, $second] = $this->twoWait($stream);
        $this->toBucket($stream);

        $result = $this->toFtp($stream);

        $this->assertSame([], $result['errors']);
        $this->assertSame(2, $result['marked']);
        $this->assertSame([$first, $second], $this->onFtp($stream));
        $this->assertFalse($this->waits($stream, $first) || $this->waits($stream, $second));

        // Nobody waits any more: neither export has anything to send.
        $this->assertSame('nothing_waiting', $this->toFtp($stream)['built']['reason']);
        $again = $this->toBucket($stream);
        $this->assertSame($stream === 'booking_status' ? 'no_decisions' : 'nothing_waiting', $again['reason'] ?? $again['built']['reason']);
    }

    #[DataProvider('streams')]
    public function test_a_send_that_failed_leaves_the_rows_waiting(string $stream): void
    {
        $rows = $this->twoWait($stream);
        $this->useUnreachableFtp();

        $this->assertNotSame([], $this->toFtp($stream)['errors']);
        $this->assertTrue($this->waits($stream, $rows[0]) && $this->waits($stream, $rows[1]));

        Storage::fake('digital-hatch');
        $this->assertSame([], $this->toFtp($stream)['errors']);

        $this->assertSame($rows, $this->onFtp($stream));
        $this->assertFalse($this->waits($stream, $rows[0]) || $this->waits($stream, $rows[1]));
    }

    //----------------------------- A change ------------------------------------//

    /**
     * The bucket file and the FTP file are what waits now (2026-12-22), and the FTP's file of the day is replaced by each run.
     * The booking status file alone still keeps on the FTP what already went today.
     */
    #[DataProvider('streams')]
    public function test_a_change_sends_that_row_again_and_no_other(string $stream): void
    {
        $rows = $this->twoWait($stream);
        $this->toFtp($stream);

        $changed = $this->change($stream);

        $this->assertTrue($this->waits($stream, $changed));
        $this->assertFalse($this->waits($stream, $rows[0] === $changed ? $rows[1] : $rows[0]), 'the other one did not change');

        $this->toBucket($stream);
        $this->assertSame([$changed], $this->inBucket($stream));

        $result = $this->toFtp($stream);

        $this->assertSame(1, $result['marked']);
        $this->assertSame($stream === 'booking_status' ? $rows : [$changed], $this->onFtp($stream), 'only what waited; the booking status file keeps the day');
        $this->assertFalse($this->waits($stream, $changed));
    }

    /** These two files carry no time, so taking a change back makes the very file that went out before it. */
    #[DataProvider('filesWithoutATime')]
    public function test_a_change_taken_back_on_the_same_day_reaches_the_ftp_too(string $stream, callable $set): void
    {
        $this->twoWait($stream);
        $this->toFtp($stream);

        $set('first');
        $this->toFtp($stream);
        $first = $this->ftp()->get(self::RED_TO_BLACK . $this->fileName($stream));

        $set('second');
        $this->toFtp($stream);
        $this->assertNotSame($first, $this->ftp()->get(self::RED_TO_BLACK . $this->fileName($stream)));

        $set('first');
        $this->assertSame(1, $this->toFtp($stream)['marked']);
        $this->assertSame($first, $this->ftp()->get(self::RED_TO_BLACK . $this->fileName($stream)), 'the FTP holds what is true now');
    }

    /** @return array<string, array{0: string, 1: callable}> */
    public static function filesWithoutATime(): array
    {
        return [
            'units and departments' => ['org', fn (string $name) => Unit::findOrFail(2)->update(['name' => $name === 'first' ? 'NA' : 'NB'])],
            'system references' => ['system_references', fn (string $phone) => SystemReference::where('name', 'contact_phone_car_booking')->firstOrFail()->update(['value' => json_encode(['contact_phone' => $phone])])],
        ];
    }

    /**
     * A later FTP run of the same day holds only what waits then (2026-12-22), whatever crossed earlier. The booking status file
     * alone goes on from what already crossed today, even when that is in the archive alone.
     */
    #[DataProvider('streams')]
    public function test_a_later_ftp_run_of_the_day_holds_only_what_waits_then(string $stream): void
    {
        $rows = $this->twoWait($stream);
        $this->toFtp($stream);
        $this->bucket()->deleteDirectory(DigitalHatchFileEnum::from($stream)->ftpBucketDirectory());

        $changed = $this->change($stream);
        $this->toFtp($stream);

        $this->assertSame($stream === 'booking_status' ? $rows : [$changed], $this->onFtp($stream));
    }

    public function test_rows_that_wait_again_with_nothing_new_in_them_never_empty_the_ftp_file(): void
    {
        $rows = $this->twoWait('org');
        $this->toFtp('org');
        $this->bucket()->deleteDirectory(DigitalHatchFileEnum::ORG->ftpBucketDirectory());

        // As a migration does: the flag alone, not a change.
        Unit::query()->whereIn('name', ['N', 'R'])->toBase()->update(['is_exported' => false]);

        $this->assertSame([], $this->toFtp('org')['errors']);
        $this->assertSame($rows, $this->onFtp('org'));
        $this->assertFalse($this->waits('org', 2) || $this->waits('org', 4));
    }

    //----------------------------- A change is never lost ------------------------------------//

    /** @return array<string, array{0: class-string<Model>, 1: string, 2: array<string, mixed>}> */
    public static function changesOfAnExportedField(): array
    {
        return [
            'a unit' => [Unit::class, 'N', ['application_id' => 42]],
            'a department' => [Department::class, 'נס"א', ['application_name' => 'NSA']],
            'a system reference' => [SystemReference::class, 'contact_phone_car_booking', ['value' => '{"contact_phone":"0501234567"}']],
        ];
    }

    /** A save loads a row that waits, the export marks it as sent, and only then the save is done. */
    #[DataProvider('changesOfAnExportedField')]
    public function test_a_change_saved_after_the_export_marked_the_row_still_goes_out(string $model, string $name, array $change): void
    {
        $model::query()->toBase()->update(['is_exported' => false]);
        $loaded = $model::where('name', $name)->firstOrFail();
        $this->mark($model, $this->versions($model));
        $this->assertTrue((bool) $loaded->fresh()->is_exported);

        $loaded->update($change);

        $this->assertFalse((bool) $loaded->fresh()->is_exported, 'the change is in no file yet');
        $this->assertFalse((bool) $loaded->is_exported, 'and the model knows it');
    }

    /** The export reads a row, and the row changes within the same second. */
    #[DataProvider('changesOfAnExportedField')]
    public function test_a_change_in_the_second_the_export_read_the_row_still_goes_out(string $model, string $name, array $change): void
    {
        $this->freezeSecond();
        $model::query()->toBase()->update(['is_exported' => false, 'updated_at' => now()]);
        $read = $this->versions($model);

        $model::where('name', $name)->firstOrFail()->update($change);
        $this->mark($model, $read);

        $this->assertFalse((bool) $model::where('name', $name)->value('is_exported'), 'the change is in no file yet');
        $this->assertSame(1, $model::query()->where('is_exported', false)->count(), 'every other row was sent as it is');
    }

    /** The same for what the row's own columns do not show: the booking types of a unit, and the units a department moved between. */
    public function test_a_change_in_another_table_in_the_second_the_export_read_the_row_still_goes_out(): void
    {
        $this->freezeSecond();
        Unit::query()->toBase()->update(['is_exported' => false, 'updated_at' => now()]);
        $read = $this->versions(Unit::class);

        $unitM = (int) Unit::where('name', 'M')->value('id');
        $this->actingAsPersonalNumber(self::SUPER_ADMIN)
            ->putJson("/api/bookings-super-admin-management/org/units/{$unitM}/booking-types", ['booking_type_ids' => [1, 13]])
            ->assertOk();
        Department::where('name', 'נס"א')->firstOrFail()->update(['unit_id' => Unit::where('name', 'N')->value('id')]);
        $this->mark(Unit::class, $read);

        $this->assertEqualsCanonicalizing(['M', 'H', 'N'], Unit::where('is_exported', false)->pluck('name')->all());
    }

    /** The users file carries the unit's and the department's application id, so a new one is a change of each of their people. */
    public function test_a_new_application_id_of_a_unit_in_the_second_the_export_read_its_people_still_goes_out(): void
    {
        $this->freezeSecond();
        User::query()->toBase()->update(['is_exported_role' => false, 'updated_at' => now()]);
        $read = $this->versions(User::class);

        User::markRolesChangedFor('unit_id', 1);
        User::markRolesExported($read);

        $this->assertSame(User::where('unit_id', 1)->count(), User::where('unit_id', 1)->where('is_exported_role', false)->count());
        $this->assertGreaterThan(0, User::where('unit_id', 1)->count());
    }

    //----------------------------- The settings screen ------------------------------------//

    public function test_saving_a_setting_as_it_is_sends_nothing_and_a_new_value_does(): void
    {
        $id = $this->referenceId('contact_phone_car_booking');
        $this->saveSetting('contact_phone_car_booking', ['contact_phone' => '0501234567']);
        $this->toFtp('system_references');
        $this->assertFalse($this->waits('system_references', $id));

        $this->saveSetting('contact_phone_car_booking', ['contact_phone' => '0501234567']);
        $this->assertFalse($this->waits('system_references', $id), 'nothing changed');

        $this->saveSetting('contact_phone_car_booking', ['contact_phone' => '0507654321']);
        $this->assertTrue($this->waits('system_references', $id));
    }

    /** The blocked dates are in a table of their own: the record itself looks the same after the save. */
    public function test_a_new_blocked_date_sends_its_record_even_when_the_export_has_just_marked_it(): void
    {
        $id = $this->referenceId('restriction_dates_car_booking');
        $date = now()->addDays(20)->next('Monday')->toDateString();
        $this->assertFalse($this->waits('system_references', $id));

        $this->saveSetting('restriction_dates_car_booking', ['dates' => [$date]]);

        $this->assertTrue($this->waits('system_references', $id));
        $this->assertSame([$date], BookingRestrictionDate::where('booking_type_id', 1)->pluck('date')->map(fn ($day): string => substr((string) $day, 0, 10))->all());

        $this->toFtp('system_references');
        $this->saveSetting('restriction_dates_car_booking', ['dates' => [$date]]);
        $this->assertFalse($this->waits('system_references', $id), 'the same dates: nothing changed');

        $this->saveSetting('restriction_dates_car_booking', ['dates' => []]);
        $this->assertTrue($this->waits('system_references', $id));
    }

    //----------------------------- What the application holds ------------------------------------//

    /** The application may have read the bucket file, so somebody in it who loses every role still needs the row that clears them there. */
    public function test_a_person_only_the_bucket_export_sent_is_cleared_when_they_lose_every_role(): void
    {
        User::query()->toBase()->update(['in_app' => false]);
        $this->toBucket('users');

        $person = User::where('personal_id', '223456789')->firstOrFail();
        $person->syncPermissions([]);
        $person->markRolesChanged();

        $this->toFtp('users');

        $row = collect(json_decode($this->ftp()->get(self::RED_TO_BLACK . $this->usersFileName()), true)['users'])->firstWhere('personal_id', '223456789');
        $this->assertSame([['role_id' => 5, 'booking_type_ids' => [9999]]], $row['booking_type_roles']);
    }

    /** The same when they lose them while the file with their roles is on its way to the FTP. */
    public function test_a_person_who_loses_every_role_during_the_send_is_cleared_by_the_next_file(): void
    {
        User::query()->toBase()->update(['in_app' => false]);
        // The ledger is written the moment the file is on the FTP, before anybody is marked.
        DigitalHatchSentFile::created(function (DigitalHatchSentFile $sent): void {
            if ($sent->destination !== DigitalHatchSentFile::DESTINATION_BUCKET && !$this->app->bound('test.changed')) {
                $this->app->instance('test.changed', true);
                $person = User::where('personal_id', '223456789')->firstOrFail();
                $person->syncPermissions([]);
                $person->markRolesChanged();
            }
        });

        $this->toFtp('users');
        $this->assertTrue($this->waits('users', '223456789'), 'the file that went still has their roles');
        $this->assertFalse($this->waits('users', '123456789'));

        $this->toFtp('users');

        $row = collect(json_decode($this->ftp()->get(self::RED_TO_BLACK . $this->usersFileName()), true)['users'])->firstWhere('personal_id', '223456789');
        $this->assertSame([['role_id' => 5, 'booking_type_ids' => [9999]]], $row['booking_type_roles']);
    }
}
