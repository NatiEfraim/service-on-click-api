<?php

namespace Tests\Feature;

use App\Enums\BookingTypeEnum;
use App\Enums\DepartmentEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\UnitEnum;
use App\Models\Booking;
use App\Models\BookingValue;
use App\Models\FormField;
use App\Models\SyncFile;
use App\Models\SystemReference;
use App\Models\User;
use App\Services\BookingStatusExportService;
use App\Services\BookingStatusSnapshotService;
use App\Services\SystemReferencesExportService;
use App\Services\UsersExportService;
use Illuminate\Support\Facades\Log;

/**
 * What may leave this system for the mobile app, and what may not. The app has nine booking types (the מפקדת מחנה
 * ones, BookingTypeEnum::mobileSyncedIds()); the ביטחון מידע types (14-16) and the תקשוב types (20-26) live only here.
 *
 * Every r2b stream is checked against that one list - booking statuses (both export paths), booking values, system
 * references and the users file - together with the rule that a person goes out only with every field the file carries.
 */
class MobileSyncScopeTest extends HatchTestCase
{
    /** The nine booking types of the mobile app. */
    private const MOBILE_IDS = [1, 2, 3, 4, 5, 8, 10, 11, 13];

    private const MOBILE_SERIAL = 8100001;
    private const ICT_SERIAL = 8100002;

    protected function setUp(): void
    {
        parent::setUp();

        // Whatever the .env says: these tests judge the content of the files, not which switch is on.
        config(['app.export_json.enabled' => true]);
    }

    private function hatchOff(): void
    {
        config(['services.digital-hatch.enabled' => false]);
    }

    /** A booking made and decided here, as changeStatus leaves one: status_source internal, waiting to be sent. */
    private function decidedHere(int $serial, int $bookingTypeId, int $statusId = 5): Booking
    {
        return Booking::create([
            'serial_number' => $serial,
            'unit_id' => UnitEnum::H->value,
            'booking_type_id' => $bookingTypeId,
            'user_id' => User::where('personal_number', self::PLAIN_USER)->value('id'),
            'status_id' => $statusId,
            'version' => 1,
            'status_source' => 'internal',
            'status_changed_at' => now(),
            'is_status_exported' => false,
        ]);
    }

    private function person(string $personalNumber, string $personalId, array $permissions): User
    {
        $user = User::factory()->create([
            'personal_number' => $personalNumber,
            'personal_id' => $personalId,
            'phone' => '0507654321',
            'unit_id' => UnitEnum::H->value,
        ]);

        $user->givePermissionTo($permissions);

        return $user;
    }

    private function sent(string $personalNumber): bool
    {
        return (bool) User::where('personal_number', $personalNumber)->value('is_exported_role');
    }

    /** @return array<int, array<string, mixed>> the rows of the status file this run queued */
    private function queuedStatusRows(): array
    {
        $payload = SyncFile::query()
            ->where('direction', 'outbound')->where('kind', SyncFile::KIND_BOOKING_STATUS)
            ->latest('id')->value('payload');

        return json_decode((string) $payload, true)['bookings'] ?? [];
    }

    /** @return array<int, array<string, mixed>> the people in the day's users file in the bucket */
    private function bucketRows(): array
    {
        return json_decode($this->bucket()->get('export-json/users/' . $this->usersFileName()), true)['users'];
    }

    //----------------------------- The list itself ------------------------------------//

    public function test_the_mobile_app_has_exactly_the_nine_booking_types_of_the_camp(): void
    {
        $this->assertSame(self::MOBILE_IDS, BookingTypeEnum::mobileSyncedIds());
        $this->assertSame([], array_intersect(BookingTypeEnum::mobileSyncedIds(), BookingTypeEnum::webOnlyIds()));

        $this->assertTrue(BookingTypeEnum::isMobileSyncedId(8));
        $this->assertFalse(BookingTypeEnum::isMobileSyncedId(20), 'תקשוב');
        $this->assertFalse(BookingTypeEnum::isMobileSyncedId(14), 'ביטחון מידע');
        $this->assertFalse(BookingTypeEnum::isMobileSyncedId(null));
    }

    //----------------------------- T1: the booking status file (the SyncFile path) ------------------------------------//

    public function test_a_decision_on_an_ict_booking_is_not_in_the_status_file(): void
    {
        $this->decidedHere(self::MOBILE_SERIAL, 8);
        $this->decidedHere(self::ICT_SERIAL, 20);

        $this->assertTrue(app(BookingStatusExportService::class)->exportStatus()['sent']);

        $this->assertSame([self::MOBILE_SERIAL], array_column($this->queuedStatusRows(), 'serial_number'), 'only the transportation booking');

        // The ICT booking was never in a file, so it is not marked as sent: it simply has nowhere to go.
        $this->assertTrue((bool) Booking::where('serial_number', self::MOBILE_SERIAL)->value('is_status_exported'));
        $this->assertFalse((bool) Booking::where('serial_number', self::ICT_SERIAL)->value('is_status_exported'));
    }

