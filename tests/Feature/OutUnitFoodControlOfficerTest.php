<?php

namespace Tests\Feature;

use App\Enums\DepartmentEnum;
use App\Enums\RoleEnum;
use App\Models\ApplicationLog;
use App\Models\Booking;
use App\Models\Department;
use App\Models\FormField;
use App\Models\OptionField;
use App\Models\User;
use App\Services\UsersExportService;
use Illuminate\Testing\TestResponse;

/**
 * The OUT-unit food booking (type 10) runs the three-round flow of transportation (the mobile's 2026-11-25 switch
 * moved it from in-unit, which is back on the standard route): רמ"ד תו"ב (role 7, out_unit_food_control_officer_10)
 * answers first (17/18), the vice approver passes it on (15/16), the approver decides - without the supplier holds,
 * which stay transportation-only. And status 19 (ממתין לגורם חיצוני, types 3/4/8/10/11/13): every managing role may
 * park a booking there. On the two types with a רמ"ד תו"ב (8 and 10) it only waits: the booking stays at the stage that
 * sent it and no stage is skipped (2026-12-27). On the other four only the approver or the admin closes it (3/4).
 */
class OutUnitFoodControlOfficerTest extends HatchTestCase
{
    private const SERIAL = 6801;
    private const LIST = '/api/bookings-approver-management/bookings';

    private const OFFICER = '1000009';

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    /** A booking as the mobile app left it (type 10 unless told otherwise). */
    private function booking(int $statusId = 1, int $bookingTypeId = 10, array $attributes = []): Booking
    {
        return Booking::create($attributes + [
            'serial_number' => self::SERIAL,
            'unit_id' => 1,
            'booking_type_id' => $bookingTypeId,
            'user_id' => User::where('personal_number', self::PLAIN_USER)->value('id'),
            'status_id' => $statusId,
            'ext_status_id' => $statusId,
            'status_source' => 'external',
            'status_changed_at' => now(),
            'version' => 1,
        ]);
    }

    /** The control officer of the out-unit food type (role 7), in a department when one is given. */
    private function controlOfficer(?DepartmentEnum $department = null): string
    {
        // With a phone: the users file carries one, and UsersExportService leaves out a person who has none.
        $officer = User::factory()->create(['personal_number' => self::OFFICER, 'unit_id' => 1, 'personal_id' => '300000221', 'phone' => '0501234567', 'department_id' => $department?->value]);
        $officer->assignRole(RoleEnum::OUT_UNIT_FOOD_CONTROL_OFFICER->value);
        $officer->givePermissionTo('out_unit_food_control_officer_10');

        return self::OFFICER;
    }

    private function move(string $person, int $statusId, int $version, ?string $comment = null, int $serial = self::SERIAL): TestResponse
    {
        return $this->as($person)->postJson("/api/bookings-approver-management/bookings/{$serial}/status", ['status_id' => $statusId, 'version' => $version] + ($comment === null ? [] : ['comment' => $comment]));
    }

    /** @return ?array<string, mixed> the booking's row in this person's list, or null when they do not see it */
    private function row(string $person, int $serial = self::SERIAL): ?array
    {
        return $this->as($person)->getJson(self::LIST . '?ids=' . $serial)->assertOk()->json('data.0');
    }

    /** @return ?array<int, int> the status ids of this person's buttons on the booking */
    private function buttons(string $person, int $serial = self::SERIAL): ?array
    {
        $row = $this->row($person, $serial);

        return $row === null ? null : array_map('intval', array_column($row['actions'], 'status_id'));
    }

    //----------------------------- The three-round route of type 10 ------------------------//

    public function test_the_out_unit_food_route_starts_at_the_control_officer(): void
    {
        $booking = $this->booking();
        $officer = $this->controlOfficer();

        // Received: the control officer's turn - answer (17/18) or park for an external party (19). No supplier holds here.
        $row = $this->row($officer);
        $this->assertSame('control_officer', $row['stage']);
        $this->assertSame([17, 18, 19], $this->buttons($officer));

        // The other roles around the officer's turn: the vice approver, the approver and the admin may decide already.
        $this->assertSame([3, 4, 19], $this->buttons(self::VICE_APPROVER));
        $this->assertSame([3, 4, 19], $this->buttons(self::APPROVER));
        $this->assertSame([17, 18, 19, 3, 4], $this->buttons(self::ADMIN));

        // The officer answers; from then on the booking is at the station of the decision, as on transportation.
        $this->move($officer, 17, 1)->assertOk()->assertJsonPath('data.status_id', 17)->assertJsonPath('data.sync_state', 'pending');
        $this->assertNull($this->row($officer), 'the control officer is done with it');

        foreach ([self::VICE_APPROVER, self::APPROVER, self::ADMIN] as $person) {
            $this->assertSame('approver', $this->row($person)['stage'], $person);
            $this->assertSame([3, 4, 19], $this->buttons($person), $person);
        }

        // The vice approver's answer is final.
        $this->move(self::VICE_APPROVER, 3, 2)->assertOk();
        $this->assertSame([5, 7], $this->buttons(self::APPROVER), 'after the final approval only the closing moves are left');
        $this->assertSame([5, 7], $this->buttons(self::VICE_APPROVER));

        $this->assertSame([17, 3], ApplicationLog::where('booking_id', $booking->id)->orderBy('id')->pluck('status_id')->map(fn ($id): int => (int) $id)->all());
    }

