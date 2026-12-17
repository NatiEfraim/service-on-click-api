<?php

namespace Tests\Feature;

use App\Enums\BookingTypeEnum;
use App\Jobs\SendHatchBookingStatusJob;
use App\Jobs\SendHatchUsersJob;
use App\Models\Booking;
use App\Models\BookingType;
use App\Models\SyncConflict;
use App\Models\User;
use App\Services\BookingStatusExportService;
use App\Services\BookingStatusSnapshotService;
use App\Services\ImportBookingService;
use App\Services\UsersExportService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * The r2b side of the digital hatch: two streams (the users file and the booking status file), each with its own command, job and service,
 * so each can be sent - and tested - alone.
 */
class DigitalHatchSendTest extends HatchTestCase
{
    /** A status file as an earlier run of the FTP export left it in its folder of the bucket. */
    private function putStatusFile(string $name, array $bookings): void
    {
        $this->bucket()->put('export-json/ftp/booking-status/' . $name, json_encode(['bookings' => $bookings]));
    }

    private function decision(int $serial, int $statusId): array
    {
        return ['serial_number' => $serial, 'status_id' => $statusId, 'personal_id' => '123456789', 'updated_at' => '1791784345'];
    }

    /** @return array<int, int> */
    private function bookingTypeIds(): array
    {
        return BookingType::query()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    private function row(array $payload, string $personalId): ?array
    {
        return collect($payload)->firstWhere('personal_id', $personalId);
    }

    //----------------------------- The users file ------------------------------------//

    public function test_the_users_file_lists_each_person_with_the_booking_types_of_each_role(): void
    {
        $ids = $this->bookingTypeIds();
        [$first, $second] = $ids;

        // Two roles on different booking types; a deleted person and a person without an ID number never appear.
        User::where('personal_number', self::NO_ROLE)->update(['personal_id' => '323456789']);
        User::where('personal_number', self::NO_ROLE)->firstOrFail()->givePermissionTo(["vice_approver_{$first}", "vice_approver_{$second}", "user_{$second}"]);
        User::where('personal_number', self::APPROVER)->update(['personal_id' => '423456789', 'is_deleted' => true]);
        User::where('personal_number', self::ADMIN)->update(['personal_id' => null]);

        $payload = app(UsersExportService::class)->payload();

        $this->assertSame(['000000001', '123456789', '223456789', '323456789'], array_column($payload, 'personal_id'), 'ordered by ID number');

        // The mobile app knows the booking types 1-13 only: the web-only types (infosec 14-16, ICT 20-25) never travel, whoever holds them.
        $mobileIds = array_values(array_diff($ids, BookingTypeEnum::webOnlyIds()));
        $this->assertSame([1, 2, 3, 4, 5, 8, 10, 11, 13], $mobileIds, 'the shared types are the nine below 14');

        // The super admin holds the role, not permissions: every booking type the app knows. The others hold a permission per type that has
        // their role - the barber type (5) has no vice approver, so the vice approver is listed for every type but that one.
        $this->assertSame([['role_id' => 1, 'booking_type_ids' => $mobileIds]], $this->row($payload, '000000001')['booking_type_roles']);
        $this->assertSame([['role_id' => 4, 'booking_type_ids' => array_values(array_diff($mobileIds, [5]))]], $this->row($payload, '123456789')['booking_type_roles']);
        $this->assertSame([['role_id' => 5, 'booking_type_ids' => $mobileIds]], $this->row($payload, '223456789')['booking_type_roles']);
        $this->assertSame(
            [['role_id' => 4, 'booking_type_ids' => [$first, $second]], ['role_id' => 5, 'booking_type_ids' => [$second]]],
            $this->row($payload, '323456789')['booking_type_roles']
        );

        $viceApprover = $this->row($payload, '123456789');
        $this->assertSame(['personal_id', 'phone', 'unit_id', 'booking_type_roles', 'department_id', 'created_at', 'updated_at'], array_keys($viceApprover));
        $this->assertNull($viceApprover['department_id'], 'no department');
        $this->assertSame('0502222222', $viceApprover['phone']);
        $this->assertSame(1, $viceApprover['unit_id']);
        $this->assertTrue(ctype_digit($viceApprover['created_at']) && ctype_digit($viceApprover['updated_at']), 'unix seconds, as strings');
        $this->assertSame('0503333333', $this->row($payload, '223456789')['phone']);
    }

    public function test_a_role_given_in_the_web_reaches_the_users_file_with_a_newer_updated_at(): void
    {
        User::where('personal_number', self::NO_ROLE)->update(['personal_id' => '323456789']);
        User::where('personal_number', self::NO_ROLE)->toBase()->update(['updated_at' => '2020-01-01 00:00:00']);

        $this->assertNull($this->row(app(UsersExportService::class)->payload(), '323456789'), 'no role yet, not in the file');

        $this->actingAsPersonalNumber(self::ADMIN)
            ->postJson('/api/bookings-admin-management/assign-approver-role', [
                'uuid' => User::where('personal_number', self::NO_ROLE)->value('uuid'),
                'role_assignments' => [['booking_type_id' => 1, 'is_approver' => true, 'is_vice_approver' => false]],
            ])
            ->assertOk();

        $row = $this->row(app(UsersExportService::class)->payload(), '323456789');

        $this->assertSame([['role_id' => 3, 'booking_type_ids' => [1]]], $row['booking_type_roles']);
        $this->assertGreaterThan(strtotime('2020-01-01'), (int) $row['updated_at'], 'a role change touches the person');
    }

    public function test_the_users_stream_writes_the_file_and_puts_it_on_the_ftp_once_per_content(): void
    {
        $name = $this->usersFileName();

        $result = app(UsersExportService::class)->export();

        $this->assertSame([], $result['errors']);
        $this->assertTrue($result['built']['written']);
        $this->assertSame($name, $result['file']);
        $this->assertSame(3, $result['marked'], 'the three people who went out are marked as sent');
        $this->assertStringContainsString(self::RED_TO_BLACK, $result['destination']);

        $json = $this->bucket()->get('export-json/ftp/users/' . $name);
        $this->assertSame($json, $this->ftp()->get(self::RED_TO_BLACK . $name), 'the same bytes in the bucket and on the FTP');
        $this->assertSame(['000000001', '123456789', '223456789'], array_column(json_decode($json, true)['users'], 'personal_id'));

        // Nobody is waiting any more: no new write, no new send.
        $again = app(UsersExportService::class)->export();
        $this->assertFalse($again['built']['written']);
        $this->assertSame('nothing_waiting', $again['built']['reason']);
        $this->assertSame(0, $again['marked']);
        $this->assertNull($again['file']);

        // The admin takes a role away: the person waits again, the day's file is rewritten (the others stay in it) and goes again under the same name.
        $this->app['auth']->forgetGuards();
        $this->actingAsPersonalNumber(self::ADMIN)
            ->postJson('/api/bookings-admin-management/assign-approver-role', [
                'uuid' => User::where('personal_number', self::VICE_APPROVER)->value('uuid'),
                'role_assignments' => [['booking_type_id' => 1, 'is_approver' => false, 'is_vice_approver' => false]],
            ])
            ->assertOk();

        $third = app(UsersExportService::class)->export();

        $this->assertTrue($third['built']['written']);
        $this->assertSame(1, $third['built']['users'], 'only the person whose role changed was waiting');
        $this->assertSame(3, $third['built']['in_file']);
        $this->assertSame(1, $third['marked']);
        $this->assertSame($name, $third['file']);
        $this->assertNotSame($json, $this->ftp()->get(self::RED_TO_BLACK . $name));
        $this->assertSame($this->bucket()->get('export-json/ftp/users/' . $name), $this->ftp()->get(self::RED_TO_BLACK . $name));
    }

    //----------------------------- The users file: the is_exported_role flag ------------------------------------//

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

    /** @return array<int, array<string, mixed>> the people in the day's users file on the fake FTP, in file order */
    private function localUserRows(): array
    {
        $content = json_decode($this->ftp()->get(self::RED_TO_BLACK . $this->usersFileName()), true);

        $this->assertSame(['users'], array_keys($content));

        return $content['users'];
    }

    public function test_a_new_person_waits_and_only_the_people_waiting_go_in_the_file(): void
    {
        $this->assertFalse($this->sent(self::VICE_APPROVER), 'a new person waits to be sent');
        $this->assertArrayNotHasKey('is_exported_role', User::where('personal_number', self::VICE_APPROVER)->firstOrFail()->toArray(), 'bookkeeping, not shown');

        // The super admin went out already. The admin has no ID number (the mobile side knows people by it): never in the file, never marked.
        User::where('personal_number', self::SUPER_ADMIN)->toBase()->update(['is_exported_role' => true]);

        $result = app(UsersExportService::class)->export();

        $this->assertSame([], $result['errors']);
        $this->assertSame(2, $result['marked']);
        $this->assertSame(['123456789', '223456789'], array_column($this->localUserRows(), 'personal_id'));
        $this->assertTrue($this->sent(self::VICE_APPROVER));
        $this->assertTrue($this->sent(self::PLAIN_USER));
        $this->assertFalse($this->sent(self::ADMIN), 'not in the file, so still waiting');
        $this->assertFalse($this->sent(self::APPROVER));
    }

    public function test_a_role_given_or_taken_away_by_the_admin_or_the_super_admin_sends_the_person_again(): void
    {
        app(UsersExportService::class)->export();

        $this->assertTrue($this->sent(self::VICE_APPROVER) && $this->sent(self::PLAIN_USER) && $this->sent(self::SUPER_ADMIN));

        // The admin makes the vice approver the approver of booking type 2 as well: only they wait again.
        $this->grantApprover(self::VICE_APPROVER, [['booking_type_id' => 2, 'is_approver' => true, 'is_vice_approver' => true]]);

        $this->assertFalse($this->sent(self::VICE_APPROVER));
        $this->assertTrue($this->sent(self::PLAIN_USER));
        $this->assertTrue($this->sent(self::SUPER_ADMIN));

        $first = app(UsersExportService::class)->export();

        $this->assertSame(1, $first['built']['users']);
        $this->assertSame(3, $first['built']['in_file'], 'the people sent earlier today stay in the day\'s file');
        $this->assertSame(1, $first['marked']);
        $this->assertSame(['000000001', '123456789', '223456789'], array_column($this->localUserRows(), 'personal_id'), 'ordered by ID number');

        $viceApprover = $this->row($this->localUserRows(), '123456789');
        $this->assertSame(3, $viceApprover['booking_type_roles'][0]['role_id']);
        $this->assertSame([2], $viceApprover['booking_type_roles'][0]['booking_type_ids']);
        $this->assertSame(4, $viceApprover['booking_type_roles'][1]['role_id']);

        // The super admin makes the plain user an admin of booking type 1.
        $this->app['auth']->forgetGuards();
        $this->actingAsPersonalNumber(self::SUPER_ADMIN)
            ->postJson('/api/bookings-super-admin-management/assign-admin-role', [
                'uuid' => User::where('personal_number', self::PLAIN_USER)->value('uuid'),
                'role_assignments' => [['booking_type_id' => 1, 'is_admin' => true]],
            ])
            ->assertOk();

        $this->assertFalse($this->sent(self::PLAIN_USER));

        $second = app(UsersExportService::class)->export();

        $this->assertSame(1, $second['marked']);
        $this->assertSame(3, $second['built']['in_file']);

        $plainUser = $this->row($this->localUserRows(), '223456789');
        $this->assertSame([2, 5], array_column($plainUser['booking_type_roles'], 'role_id'));
        $this->assertSame([1], $plainUser['booking_type_roles'][0]['booking_type_ids']);
        $this->assertSame($viceApprover, $this->row($this->localUserRows(), '123456789'), 'the vice approver\'s row is the one sent before');
    }

    public function test_a_grant_that_changes_nothing_leaves_the_person_sent(): void
    {
        app(UsersExportService::class)->export();
        $updatedAt = User::where('personal_number', self::VICE_APPROVER)->toBase()->value('updated_at');

        // The vice approver holds exactly this already (vice approver of booking type 1, not its approver).
        $this->grantApprover(self::VICE_APPROVER, [['booking_type_id' => 1, 'is_approver' => false, 'is_vice_approver' => true]]);

        $this->assertTrue($this->sent(self::VICE_APPROVER), 'nothing changed, nothing to send');
        $this->assertSame($updatedAt, User::where('personal_number', self::VICE_APPROVER)->toBase()->value('updated_at'));
        $this->assertSame('nothing_waiting', app(UsersExportService::class)->export()['built']['reason']);
    }

    public function test_when_the_send_fails_the_people_keep_waiting_and_go_with_the_next_run(): void
    {
        $this->useUnreachableFtp();

        $failed = app(UsersExportService::class)->export();

        $this->assertNotSame([], $failed['errors']);
        $this->assertSame(0, $failed['marked']);
        $this->assertTrue($failed['built']['written'], 'the file itself is in the bucket');
        $this->assertFalse($this->sent(self::VICE_APPROVER), 'not sent, so not marked');

        // The FTP is back: the same people are still waiting, and their file is in the bucket already.
        Storage::fake('digital-hatch');
        $ok = app(UsersExportService::class)->export();

        $this->assertSame([], $ok['errors']);
        $this->assertSame('unchanged', $ok['built']['reason']);
        $this->assertSame(3, $ok['marked']);
        $this->assertTrue($this->sent(self::VICE_APPROVER) && $this->sent(self::PLAIN_USER) && $this->sent(self::SUPER_ADMIN));
        $this->assertTrue($this->ftp()->exists(self::RED_TO_BLACK . $this->usersFileName()));
    }

    public function test_a_person_whose_roles_changed_while_the_file_was_built_stays_waiting(): void
    {
        $service = app(UsersExportService::class);

        $waiting = [];
        $service->run($waiting);
        $this->assertCount(3, $waiting);

        // A moment after the file was read, the admin changes the vice approver's roles.
        $this->travel(5)->seconds();
        $this->grantApprover(self::VICE_APPROVER, [['booking_type_id' => 2, 'is_approver' => true, 'is_vice_approver' => true]]);

        $this->assertSame(2, User::markRolesExported($waiting));
        $this->assertFalse($this->sent(self::VICE_APPROVER), 'their new roles are not in that file');
        $this->assertTrue($this->sent(self::PLAIN_USER));
        $this->assertTrue($this->sent(self::SUPER_ADMIN));

        $next = $service->export();

        $this->assertSame(1, $next['built']['users']);
        $this->assertSame(1, $next['marked']);
        $this->assertTrue($this->sent(self::VICE_APPROVER));
    }

    public function test_marking_does_not_touch_updated_at_and_a_person_without_one_keeps_waiting(): void
    {
        User::where('personal_number', self::SUPER_ADMIN)->toBase()->update(['updated_at' => '2020-01-01 00:00:00']);
        User::where('personal_number', self::PLAIN_USER)->toBase()->update(['updated_at' => null]);

        $waiting = [];
        app(UsersExportService::class)->run($waiting);

        $this->assertContains('2020-01-01 00:00:00', $waiting);

        // updated_at is one of the fields the users file carries: a person without one is left out and keeps waiting,
        // instead of going out with the "0" the export used to write.
        $plainUserId = (int) User::where('personal_number', self::PLAIN_USER)->value('id');
        $this->assertArrayNotHasKey($plainUserId, $waiting);
        $this->assertCount(2, $waiting, 'the super admin and the vice approver');

        $this->assertSame(2, User::markRolesExported($waiting));
        $this->assertSame('2020-01-01 00:00:00', User::where('personal_number', self::SUPER_ADMIN)->toBase()->value('updated_at'));
        $this->assertFalse($this->sent(self::PLAIN_USER), 'left out of the file, so still waiting');
        $this->assertSame(0, User::markRolesExported($waiting), 'a person is marked once');

        // The marking itself still knows a person whose updated_at is null, and does not write one.
        $this->assertSame(1, User::markRolesExported([$plainUserId => null]));
        $this->assertNull(User::where('personal_number', self::PLAIN_USER)->toBase()->value('updated_at'));
        $this->assertTrue($this->sent(self::PLAIN_USER));
    }

    public function test_the_users_command_sends_and_exits_cleanly(): void
    {
        $this->artisan('exportUsersJson:ftp', ['--sync' => true])->assertExitCode(0);
        $this->artisan('exportUsersJson:ftp', ['--sync' => true])->assertExitCode(0);
    }

    //----------------------------- The booking status file ------------------------------------//

    public function test_the_booking_status_stream_sends_only_the_newest_file_and_again_when_it_grows(): void
    {
        $old = 'SrvOnClick_r2b_booking_status_2026-11-01.json';
        $new = 'SrvOnClick_r2b_booking_status_2026-11-02.json';

        $this->putStatusFile($old, [$this->decision(1, 3)]);
        $this->putStatusFile($new, [$this->decision(2, 4)]);

        $result = app(BookingStatusSnapshotService::class)->export();

        $this->assertSame($new, $result['file']);
        $this->assertTrue($this->ftp()->exists(self::RED_TO_BLACK . $new));
        $this->assertFalse($this->ftp()->exists(self::RED_TO_BLACK . $old), 'a cumulative snapshot: the newest holds the older');

        $this->assertNull(app(BookingStatusSnapshotService::class)->export()['file'], 'same content, not sent again');

        $this->putStatusFile($new, [$this->decision(2, 4), $this->decision(3, 5)]);

        $this->assertSame($new, app(BookingStatusSnapshotService::class)->export()['file']);
        $this->assertSame($this->bucket()->get('export-json/ftp/booking-status/' . $new), $this->ftp()->get(self::RED_TO_BLACK . $new));
    }

    //----------------------------- The booking status file: the is_status_exported flag ------------------------------------//

    /** Two bookings as the mobile app sent them: is_status_exported = 1, it has them. */
    private function importBookings(): void
    {
        $this->putBookingFile([$this->foodBooking(5201), $this->foodBooking(5202)]);
        app(ImportBookingService::class)->importFromBucket(sync: true);
    }

    /** A person decides here (changeStatus): the status moves and the booking waits to be sent. */
    private function decide(int $serial, int $version = 1): void
    {
        $this->app['auth']->forgetGuards();

        $this->actingAsPersonalNumber(self::VICE_APPROVER)
            ->postJson("/api/bookings-approver-management/bookings/{$serial}/status", ['status_id' => 15, 'version' => $version])
            ->assertOk();
    }

    private function exported(int $serial): bool
    {
        return (bool) Booking::where('serial_number', $serial)->value('is_status_exported');
    }

    /** @return array<int, array<string, mixed>> the rows of the day's status file on the fake FTP, by serial number */
    private function localStatusRows(): array
    {
        $content = json_decode($this->ftp()->get(self::RED_TO_BLACK . $this->statusFileName()), true);

        $this->assertSame(['bookings'], array_keys($content));

        return collect($content['bookings'])->keyBy('serial_number')->all();
    }

    public function test_a_decision_made_here_is_exported_once_in_the_shape_of_the_status_file_and_the_flag_follows_it(): void
    {
        $this->importBookings();

        $this->assertTrue($this->exported(5201), 'a booking the mobile app sent has nothing to send');

        // changeStatus: the status and the flag change together.
        $this->decide(5201);
        $this->assertFalse($this->exported(5201), 'the decision waits to be sent');
        $this->assertSame(15, Booking::where('serial_number', 5201)->value('status_id'));

        $result = app(BookingStatusSnapshotService::class)->export();

        $this->assertSame([], $result['errors']);
        $this->assertTrue($result['built']['written']);
        $this->assertSame($this->statusFileName(), $result['file']);
        $this->assertSame(1, $result['marked']);
        $this->assertTrue($this->exported(5201), 'sent, so it is marked');
        $this->assertTrue($this->exported(5202), 'a booking nobody decided on never was in the file');

        $rows = $this->localStatusRows();
        $this->assertSame([5201], array_keys($rows));
        $this->assertSame(['serial_number', 'status_id', 'personal_id', 'comment', 'updated_at'], array_keys($rows[5201]));
        $this->assertNull($rows[5201]['comment'], 'the key is always there; this decision carried no comment');
        $this->assertSame(15, $rows[5201]['status_id']);
        $this->assertSame('123456789', $rows[5201]['personal_id'], 'the ID number of whoever decided');
        $this->assertTrue(ctype_digit($rows[5201]['updated_at']), 'unix seconds, as a string');

        // Nothing is waiting now: nothing is written or sent.
        $again = app(BookingStatusSnapshotService::class)->export();
        $this->assertSame('nothing_waiting', $again['built']['reason']);
        $this->assertNull($again['file']);
        $this->assertSame(0, $again['marked']);
    }

    public function test_the_days_file_keeps_the_earlier_decisions_and_a_booking_decided_again_replaces_its_row(): void
    {
        $this->importBookings();

        $this->decide(5201);
        app(BookingStatusSnapshotService::class)->export();

        $this->decide(5202);
        $second = app(BookingStatusSnapshotService::class)->export();

        $this->assertSame(2, $second['built']['in_file'], 'the earlier decision is still in the file of the day');
        $this->assertSame(1, $second['built']['bookings']);
        $this->assertSame([5201, 5202], array_keys($this->localStatusRows()));

        // Decided again (a later status): the flag is back to waiting, and the booking's row is replaced, not repeated.
        Booking::where('serial_number', 5201)->update(['status_id' => 16, 'version' => 2, 'is_status_exported' => false, 'status_changed_at' => now()]);
        $third = app(BookingStatusSnapshotService::class)->export();

        $rows = $this->localStatusRows();
        $this->assertSame([5201, 5202], array_keys($rows));
        $this->assertSame(16, $rows[5201]['status_id']);
        $this->assertSame(15, $rows[5202]['status_id']);
        $this->assertSame(1, $third['marked']);
        $this->assertTrue($this->exported(5201));
    }

    public function test_a_booking_with_an_open_sync_conflict_is_held_back_and_keeps_waiting(): void
    {
        $this->importBookings();

        $this->decide(5201);
        SyncConflict::create([
            'booking_id' => Booking::where('serial_number', 5201)->value('id'),
            'base_status_id' => 1, 'internal_status_id' => 15, 'external_status_id' => 6, 'state' => SyncConflict::STATE_OPEN,
        ]);

        $result = app(BookingStatusSnapshotService::class)->export();

        $this->assertSame('nothing_waiting', $result['built']['reason']);
        $this->assertFalse($this->exported(5201), 'it waits until a person settles the conflict');
        $this->assertFalse($this->ftp()->exists(self::RED_TO_BLACK . $this->statusFileName()));
    }

    public function test_when_the_send_fails_the_bookings_keep_waiting_and_go_with_the_next_run(): void
    {
        $this->importBookings();
        $this->decide(5201);
        $this->useUnreachableFtp();

        $failed = app(BookingStatusSnapshotService::class)->export();

        $this->assertNotSame([], $failed['errors']);
        $this->assertSame(0, $failed['marked']);
        $this->assertFalse($this->exported(5201), 'not sent, so not marked');

        // The FTP is back: the file of the day is still in the bucket and the booking still waits.
        Storage::fake('digital-hatch');
        $ok = app(BookingStatusSnapshotService::class)->export();

        $this->assertSame([], $ok['errors']);
        $this->assertSame(1, $ok['marked']);
        $this->assertTrue($this->exported(5201));
        $this->assertTrue($this->ftp()->exists(self::RED_TO_BLACK . $this->statusFileName()));
    }

    public function test_the_bucket_export_leaves_the_flag_to_the_hatch(): void
    {
        $this->importBookings();
        $this->decide(5201);

        $this->assertTrue(app(BookingStatusExportService::class)->exportStatus()['sent']);
        $inBucket = json_decode($this->bucket()->get('export-json/booking-status/' . $this->statusFileName()), true)['bookings'];

        $this->assertSame([5201], array_column($inBucket, 'serial_number'));
        $this->assertFalse($this->exported(5201), 'only the hatch turns the flag');

        $this->assertSame(1, app(BookingStatusSnapshotService::class)->export()['marked']);
        $this->assertSame($inBucket, array_values($this->localStatusRows()), 'the same row by both ways');
        $this->assertTrue($this->exported(5201));
    }

    //----------------------------- Each stream alone ------------------------------------//

    public function test_each_stream_is_sent_on_its_own(): void
    {
        $this->putStatusFile($this->statusFileName(), [$this->decision(2, 4)]);

        app(UsersExportService::class)->export();

        $this->assertSame([self::RED_TO_BLACK . $this->usersFileName()], $this->ftp()->allFiles(), 'the users stream does not touch the status file');

        app(BookingStatusSnapshotService::class)->export();

        $this->assertEqualsCanonicalizing(
            [self::RED_TO_BLACK . $this->usersFileName(), self::RED_TO_BLACK . $this->statusFileName()],
            $this->ftp()->allFiles()
        );
    }

    public function test_files_are_written_to_the_ftp_disk_and_match_what_is_in_the_bucket(): void
    {
        $this->putStatusFile($this->statusFileName(), [$this->decision(2, 4)]);

        $users = app(UsersExportService::class)->export();
        $status = app(BookingStatusSnapshotService::class)->export();

        $this->assertSame([], [...$users['errors'], ...$status['errors']]);
        $this->assertStringContainsString('FTP', $users['destination']);
        $this->assertSame($this->bucket()->get('export-json/ftp/users/' . $this->usersFileName()), $this->ftp()->get(self::RED_TO_BLACK . $this->usersFileName()));
        $this->assertSame($this->bucket()->get('export-json/ftp/booking-status/' . $this->statusFileName()), $this->ftp()->get(self::RED_TO_BLACK . $this->statusFileName()));
    }


    //----------------------------- Commands and jobs ------------------------------------//

    public function test_each_command_queues_only_its_own_job_and_sends_nothing_until_it_runs(): void
    {
        Queue::fake();

        $this->artisan('exportUsersJson:ftp')->expectsOutputToContain('SendHatchUsersJob queued')->assertExitCode(0);

        Queue::assertPushed(SendHatchUsersJob::class, 1);
        Queue::assertNotPushed(SendHatchBookingStatusJob::class);

        $this->artisan('exportBookingStatusJson:ftp')->expectsOutputToContain('SendHatchBookingStatusJob queued')->assertExitCode(0);

        Queue::assertPushed(SendHatchBookingStatusJob::class, 1);
        $this->assertSame([], $this->ftp()->allFiles());
        $this->assertSame([], $this->bucket()->allFiles('export-json'), 'no file is built until a job runs');
    }

    public function test_force_is_passed_on_to_the_queued_job(): void
    {
        Queue::fake();

        $this->artisan('exportUsersJson:ftp', ['--force' => true])->assertExitCode(0);

        Queue::assertPushed(SendHatchUsersJob::class, fn (SendHatchUsersJob $job): bool => $job->force === true);
    }

    public function test_the_jobs_do_the_work_of_their_stream(): void
    {
        $this->putStatusFile($this->statusFileName(), [$this->decision(2, 4)]);

        SendHatchUsersJob::dispatchSync();
        $this->assertSame([self::RED_TO_BLACK . $this->usersFileName()], $this->ftp()->allFiles());

        SendHatchBookingStatusJob::dispatchSync();
        $this->assertTrue($this->ftp()->exists(self::RED_TO_BLACK . $this->statusFileName()));
    }

    public function test_with_sync_each_command_sends_now_and_exits_cleanly(): void
    {
        $this->putStatusFile($this->statusFileName(), [$this->decision(2, 4)]);

        $this->artisan('exportUsersJson:ftp', ['--sync' => true])->assertExitCode(0);
        $this->assertSame([self::RED_TO_BLACK . $this->usersFileName()], $this->ftp()->allFiles());

        $this->artisan('exportBookingStatusJson:ftp', ['--sync' => true])->assertExitCode(0);

        $this->artisan('exportUsersJson:ftp', ['--sync' => true])->assertExitCode(0);
        $this->artisan('exportBookingStatusJson:ftp', ['--sync' => true])->assertExitCode(0);
    }

    public function test_nothing_is_queued_or_sent_while_the_hatch_is_disabled(): void
    {
        config(['services.digital-hatch.enabled' => false]);
        Queue::fake();
        $this->putStatusFile($this->statusFileName(), [$this->decision(2, 4)]);

        $this->assertSame(['enabled' => false], app(UsersExportService::class)->export());
        $this->assertSame(['enabled' => false], app(BookingStatusSnapshotService::class)->export());

        $this->artisan('exportUsersJson:ftp')->expectsOutputToContain('disabled')->assertExitCode(0);
        $this->artisan('exportBookingStatusJson:ftp', ['--sync' => true])->expectsOutputToContain('disabled')->assertExitCode(0);

        Queue::assertNothingPushed();
        $this->assertSame([], $this->ftp()->allFiles());
        $this->assertSame([], $this->bucket()->allFiles('export-json/ftp/users'));
    }

    public function test_an_unreachable_ftp_fails_the_run_and_the_job_instead_of_looking_like_a_success(): void
    {
        $this->putStatusFile($this->statusFileName(), [$this->decision(2, 4)]);
        $this->useUnreachableFtp();

        $this->assertNotSame([], app(UsersExportService::class)->export()['errors']);
        $this->assertNotSame([], app(BookingStatusSnapshotService::class)->export()['errors']);

        $this->artisan('exportUsersJson:ftp', ['--sync' => true])->assertExitCode(1);
        $this->artisan('exportBookingStatusJson:ftp', ['--sync' => true])->assertExitCode(1);

        // Thrown, so the queue tries again after the back-off.
        $this->expectException(\RuntimeException::class);
        SendHatchUsersJob::dispatchSync();
    }
}
