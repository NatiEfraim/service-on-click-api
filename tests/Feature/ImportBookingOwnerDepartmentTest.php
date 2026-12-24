<?php

namespace Tests\Feature;

use App\Enums\DepartmentEnum;
use App\Enums\RoleEnum;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingValue;
use App\Models\Department;
use App\Models\User;
use App\Services\ImportBookingService;
use App\Services\UsersExportService;

/**
 * "בחירת רמ"ד תו"ב" since the mobile change of 2026-12-10: the select offers the רמ"ד תו"ב themselves, a requester
 * who had no department joins the department of the one they chose, and the booking arrives with that department.
 * Here the owner of such a booking gets the same department - only when they have none.
 */
class ImportBookingOwnerDepartmentTest extends ImportJsonTestCase
{
    private function import(): void
    {
        app(ImportBookingService::class)->importFromBucket(sync: true);
    }

    /** The select's node as the mobile app writes it now: the department's pinned option, the officer as its display name. */
    private function handlerNode(int $fieldId, int $optionId, string $officer): array
    {
        return $this->node($fieldId, null, 5, null, array_merge($this->option($optionId, $fieldId), ['display_name' => $officer]));
    }

    /** A transportation booking (8) routed to תקיפה ואש (3): option 359 of field 107. */
    private function transportationBooking(int $serialNumber, array $overrides = []): array
    {
        return $this->bookingRecord($serialNumber, 8, [$this->handlerNode(107, 359, 'מיה ונונו')], $overrides + ['department_id' => 3]);
    }

    /** The owner as the web knows them before the booking arrives, already sent to the mobile app. */
    private function owner(array $attributes = []): User
    {
        $owner = User::factory()->create($attributes + ['personal_id' => self::OWNER, 'unit_id' => 1]);

        User::query()->whereKey($owner->id)->toBase()->update(['is_exported_role' => true]);

        return $owner->fresh();
    }

    private function valueRows(int $serialNumber): array
    {
        return BookingValue::where('booking_id', Booking::where('serial_number', $serialNumber)->value('id'))
            ->orderBy('form_field_id')->orderBy('option_field_id')
            ->get()
            ->map(fn (BookingValue $value): array => [(int) $value->form_field_id, $value->option_field_id === null ? null : (int) $value->option_field_id, $value->value])
            ->all();
    }

    public function test_an_owner_without_a_department_takes_the_department_of_the_booking(): void
    {
        $owner = $this->owner();

        $this->putBookingFile([$this->transportationBooking(1201)]);
        $this->import();

        $owner->refresh();

        $this->assertSame(DepartmentEnum::STRIKE_AND_FIRE->value, (int) $owner->department_id);
        $this->assertSame(DepartmentEnum::STRIKE_AND_FIRE->value, (int) Booking::where('serial_number', 1201)->value('department_id'));
        $this->assertFalse($owner->is_exported_role, 'the person goes out again in the next users file');

        $audit = AuditLog::query()->where('action', 'user.department.change')->where('entity_id', $owner->actorId())->sole();

        $this->assertSame('sync:import', $audit->actor_id);
        $this->assertSame(1201, (int) $audit->booking_serial);
    }

    public function test_a_department_the_owner_already_has_is_never_changed(): void
    {
        $owner = $this->owner(['department_id' => DepartmentEnum::LID->value]);

        $this->putBookingFile([$this->transportationBooking(1202)]);
        $this->import();

        $owner->refresh();

        $this->assertSame(DepartmentEnum::LID->value, (int) $owner->department_id);
        $this->assertTrue($owner->is_exported_role, 'nothing changed, nothing to send');
        $this->assertSame(DepartmentEnum::STRIKE_AND_FIRE->value, (int) Booking::where('serial_number', 1202)->value('department_id'), 'the booking keeps its own department');
        $this->assertSame(0, AuditLog::query()->where('action', 'user.department.change')->count());
    }

    public function test_an_inactive_owner_takes_no_department_and_is_not_sent_again(): void
    {
        $owner = $this->owner(['is_deleted' => true]);

        $this->putBookingFile([$this->transportationBooking(1209, ['status_id' => 6])]);
        $this->import();

        $owner->refresh();

        $this->assertNull($owner->department_id);
        $this->assertTrue($owner->is_exported_role, 'nothing changed, the 9999 row is not sent again');
        $this->assertSame((int) $owner->id, (int) Booking::where('serial_number', 1209)->value('user_id'), 'the booking is still theirs');
        $this->assertSame(0, AuditLog::query()->where('action', 'user.department.change')->count());
    }

    public function test_an_owner_the_web_did_not_know_is_created_in_the_department(): void
    {
        $this->putBookingFile([$this->transportationBooking(1203)]);
        $this->import();

        $this->assertSame(DepartmentEnum::STRIKE_AND_FIRE->value, (int) User::where('personal_id', self::OWNER)->value('department_id'));
    }

    public function test_a_booking_without_a_department_fills_nothing(): void
    {
        $owner = $this->owner();

        $this->putBookingFile([
            // A booking type that has no such select.
            $this->foodBooking(1204),
            // A רמ"ד תו"ב of a department the two systems do not share by id: no option, the name as the value, no department.
            $this->bookingRecord(1205, 10, [$this->node(106, null, 5, 'שיר ביטר מזרחי')], ['department_id' => null]),
        ]);
        $this->import();

        $this->assertNull($owner->fresh()->department_id);
        $this->assertNull(Booking::where('serial_number', 1205)->value('department_id'));
        $this->assertSame([[106, null, 'שיר ביטר מזרחי']], $this->valueRows(1205), 'saved as the plain value of the field');
    }