    public function test_the_car_booking_route_has_one_station_and_no_external_wait(): void
    {
        $this->booking(1, 1);

        // Type 1 has no control officer and no status 19: the decision of the vice approver or the approver, nothing else.
        $this->assertSame('approver', $this->row(self::VICE_APPROVER)['stage']);
        $this->assertNull($this->row(self::VICE_APPROVER)['parked_status_id'], 'not parked: the field is null on an ordinary booking');

        foreach ([self::VICE_APPROVER, self::APPROVER, self::ADMIN] as $person) {
            $this->assertSame([3, 4], $this->buttons($person), $person);
        }
    }

    //----------------------------- Status 19: ממתין לגורם חיצוני ------------------------//

    public function test_the_external_wait_keeps_the_booking_at_the_stage_that_sent_it(): void
    {
        $booking = $this->booking();
        $officer = $this->controlOfficer();

        // The control officer sends it to wait for an outside party: it is still their turn, with every button but 19 itself.
        $this->move($officer, 19, 1)->assertOk()->assertJsonPath('data.status_id', 19);

        $booking = $booking->fresh();
        $this->assertSame([19, 1], [(int) $booking->status_id, (int) $booking->parked_status_id]);
        $this->assertFalse($booking->is_status_exported, 'the next round of the r2b status file carries it');
        $this->assertSame(14, (int) ApplicationLog::where('booking_id', $booking->id)->latest('id')->value('action_type_id'), 'move_to_waiting_external_party');

        $row = $this->row($officer);
        $this->assertSame([19, 1, 'control_officer'], [$row['status_id'], $row['parked_status_id'], $row['stage']]);
        $this->assertSame([17, 18], $this->buttons($officer));
        $this->assertSame([3, 4], $this->buttons(self::VICE_APPROVER), 'may answer already, as before the wait');
        $this->assertSame([3, 4], $this->buttons(self::APPROVER));
        $this->assertSame([17, 18, 3, 4], $this->buttons(self::ADMIN));
        $this->assertTrue($this->mayEditValues($officer, self::SERIAL));
        $this->assertFalse($this->mayEditValues(self::APPROVER, self::SERIAL), 'not the approver\'s turn yet');
        $this->move($officer, 19, 2)->assertForbidden();

        // The officer answers: on to the decision, where the vice approver may send it to wait again - at their own station this time.
        $this->move($officer, 17, 2)->assertOk();
        $this->assertNull($booking->fresh()->parked_status_id, 'leaving the wait clears the park');
        $this->move(self::VICE_APPROVER, 19, 3)->assertOk();
        $this->assertSame(17, (int) $booking->fresh()->parked_status_id);

        foreach ([self::VICE_APPROVER, self::APPROVER, self::ADMIN] as $person) {
            $this->assertSame('approver', $this->row($person)['stage'], $person);
            $this->assertSame([3, 4], $this->buttons($person), $person);
            $this->assertTrue($this->mayEditValues($person, self::SERIAL), $person);
        }

        $this->assertNull($this->row($officer), 'the control officer has already answered');
        $this->move($officer, 17, 4)->assertNotFound();

        // The other one at the same station answers it.
        $this->move(self::APPROVER, 3, 4)->assertOk();
        $this->assertSame([3, null], [(int) $booking->fresh()->status_id, $booking->fresh()->parked_status_id]);
        $this->assertSame([19, 17, 19, 3], ApplicationLog::where('booking_id', $booking->id)->orderBy('id')->pluck('status_id')->map(fn ($id): int => (int) $id)->all());
    }