    public function test_an_ict_booking_alone_leaves_the_status_file_unwritten(): void
    {
        $this->decidedHere(self::ICT_SERIAL, 20);

        $this->assertSame(['sent' => false, 'reason' => 'no_decisions'], app(BookingStatusExportService::class)->exportStatus());
        $this->assertSame(0, SyncFile::query()->where('kind', SyncFile::KIND_BOOKING_STATUS)->count());
    }

    //----------------------------- T2: the booking status file (the snapshot path) ------------------------------------//

    public function test_the_snapshot_export_leaves_out_the_web_only_bookings(): void
    {
        $mobile = $this->decidedHere(self::MOBILE_SERIAL, 8);
        $ict = $this->decidedHere(self::ICT_SERIAL, 20);
        $clearance = $this->decidedHere(8100003, 14, 101);

        $waiting = [];
        $result = app(BookingStatusSnapshotService::class)->run($waiting);

        $this->assertTrue($result['written']);
        $this->assertSame(1, $result['bookings']);

        $rows = json_decode($this->bucket()->get('export-json/booking-status/' . $this->statusFileName()), true)['bookings'];
        $this->assertSame([self::MOBILE_SERIAL], array_column($rows, 'serial_number'));

        // Only the transportation booking is waiting to be sent; the two web-only ones are never picked up, so they
        // are never marked either - the flag on them simply stays where it was.
        $this->assertSame([$mobile->id], array_keys($waiting));
        $this->assertNotContains($ict->id, array_keys($waiting));
        $this->assertNotContains($clearance->id, array_keys($waiting));
    }

    public function test_web_only_bookings_alone_leave_the_snapshot_unwritten(): void
    {
        $this->decidedHere(self::ICT_SERIAL, 26);
        $this->decidedHere(8100004, 16);

        $this->assertSame(['written' => false, 'reason' => 'nothing_waiting'], app(BookingStatusSnapshotService::class)->run());
        $this->assertSame([], $this->bucket()->files('export-json/booking-status'));
    }

    //----------------------------- T3: the system references file ------------------------------------//

    public function test_a_system_reference_of_a_web_only_type_is_not_in_the_references_file(): void
    {
        // A clean slate: only the two rows below are waiting.
        SystemReference::query()->toBase()->update(['is_exported' => true]);

        SystemReference::create([
            'booking_type_id' => 1, 'unit_id' => UnitEnum::H->value, 'name' => 'mobile_reference',
            'title' => 'שעות', 'description' => 'שעות הזמנה', 'field_type_id' => FieldTypeEnum::TIME->value,
            'value' => ['hours' => '08:00'], 'is_exported' => false,
        ]);
        SystemReference::create([
            'booking_type_id' => 20, 'unit_id' => UnitEnum::H->value, 'name' => 'ict_reference',
            'title' => 'שעות', 'description' => 'שעות טיפול', 'field_type_id' => FieldTypeEnum::TIME->value,
            'value' => ['hours' => '09:00'], 'is_exported' => false,
        ]);

        $waiting = [];
        $rows = app(SystemReferencesExportService::class)->payload($waiting);

        $this->assertSame(['mobile_reference'], array_column($rows, 'name'));
        $this->assertSame([1], array_column($rows, 'booking_type_id'));
        $this->assertCount(1, $waiting, 'the ICT reference is not waiting to be sent, it simply never goes');
    }

    //----------------------------- Booking values of a web-only booking stay here ------------------------------------//

    /**
     * Today no web-only type can reach the queue even without the guard in queueForMobileApp: types 14 and 20-26 have a
     * TypeRoute, so BookingValueService::update() hands them to updateHandlerValues(), which never queues; and on types
     * 15 and 16 every field is a requester field, which InfosecFormFieldSeeder leaves editable = false, so the endpoint
     * refuses the edit. This pins the invariant itself, so that making one of those fields editable - or dropping a
     * route - cannot start sending the mobile app values for a booking it has never heard of.
     *
     * The other half of the rule (a booking of the nine DOES queue its edits) is
     * BookingWorkflowTest::test_the_approver_corrects_a_date_and_it_is_queued_for_the_mobile_app.
     */
    public function test_editing_values_on_a_web_only_booking_queues_nothing_for_the_mobile_app(): void
    {
        $serial = 8100100;
        $answers = [];

        foreach (BookingTypeEnum::webOnlyIds() as $bookingTypeId) {
            $booking = $this->decidedHere(++$serial, $bookingTypeId, 1);

            $field = FormField::query()
                ->where('booking_type_id', $bookingTypeId)
                ->where('unit_id', UnitEnum::H->value)
                ->where('is_active', true)
                ->orderBy('id')
                ->firstOrFail();

            BookingValue::query()->create(['booking_id' => $booking->id, 'form_field_id' => $field->id, 'value' => 'לפני']);

            $this->app['auth']->forgetGuards();
            $answers[$bookingTypeId] = $this->actingAsPersonalNumber(self::SUPER_ADMIN)
                ->putJson("/api/bookings-approver-management/bookings/{$booking->serial_number}/values", [
                    'values' => [(string) $field->id => 'אחרי'],
                    'version' => 1,
                    'reason' => 'בדיקה',
                ])->status();
        }

        $this->assertSame(
            BookingTypeEnum::webOnlyIds(),
            array_keys($answers),
            'every web-only type was tried: ' . json_encode($answers)
        );
        $this->assertSame(
            0,
            SyncFile::query()->where('kind', SyncFile::KIND_BOOKING_VALUES)->count(),
            'whatever the endpoint answered, nothing was queued for the mobile app'
        );
    }