    public function test_a_department_that_is_not_an_active_one_of_the_owners_unit_is_not_given(): void
    {
        // A person of another unit.
        $owner = $this->owner(['unit_id' => 2]);

        $this->putBookingFile([$this->transportationBooking(1206)]);
        $this->import();

        $this->assertNull($owner->fresh()->department_id);

        // The department was switched off meanwhile.
        $owner->forceFill(['unit_id' => 1])->save();
        Department::query()->whereKey(DepartmentEnum::STRIKE_AND_FIRE->value)->toBase()->update(['is_active' => false]);

        $this->putBookingFile([$this->transportationBooking(1207)]);
        $this->import();

        $this->assertNull($owner->fresh()->department_id);

        // Or marked as deleted while still switched on.
        Department::query()->whereKey(DepartmentEnum::STRIKE_AND_FIRE->value)->toBase()->update(['is_active' => true, 'is_deleted' => true]);

        $this->putBookingFile([$this->transportationBooking(1215)]);
        $this->import();

        $this->assertNull($owner->fresh()->department_id);
        $this->assertSame(0, AuditLog::query()->where('action', 'user.department.change')->count());
    }

    public function test_a_control_officer_is_never_moved_by_a_booking(): void
    {
        // Cannot happen through the screens (a רמ"ד תו"ב always has a department) - so a booking must not decide it either.
        $officer = $this->createPerson('1000077', RoleEnum::TRANSPORTATION_CONTROL_OFFICER, ['personal_id' => self::OWNER]);

        $this->assertNull($officer->department_id);

        $this->putBookingFile([$this->transportationBooking(1208)]);
        $this->import();

        $this->assertNull($officer->fresh()->department_id);
    }

    public function test_a_super_admin_without_a_department_is_moved_like_anybody_else(): void
    {
        // The mobile app moves whoever is not a רמ"ד תו"ב, whatever else they hold - so the two sides stay the same.
        $superAdmin = $this->createPerson('1000079', RoleEnum::SUPER_ADMIN, ['personal_id' => self::OWNER]);

        $this->assertNull($superAdmin->department_id);

        $this->putBookingFile([$this->transportationBooking(1216)]);
        $this->import();

        $this->assertSame(DepartmentEnum::STRIKE_AND_FIRE->value, (int) $superAdmin->fresh()->department_id);
    }

    public function test_reading_the_same_booking_again_changes_nothing(): void
    {
        $owner = $this->owner();

        $this->putBookingFile([$this->transportationBooking(1209)]);
        $this->import();

        // The daily snapshot sends the full record again.
        $this->putBookingFile([$this->transportationBooking(1209)]);
        $this->import();

        $this->assertSame(DepartmentEnum::STRIKE_AND_FIRE->value, (int) $owner->fresh()->department_id);
        $this->assertSame(1, AuditLog::query()->where('action', 'user.department.change')->count());
    }

    public function test_a_full_record_sent_again_fills_an_owner_who_still_has_no_department(): void
    {
        // Saved while the owner belonged to another unit: nothing was given.
        $owner = $this->owner(['unit_id' => 2]);

        $this->putBookingFile([$this->transportationBooking(1214)]);
        $this->import();

        $this->assertNull($owner->fresh()->department_id);

        // The person was moved to the unit of the department, and the booking arrives whole once more.
        $owner->forceFill(['unit_id' => 1])->save();

        $this->putBookingFile([$this->transportationBooking(1214)]);
        $this->import();

        $this->assertSame(DepartmentEnum::STRIKE_AND_FIRE->value, (int) $owner->fresh()->department_id);
        $this->assertSame(1, Booking::where('serial_number', 1214)->count(), 'the booking itself was not saved twice');
        $this->assertSame(1214, (int) AuditLog::query()->where('action', 'user.department.change')->sole()->booking_serial);
    }

    public function test_a_change_record_never_fills_a_department(): void
    {
        $owner = $this->owner(['department_id' => DepartmentEnum::LID->value]);

        $this->putBookingFile([$this->transportationBooking(1210)]);
        $this->import();

        // The department was taken off on the users screen; a later status change of the old booking must not bring one back.
        User::query()->whereKey($owner->id)->toBase()->update(['department_id' => null]);

        $this->putBookingFile([$this->changeRecord(1210, 2, self::CREATED_AT + 600)]);
        $this->import();

        $this->assertSame(2, (int) Booking::where('serial_number', 1210)->value('status_id'), 'the change record was applied');
        $this->assertNull($owner->fresh()->department_id);
    }

    public function test_the_person_goes_out_in_the_next_users_file_with_the_department(): void
    {
        // Somebody the mobile app knows: a requester with a phone and the user permission on a mobile booking type.
        $owner = $this->createPerson('1000078', RoleEnum::USER, ['personal_id' => self::OWNER, 'phone' => '0501234567']);
        User::query()->whereKey($owner->id)->toBase()->update(['is_exported_role' => true]);

        $this->assertArrayNotHasKey(self::OWNER, array_column(app(UsersExportService::class)->payload(), null, 'personal_id'), 'nothing of this person is waiting before the booking arrives');

        $this->putBookingFile([$this->transportationBooking(1211)]);
        $this->import();

        $rows = array_column(app(UsersExportService::class)->payload(), null, 'personal_id');

        $this->assertArrayHasKey(self::OWNER, $rows);
        $this->assertSame(Department::findOrFail(DepartmentEnum::STRIKE_AND_FIRE->value)->applicationId(), $rows[self::OWNER]['department_id']);
        $this->assertSame(['personal_id', 'phone', 'unit_id', 'booking_type_roles', 'department_id', 'created_at', 'updated_at'], array_keys($rows[self::OWNER]), 'the keys of a users row are the ones they always were');
    }
}