    public function test_a_wait_with_no_known_origin_stands_at_the_first_stage(): void
    {
        // A booking whose first file from the mobile app already carries 19: nobody has answered it yet as far as the web knows.
        $this->booking(19);
        $officer = $this->controlOfficer();

        $this->assertSame('control_officer', $this->row($officer)['stage']);
        $this->assertSame([17, 18], $this->buttons($officer));
        $this->assertSame([3, 4], $this->buttons(self::VICE_APPROVER));
        $this->assertSame([3, 4], $this->buttons(self::APPROVER));
    }

    public function test_transportation_keeps_its_stage_between_the_supplier_holds_and_the_external_wait(): void
    {
        // A transportation booking on a supplier hold, parked at the station of the decision.
        $booking = $this->booking(9, 8, ['parked_status_id' => 17]);

        $this->move(self::VICE_APPROVER, 19, 1)->assertOk();
        $this->assertSame([19, 17], [(int) $booking->fresh()->status_id, (int) $booking->fresh()->parked_status_id]);

        foreach ([self::VICE_APPROVER, self::APPROVER, self::ADMIN] as $person) {
            $this->assertSame([3, 4, 8, 9, 10], $this->buttons($person), "{$person}: still their turn, the holds included");
        }

        $this->move(self::VICE_APPROVER, 8, 2)->assertOk();
        $this->assertSame([8, 17], [(int) $booking->fresh()->status_id, (int) $booking->fresh()->parked_status_id], 'back to a hold: the same stage');
        $this->assertSame([3, 4, 9, 10, 19], $this->buttons(self::VICE_APPROVER));

        $this->move(self::VICE_APPROVER, 3, 3)->assertOk();
        $this->assertNull($booking->fresh()->parked_status_id);
    }

    public function test_the_types_without_a_control_officer_wait_at_the_station_of_the_decision_too(): void
    {
        foreach ([3, 4, 11, 13] as $index => $bookingTypeId) {
            $serial = self::SERIAL + 1 + $index;
            $booking = $this->booking(1, $bookingTypeId, ['serial_number' => $serial]);

            foreach ([self::VICE_APPROVER, self::APPROVER, self::ADMIN] as $person) {
                $this->assertSame([3, 4, 19], $this->buttons($person, $serial), "type {$bookingTypeId} {$person}");
            }

            $this->move(self::VICE_APPROVER, 19, 1, null, $serial)->assertOk();
            $this->assertSame([19, 1], [(int) $booking->fresh()->status_id, (int) $booking->fresh()->parked_status_id], "type {$bookingTypeId}");

            foreach ([self::VICE_APPROVER, self::APPROVER, self::ADMIN] as $person) {
                $this->assertSame('approver', $this->row($person, $serial)['stage'], "type {$bookingTypeId} {$person}");
                $this->assertSame([3, 4], $this->buttons($person, $serial), "type {$bookingTypeId} {$person}");
                $this->assertTrue($this->mayEditValues($person, $serial), "type {$bookingTypeId} {$person}");
            }

            $this->move(self::VICE_APPROVER, 4, 2, 'אין אפשרות לביצוע', $serial)->assertOk();
            $this->assertSame([4, null], [(int) $booking->fresh()->status_id, $booking->fresh()->parked_status_id], "type {$bookingTypeId}");
        }
    }

    public function test_the_lists_and_the_counts_find_the_waiting_booking_at_its_stage(): void
    {
        $this->booking(19, 10, ['parked_status_id' => 17]);
        $this->booking(19, 11, ['parked_status_id' => 1, 'serial_number' => self::SERIAL + 1]);

        $found = fn (string $query): array => $this->as(self::ADMIN)->getJson(self::LIST . '?ids=' . self::SERIAL . ',' . (self::SERIAL + 1) . '&' . $query)->assertOk()->json('data.*.serial_number');

        $both = [self::SERIAL, self::SERIAL + 1];
        $this->assertEqualsCanonicalizing($both, $found('stage=approver'), 'each at its station');
        $this->assertEqualsCanonicalizing($both, $found('stage=vice_approver'), 'a saved filter of the route before finds the same station');
        $this->assertEqualsCanonicalizing($both, $found('stage=external_party'), 'the wait itself can still be asked for');
        $this->assertEqualsCanonicalizing($both, $found('statuses=19'));
        $this->assertSame([], $found('stage=control_officer'));
        $this->assertSame([], $found('stage=supplier_files'));
        $this->assertContains(self::SERIAL, $this->as(self::VICE_APPROVER)->getJson(self::LIST . '?mine=1&per_page=100&types=10')->assertOk()->json('data.*.serial_number'), 'waits for the vice approver');
    }