    //----------------------------- T4 + T5: the users file needs every field it carries ------------------------------------//

    public function test_a_person_without_a_phone_is_left_out_logged_and_keeps_waiting(): void
    {
        $this->hatchOff();
        User::where('personal_number', self::PLAIN_USER)->update(['phone' => null]);

        Log::spy();

        $this->assertSame(
            ['000000001', '123456789'],
            array_column(app(UsersExportService::class)->payload(), 'personal_id'),
            'the plain user has no phone, so there is no row for them'
        );

        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message): bool => str_contains($message, 'personalNumber ' . self::PLAIN_USER) && str_contains($message, 'phone')
        );

        $result = app(UsersExportService::class)->exportToBucket();

        $this->assertSame(2, $result['marked']);
        $this->assertFalse($this->sent(self::PLAIN_USER), 'they go out on the first run after the phone is filled');
        $this->assertSame(['000000001', '123456789'], array_column($this->bucketRows(), 'personal_id'));

        // The phone is filled: nothing else has to happen for them to go.
        User::where('personal_number', self::PLAIN_USER)->update(['phone' => '0509999999']);

        $this->assertSame(1, app(UsersExportService::class)->exportToBucket()['marked']);
        $this->assertTrue($this->sent(self::PLAIN_USER));
        $this->assertSame('0509999999', collect($this->bucketRows())->firstWhere('personal_id', '223456789')['phone']);
    }

    /** The imports make people of an ID number alone, and in_app may be on them: one line for all of them, not one each on every run. */
    public function test_people_with_neither_a_role_nor_a_phone_are_counted_in_one_log_line(): void
    {
        User::factory()->count(3)->bookingOwner()->create(['phone' => null, 'unit_id' => UnitEnum::H->value, 'in_app' => true]);

        Log::spy();

        $this->assertSame(['000000001', '123456789', '223456789'], array_column(app(UsersExportService::class)->payload(), 'personal_id'));

        Log::shouldHaveReceived('info')->withArgs(fn (string $message): bool => str_contains($message, '3 people without a role'))->once();
        Log::shouldNotHaveReceived('warning', fn (string $message): bool => str_contains($message, 'personalNumber  has not been exported'));
    }

    public function test_a_phone_written_with_a_hyphen_goes_out_as_digits(): void
    {
        User::where('personal_number', self::PLAIN_USER)->update(['phone' => '053-1234567']);

        $row = collect(app(UsersExportService::class)->payload())->firstWhere('personal_id', '223456789');

        $this->assertSame('0531234567', $row['phone'], 'what the mobile import accepts: 05XXXXXXXX');
    }

    public function test_a_landline_is_not_a_phone_the_mobile_app_takes(): void
    {
        $this->hatchOff();
        User::where('personal_number', self::PLAIN_USER)->update(['phone' => '03-1234567']);

        $this->assertNull(
            collect(app(UsersExportService::class)->payload())->firstWhere('personal_id', '223456789'),
            'the mobile import accepts 05XXXXXXXX only'
        );
        $this->assertFalse($this->sent(self::PLAIN_USER));
    }

    //----------------------------- T6 + T7: only the roles and types of the mobile app ------------------------------------//

    public function test_a_web_only_role_is_stripped_from_the_row_of_a_person_who_also_has_mobile_roles(): void
    {
        User::where('personal_number', self::VICE_APPROVER)->firstOrFail()->givePermissionTo(['admin_ict_20', 'infosec_officer_14']);

        $row = collect(app(UsersExportService::class)->payload())->firstWhere('personal_id', '123456789');

        $roleIds = array_column($row['booking_type_roles'], 'role_id');
        $typeIds = array_merge(...array_column($row['booking_type_roles'], 'booking_type_ids'));

        $this->assertSame([4], $roleIds, 'the vice approver role alone');
        $this->assertSame([], array_filter($roleIds, fn (int $id): bool => $id >= 101), 'no web-only role id');
        $this->assertSame([], array_diff($typeIds, self::MOBILE_IDS), 'no booking type outside the nine');
    }

    public function test_a_person_who_only_holds_web_only_roles_has_no_row_at_all(): void
    {
        $this->hatchOff();
        $commander = $this->person('1000080', '523456789', ['admin_ict_20', 'admin_ict_26']);

        // Everything else about them is in order: the only reason they stay here is what they hold.
        $this->assertNotNull($commander->personal_id);
        $this->assertNotNull($commander->phone);
        $this->assertNotNull($commander->unit_id);

        $result = app(UsersExportService::class)->exportToBucket();

        $this->assertSame(3, $result['marked'], 'the three people of the fixtures, not the תקשוב commander');
        $this->assertSame(['000000001', '123456789', '223456789'], array_column($this->bucketRows(), 'personal_id'));
        $this->assertFalse($this->sent('1000080'), 'nothing to send, so the flag is never cleared');
    }

    //----------------------------- T8: a field the file carries resets the flag ------------------------------------//

    public function test_changing_a_field_the_users_file_carries_puts_the_person_back_in_the_queue(): void
    {
        $this->hatchOff();
        app(UsersExportService::class)->exportToBucket();

        $this->assertTrue($this->sent(self::VICE_APPROVER));

        foreach ([
            ['phone' => '0509999999'],
            ['personal_id' => '923456789'],
            ['unit_id' => UnitEnum::N->value],
            ['department_id' => DepartmentEnum::BORDERS_AND_EXPOSURE->value],
        ] as $change) {
            User::where('personal_number', self::VICE_APPROVER)->toBase()->update(['is_exported_role' => true]);

            User::where('personal_number', self::VICE_APPROVER)->firstOrFail()->update($change);

            $this->assertFalse($this->sent(self::VICE_APPROVER), 'changing ' . array_key_first($change) . ' queues the person again');
        }

        // A field the file does not carry leaves them as they were.
        User::where('personal_number', self::VICE_APPROVER)->toBase()->update(['is_exported_role' => true]);
        User::where('personal_number', self::VICE_APPROVER)->firstOrFail()->update(['full_name' => 'שם אחר']);

        $this->assertTrue($this->sent(self::VICE_APPROVER), 'the users file does not carry the name');
    }

    public function test_marking_a_person_as_sent_does_not_put_them_back_in_the_queue(): void
    {
        $this->hatchOff();

        $this->assertSame(3, app(UsersExportService::class)->exportToBucket()['marked']);
        $this->assertTrue($this->sent(self::VICE_APPROVER) && $this->sent(self::PLAIN_USER) && $this->sent(self::SUPER_ADMIN));
        $this->assertSame('nothing_waiting', app(UsersExportService::class)->exportToBucket()['built']['reason']);
    }

    //----------------------------- T9: the row is everything the person holds now ------------------------------------//

    public function test_the_row_carries_all_the_roles_the_person_holds_now_and_none_they_lost(): void
    {
        $this->hatchOff();
        $person = $this->person('1000081', '623456789', ['user_1', 'user_2', 'user_4', 'user_5', 'approver_3']);

        app(UsersExportService::class)->exportToBucket();

        $first = collect($this->bucketRows())->firstWhere('personal_id', '623456789');
        $this->assertSame(
            [['role_id' => 3, 'booking_type_ids' => [3]], ['role_id' => 5, 'booking_type_ids' => [1, 2, 4, 5]]],
            $first['booking_type_roles']
        );

        // The approver role goes, two others come. The services call markRolesChanged() on a grant; here the
        // permissions are moved directly, so the person is queued by hand.
        $person->revokePermissionTo('approver_3');
        $person->givePermissionTo(['vice_approver_10', 'transportation_control_officer_8']);
        $person->markRolesChanged();

        $second = app(UsersExportService::class)->exportToBucket();

        $this->assertSame(1, $second['built']['users'], 'only this person was waiting');
        $this->assertSame(1, $second['marked']);

        $row = collect($this->bucketRows())->firstWhere('personal_id', '623456789');

        // The app cleans the person's roles and gives them again from this row, so the row must be the whole truth:
        // the approver role they lost is gone from it, not merely left out of a delta.
        $this->assertSame([
            ['role_id' => 4, 'booking_type_ids' => [10]],
            ['role_id' => 5, 'booking_type_ids' => [1, 2, 4, 5]],
            ['role_id' => 6, 'booking_type_ids' => [8]],
        ], $row['booking_type_roles']);
        $this->assertSame(['personal_id', 'phone', 'unit_id', 'booking_type_roles', 'department_id', 'created_at', 'updated_at'], array_keys($row));
    }
}