    public function test_the_position_in_sql_is_the_position_of_the_model(): void
    {
        $serial = self::SERIAL + 100;

        foreach ([1, 3, 8, 10, 11] as $bookingTypeId) {
            foreach ([1, 17, 15, 8, 9, 10, 19, 3, 4] as $statusId) {
                foreach ([null, 1, 14, 15] as $parkedStatusId) {
                    $this->booking($statusId, $bookingTypeId, ['parked_status_id' => $parkedStatusId, 'serial_number' => $serial++]);
                }
            }
        }

        $bookings = Booking::query()->where('serial_number', '>=', self::SERIAL + 100)->select('*')->selectRaw(Booking::positionSql() . ' AS position_status_id')->get();
        $this->assertCount(180, $bookings);

        foreach ($bookings as $booking) {
            $this->assertSame($booking->positionStatus()->value, (int) $booking->position_status_id, "type {$booking->booking_type_id}, status {$booking->status_id}, parked " . ($booking->parked_status_id ?? 'null'));
        }
    }

    //----------------------------- The users file and the mirror fields ------------------------//

    public function test_the_users_file_carries_role_7_for_the_out_unit_food_control_officer(): void
    {
        $this->controlOfficer();

        $rows = app(UsersExportService::class)->payload();
        $row = collect($rows)->firstWhere('personal_id', '300000221');

        $this->assertNotNull($row, 'the officer waits for the next users file');
        $this->assertContains(['role_id' => RoleEnum::OUT_UNIT_FOOD_CONTROL_OFFICER->value, 'booking_type_ids' => [10]], $row['booking_type_roles']);
        $this->assertSame(7, RoleEnum::OUT_UNIT_FOOD_CONTROL_OFFICER->value, 'the id the mobile app resolves');
    }

    public function test_the_mobile_owned_handler_fields_sit_at_the_exact_mobile_ids(): void
    {
        $fields = FormField::query()->where('field_name', 'like', FormField::MOBILE_OWNED_PREFIX . '%')->orderBy('id')->get();

        // The b2r booking files carry these raw ids and the import resolves them BY ID, so they are pinned:
        // fields 106 (out-unit food, type 10 since the flow switch) and 107 (transportation, type 8), options 351-356 / 357-362 in mobile order,
        // and since 2026-12-31 fields 109-115 on the seven other camp types, which carry the names alone and have no options.
        $this->assertSame(
            [
                106 => 'vice_approver_handler_out_unit_food_booking',
                107 => 'vice_approver_handler_transportation_booking',
                109 => 'vice_approver_handler_car_booking',
                110 => 'vice_approver_handler_car_maintenance_booking',
                111 => 'vice_approver_handler_equipment_booking_male',
                112 => 'vice_approver_handler_equipment_booking_female',
                113 => 'vice_approver_handler_barber_booking',
                114 => 'vice_approver_handler_in_unit_food_booking',
                115 => 'vice_approver_handler_construction_booking',
            ],
            $fields->pluck('field_name', 'id')->all()
        );
        $this->assertSame(0, OptionField::whereBetween('form_field_id', [109, 115])->count());
        $this->assertSame(
            [106 => 10, 107 => 8, 109 => 1, 110 => 2, 111 => 3, 112 => 4, 113 => 5, 114 => 11, 115 => 13],
            $fields->pluck('booking_type_id', 'id')->map(fn ($id): int => (int) $id)->all()
        );

        foreach ($fields as $field) {
            $this->assertFalse((bool) $field->is_active, 'never offered on the web forms');
            $this->assertSame('בחירת רמ"ד תו"ב', $field->field_display_name);
        }

        // Six options per field since the 2026-11-25 flow switch ('ליד' joined the groups), laid as the fresh mobile seed lays them;
        // since 2026-11-26 each one carries its department's name and id (DepartmentEnum, shared with the mobile app).
        $this->assertSame(
            [
                351 => 'משקים ומטה', 352 => 'גבולות וחשיפה', 353 => 'תקיפה ואש', 354 => 'רובוטיקה ותמרון', 355 => 'אדר"ת', 356 => 'לי"ד',
                357 => 'משקים ומטה', 358 => 'גבולות וחשיפה', 359 => 'תקיפה ואש', 360 => 'רובוטיקה ותמרון', 361 => 'אדר"ת', 362 => 'לי"ד',
            ],
            OptionField::whereIn('form_field_id', [106, 107])->where('is_active', true)->orderBy('id')->pluck('name', 'id')->all(),
            'the incoming option_id resolves one-to-one'
        );
        $this->assertSame(
            [351 => 2, 352 => 1, 353 => 3, 354 => 4, 355 => 6, 356 => 5, 357 => 2, 358 => 1, 359 => 3, 360 => 4, 361 => 6, 362 => 5],
            OptionField::whereIn('form_field_id', [106, 107])->orderBy('id')->pluck('department_id', 'id')->map(fn ($id): int => (int) $id)->all(),
            'each option stands for its department'
        );
        $this->assertSame(
            [351 => 106, 352 => 106, 353 => 106, 354 => 106, 355 => 106, 356 => 106, 357 => 107, 358 => 107, 359 => 107, 360 => 107, 361 => 107, 362 => 107],
            OptionField::whereIn('form_field_id', [106, 107])->orderBy('id')->pluck('form_field_id', 'id')->map(fn ($id): int => (int) $id)->all(),
            'the 106/107 boundary moved again: 356 is ליד of field 106 now, the transport block starts at 357'
        );
    }

    //----------------------------- Departments ------------------------//

    public function test_the_shared_departments_are_pinned_under_unit_h(): void
    {
        foreach (DepartmentEnum::cases() as $department) {
            $this->assertDatabaseHas('departments', ['id' => $department->value, 'unit_id' => 1, 'name' => $department->displayName()]);
        }
    }

    public function test_a_control_officer_sees_and_answers_only_their_department(): void
    {
        $officer = $this->controlOfficer(DepartmentEnum::STRIKE_AND_FIRE);

        $this->booking(1, 10, ['serial_number' => 6811, 'department_id' => DepartmentEnum::STRIKE_AND_FIRE->value]);
        $this->booking(1, 10, ['serial_number' => 6812, 'department_id' => DepartmentEnum::LID->value]);
        $this->booking(1, 10, ['serial_number' => 6813]);

        // Their own department and the older bookings without one: seen, with the answer buttons.
        $this->assertSame([17, 18, 19], $this->buttons($officer, 6811));
        $this->assertSame([17, 18, 19], $this->buttons($officer, 6813));
        $this->assertSame(DepartmentEnum::STRIKE_AND_FIRE->value, $this->row($officer, 6811)['department_id']);
        $this->assertSame('תקיפה ואש', $this->row($officer, 6811)['department_label']);


        // Another department's booking: not in the list, and no move goes through.
        $this->assertNull($this->row($officer, 6812));
        $this->assertContains($this->move($officer, 17, 1, null, 6812)->status(), [403, 404]);

        // The vice approver and the approver are not scoped: they see every department.
        $this->assertSame([3, 4, 19], $this->buttons(self::VICE_APPROVER, 6812));
        $this->assertSame([3, 4, 19], $this->buttons(self::APPROVER, 6812));

        $this->move($officer, 17, 1, null, 6811)->assertOk();
    }

    public function test_the_list_and_the_page_show_the_requesters_personal_number(): void
    {
        // A requester known by the ID number the booking came with, and nothing else: no name.
        $owner = User::factory()->create(['personal_number' => '8123456', 'personal_id' => '300000999', 'full_name' => null, 'unit_id' => 1]);
        $this->booking(1, 10, ['serial_number' => 6815, 'user_id' => $owner->id]);

        $row = $this->row(self::VICE_APPROVER, 6815);
        $this->assertSame(['300000999', '8123456'], [$row['owner_personal_id'], $row['owner_personal_number']]);

        $page = $this->as(self::VICE_APPROVER)->getJson(self::LIST . '/6815')->assertOk()->json('data');
        $this->assertSame('8123456', $page['owner_personal_number']);
        $this->assertSame('8123456', $page['booking_owner']['personal_number']);
    }

    public function test_the_list_shows_a_renamed_department_by_its_new_name(): void
    {
        Department::whereKey(DepartmentEnum::STRIKE_AND_FIRE->value)->firstOrFail()->update(['name' => 'אש ותמרון']);
        $this->booking(1, 10, ['serial_number' => 6814, 'department_id' => DepartmentEnum::STRIKE_AND_FIRE->value]);

        $this->assertSame('אש ותמרון', $this->row(self::VICE_APPROVER, 6814)['department_label']);
    }

    public function test_the_users_file_carries_the_shared_department(): void
    {
        $this->controlOfficer(DepartmentEnum::ADERET);

        $row = collect(app(UsersExportService::class)->payload())->firstWhere('personal_id', '300000221');

        $this->assertSame(DepartmentEnum::ADERET->value, $row['department_id']);
    }
}
