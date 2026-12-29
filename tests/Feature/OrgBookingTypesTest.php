<?php

namespace Tests\Feature;

use App\Domain\Org\OrgRules;
use App\Domain\Workflow\Routes\ClearanceGrantFields;
use App\Enums\BookingTypeEnum;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\DepartmentHasBookingType;
use App\Models\FormField;
use App\Models\OptionField;
use App\Models\Unit;
use App\Models\UnitHasBookingType;
use App\Models\User;

/**
 * The org screen's full CRUD (2026-12-01): units and departments carry an English name and the two fields the mobile
 * application knows them by (application_id - the row id by default - and application_name; until 2026-12-10 these
 * were code_num and code_name), a unit can be archived (never deleted), and the super admin wires booking types to
 * each unit - which is LIVE (the unit's people's catalog follows) - and to each department within its unit's set
 * (stored and shown; the catalog itself stays unit-scoped for now).
 */
class OrgBookingTypesTest extends ManagementTestCase
{
    private const SUPER = '/api/bookings-super-admin-management';

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    /** A fresh empty unit to play with. */
    private function makeUnit(string $code = 'K', string $name = 'כנף בדיקה'): int
    {
        return (int) $this->as(self::SUPER_ADMIN)
            ->postJson(self::SUPER . '/org/units', ['code' => $code, 'vatican_id' => $this->vaticanUnit($name)])
            ->assertCreated()->json('data.id');
    }

    //----------------------------- What the application knows a unit and a department by ------------------------------------//

    public function test_a_unit_is_known_to_the_application_by_its_id_and_by_its_letter_alone(): void
    {
        $id = (int) $this->as(self::SUPER_ADMIN)
            ->postJson(self::SUPER . '/org/units', ['code' => 'K', 'vatican_id' => $this->vaticanUnit('כנף בדיקה'), 'name_en' => 'Test Wing'])
            ->assertCreated()
            ->assertJsonPath('data.name_en', 'Test Wing')
            ->assertJsonPath('data.application_name', 'K')
            ->json('data.id');

        $this->assertDatabaseHas('units', ['id' => $id, 'application_id' => $id, 'application_name' => 'K']);

        $listing = collect($this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/org')->assertOk()->json('data'));
        $row = $listing->firstWhere('id', $id);

        $this->assertSame('K', $row['code'], 'the letter stays this system\'s own code of the unit');
        $this->assertSame('K', $row['application_name'], 'the application name is the letter');
        $this->assertSame($id, $row['application_id'], 'unset, the application id is the row id');
        $this->assertSame('Test Wing', $row['name_en']);
        $this->assertSame('כנף בדיקה', $row['display_name']);
        $this->assertArrayNotHasKey('code_num', $row);
        $this->assertArrayNotHasKey('code_name', $row);

        // An explicit application id sticks, and a save that does not send it leaves it alone...
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/units/{$id}", ['code' => 'K', 'name' => 'כנף בדיקה', 'application_id' => 901])
            ->assertOk()->assertJsonPath('data.application_id', 901);
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/units/{$id}", ['code' => 'K', 'name' => 'כנף אחרת'])
            ->assertOk()->assertJsonPath('data.application_id', 901)->assertJsonPath('data.application_name', 'K');

        // ...the application name is the letter: up to 4 capital English letters, typed in any case, and it follows the letter...
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/units/{$id}", ['code' => 'kwnf', 'name' => 'כנף אחרת'])
            ->assertOk()->assertJsonPath('data.code', 'KWNF')->assertJsonPath('data.application_name', 'KWNF');
        $this->assertDatabaseHas('units', ['id' => $id, 'name' => 'KWNF', 'application_name' => 'KWNF']);

        foreach (['ABCDE', 'K1', 'K-N', 'כנף', ''] as $code) {
            $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/units/{$id}", ['code' => $code, 'name' => 'כנף אחרת'])
                ->assertUnprocessable()->assertJsonPath('message', OrgRules::UNIT_CODE_ERROR);
        }

        // ...so a name of its own is refused, and so is a letter or a number another unit answers to (H answers to 1 and to "H")...
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/units/{$id}", ['code' => 'KWNF', 'name' => 'כנף אחרת', 'application_name' => 'כנף K-1'])
            ->assertUnprocessable();
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units', ['code' => 'Q', 'vatican_id' => $this->vaticanUnit('כנף שנייה'), 'application_name' => 'כנף'])
            ->assertUnprocessable();
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/units/{$id}", ['code' => 'h', 'name' => 'כנף אחרת'])
            ->assertUnprocessable();
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/units/{$id}", ['code' => 'KWNF', 'name' => 'כנף אחרת', 'application_id' => 1])
            ->assertUnprocessable();
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/units/{$id}", ['code' => 'KWNF', 'name' => 'כנף אחרת', 'application_id' => 0])
            ->assertUnprocessable();

        // ...and an application id sent empty goes back to the row id.
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/units/{$id}", ['code' => 'KWNF', 'name' => 'כנף אחרת', 'application_id' => ''])
            ->assertOk()->assertJsonPath('data.application_id', $id)->assertJsonPath('data.application_name', 'KWNF');

        $this->assertDatabaseHas('units', ['id' => $id, 'application_id' => $id, 'name' => 'KWNF', 'application_name' => 'KWNF']);
    }

    /** 2026-12-28: the name in the application is required - for a new department, and for an old one that has none as soon as it is edited. */
    public function test_a_department_is_known_to_the_application_by_its_id_and_by_the_name_it_must_have_there(): void
    {
        foreach ([[], ['application_name' => ''], ['application_name' => '  '], ['application_name' => null]] as $noName) {
            $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units/1/departments', ['name' => 'רכש'] + $noName)
                ->assertUnprocessable()->assertJsonPath('message', OrgRules::APPLICATION_NAME_REQUIRED);
        }

        $this->assertDatabaseMissing('departments', ['name' => 'רכש']);

        $plain = (int) $this->as(self::SUPER_ADMIN)
            ->postJson(self::SUPER . '/org/units/1/departments', ['name' => 'רכש', 'application_name' => 'רכש'])
            ->assertCreated()
            ->assertJsonPath('data.application_name', 'רכש')
            ->json('data.id');

        $this->assertDatabaseHas('departments', ['id' => $plain, 'application_id' => $plain, 'application_name' => 'רכש']);

        $id = (int) $this->as(self::SUPER_ADMIN)
            ->postJson(self::SUPER . '/org/units/1/departments', ['name' => 'לוגיסטיקה', 'name_en' => 'Logistics', 'application_name' => 'לוגיסטיקה LOG', 'application_id' => 801])
            ->assertCreated()
            ->assertJsonPath('data.name_en', 'Logistics')
            ->assertJsonPath('data.application_name', 'לוגיסטיקה LOG')
            ->assertJsonPath('data.application_id', 801)
            ->json('data.id');

        $row = collect($this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/org/units/1/departments')->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertSame([801, 'לוגיסטיקה LOG'], [$row['application_id'], $row['application_name']]);
        $this->assertArrayNotHasKey('code_num', $row);
        $this->assertArrayNotHasKey('code_name', $row);

        // A name with a character outside the list, one longer than 40, a taken id, and a name a department of the
        // same unit already answers to are refused with the Hebrew reason.
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units/1/departments', ['name' => 'חינוך', 'application_name' => 'שם*אסור'])
            ->assertUnprocessable();
        // A vowel point is outside the list too: the mobile side checks the file against the same characters.
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units/1/departments', ['name' => 'חינוך', 'application_name' => 'חִינוּךְ'])
            ->assertUnprocessable();
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units/1/departments', ['name' => 'חינוך', 'application_name' => str_repeat('a', 41)])
            ->assertUnprocessable();
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units/1/departments', ['name' => 'חינוך', 'application_name' => 'חינוך', 'application_id' => 801])
            ->assertUnprocessable();
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units/1/departments', ['name' => 'חינוך', 'application_name' => 'חינוך', 'application_id' => $plain])
            ->assertUnprocessable();
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units/1/departments', ['name' => 'חינוך', 'application_name' => 'לוגיסטיקה log'])
            ->assertUnprocessable();

        // The same application name in ANOTHER unit is fine - the application keeps departments per unit.
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units/3/departments', ['name' => 'לוגיסטיקה', 'application_name' => 'לוגיסטיקה LOG'])
            ->assertCreated();

        // Sent empty, the id goes back to the row id; the name is never cleared.
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/departments/{$id}", ['application_id' => ''])
            ->assertOk()
            ->assertJsonPath('data.application_id', $id)
            ->assertJsonPath('data.application_name', 'לוגיסטיקה LOG');
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/departments/{$id}", ['name' => 'לוגיסטיקה', 'application_name' => ''])
            ->assertUnprocessable()->assertJsonPath('message', OrgRules::APPLICATION_NAME_REQUIRED);

        // A department from before the rule, with no name there: switched off and on as always, but edited only together with a name.
        $old = (int) Department::create(['unit_id' => 1, 'name' => 'מחלקה ותיקה', 'is_active' => true])->id;
        $this->as(self::SUPER_ADMIN)->deleteJson(self::SUPER . "/org/departments/{$old}")->assertOk()->assertJsonPath('data.is_active', false);
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/departments/{$old}", ['is_active' => true])->assertOk()->assertJsonPath('data.application_name', null);
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/departments/{$old}", ['name' => 'מחלקה ותיקה מאוד'])
            ->assertUnprocessable()->assertJsonPath('message', OrgRules::APPLICATION_NAME_REQUIRED);
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/departments/{$old}", ['name' => 'מחלקה ותיקה מאוד', 'application_name' => 'ותיקה'])
            ->assertOk()->assertJsonPath('data.application_name', 'ותיקה');

        // The shared six take these fields too, and a new name - only their state is locked.
        $shared = collect($this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/org/units/1/departments')->json('data'))->firstWhere('is_shared', true);
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/departments/' . $shared['id'], ['name_en' => 'Borders', 'application_name' => 'גבולות'])
            ->assertOk()->assertJsonPath('data.name_en', 'Borders')->assertJsonPath('data.application_name', 'גבולות');
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/departments/' . $shared['id'], ['name' => 'שם אחר'])
            ->assertOk()->assertJsonPath('data.name', 'שם אחר');
    }

    public function test_a_department_name_takes_only_the_characters_the_org_file_may_carry(): void
    {
        $department = self::SUPER . '/org/departments/' . Department::where('unit_id', 1)->orderBy('id')->value('id');

        // Every sign of the schema's list goes in.
        foreach (['לוגיסטיקה / רכש', 'אגף א\'-ב', 'צוות "אלפא" 2.0', 'LOG_1', 'מטה (צפון)', 'א: ב! @#$%'] as $name) {
            $this->as(self::SUPER_ADMIN)->putJson($department, ['name' => $name, 'application_name' => $name])
                ->assertOk()->assertJsonPath('data.name', $name)->assertJsonPath('data.application_name', $name);
        }

        // ׳ and ״ are saved as ' and ", in both names...
        $this->as(self::SUPER_ADMIN)->putJson($department, ['name' => 'לי״ד ג׳', 'application_name' => 'לי״ד ג׳'])
            ->assertOk()->assertJsonPath('data.name', 'לי"ד ג\'')->assertJsonPath('data.application_name', 'לי"ד ג\'');

        // ...so a sibling's name spelled with them is still the sibling's name.
        $this->as(self::SUPER_ADMIN)->putJson($department, ['name' => 'אדר״ת'])->assertUnprocessable();

        // Anything else is refused, and nothing is written.
        foreach (['רכש, לוגיסטיקה', 'רכש & לוגיסטיקה', 'רכש*', 'רכש?', 'חִינוּךְ', 'בית־ספר', "רכש\tמטה", 'א', str_repeat('א', 41)] as $name) {
            $this->as(self::SUPER_ADMIN)->putJson($department, ['name' => $name])->assertUnprocessable();
        }

        $this->assertDatabaseHas('departments', ['id' => (int) basename($department), 'name' => 'לי"ד ג\'', 'application_name' => 'לי"ד ג\'']);
    }

    public function test_a_new_row_whose_id_another_row_already_answers_to_takes_the_first_free_number(): void
    {
        // The super admin gave an existing department the number a LATER department is then born with (id 500).
        $existing = Department::query()->where('unit_id', 3)->firstOrFail();
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/departments/{$existing->id}", ['application_id' => 500, 'application_name' => 'שם לאפליקציה'])->assertOk();

        $born = new Department(['unit_id' => 1, 'name' => 'מחלקה חדשה', 'is_active' => true]);
        $born->id = 500;
        $born->save();

        $this->assertSame(501, (int) $born->application_id, 'its own id is taken, so it answers to the first number above everything in use');
        $this->assertSame(501, (int) Department::find(500)->application_id);
        $this->assertSame(Department::query()->count(), Department::query()->distinct()->count('application_id'), 'no two departments share a number');

        // The same rule for a unit.
        Unit::query()->whereKey(4)->update(['application_id' => 700]);

        $unit = new Unit(['name' => 'Z']);
        $unit->id = 700;
        $unit->save();

        $this->assertSame(701, (int) $unit->application_id);
        $this->assertSame('Z', $unit->application_name, 'and a new unit is named by its letter');

        // And it holds in a row: the next unit is born with id 701, the very number the last one just took.
        $next = Unit::query()->create(['name' => 'Y']);

        $this->assertSame(701, (int) $next->id);
        $this->assertSame(702, (int) $next->fresh()->application_id);
        $this->assertSame(Unit::query()->count(), Unit::query()->distinct()->count('application_id'), 'no two units share a number');
    }

    public function test_changing_an_application_id_sends_the_people_of_that_unit_or_department_in_the_next_users_file(): void
    {
        $inUnit = User::factory()->create(['unit_id' => 2]);
        $inDepartment = User::factory()->create(['unit_id' => 3, 'department_id' => Department::query()->where('unit_id', 3)->value('id')]);
        $elsewhere = User::factory()->create(['unit_id' => 4]);

        User::query()->toBase()->update(['is_exported_role' => true]);

        // A change that is not the application id sends nobody.
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/units/2', ['code' => 'N', 'name' => 'נשר', 'name_en' => 'North'])->assertOk();
        $this->assertTrue((bool) $inUnit->fresh()->is_exported_role);

        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/units/2', ['code' => 'N', 'name' => 'נשר', 'application_id' => 22])->assertOk();
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/departments/' . $inDepartment->department_id, ['application_id' => 33, 'application_name' => 'שם לאפליקציה'])->assertOk();

        $this->assertFalse((bool) $inUnit->fresh()->is_exported_role, 'their unit_id in the users file is a new number');
        $this->assertFalse((bool) $inDepartment->fresh()->is_exported_role, 'their department_id in the users file is a new number');
        $this->assertTrue((bool) $elsewhere->fresh()->is_exported_role, 'nobody else waits');
    }

    //----------------------------- Deleting a unit ------------------------------------//

    public function test_a_unit_is_archived_only_when_empty_and_the_camp_hq_never(): void
    {
        // מפקדת המחנה is the system's base: refused outright.
        $this->as(self::SUPER_ADMIN)->deleteJson(self::SUPER . '/org/units/1')->assertUnprocessable();

        $id = $this->makeUnit();

        // People in it hold the deletion.
        $person = User::factory()->create(['unit_id' => $id]);
        $this->as(self::SUPER_ADMIN)->deleteJson(self::SUPER . "/org/units/{$id}")->assertStatus(409);
        $person->forceFill(['is_deleted' => true])->save();

        // An active department holds it too.
        $department = Department::create(['unit_id' => $id, 'name' => 'מחלקה', 'is_active' => true]);
        $this->as(self::SUPER_ADMIN)->deleteJson(self::SUPER . "/org/units/{$id}")->assertStatus(409);
        $department->forceFill(['is_active' => false])->save();

        $this->as(self::SUPER_ADMIN)->deleteJson(self::SUPER . "/org/units/{$id}")->assertOk()->assertJsonPath('data.is_deleted', true);

        // Archived, not deleted: the row stays, the listing no longer shows it.
        $this->assertDatabaseHas('units', ['id' => $id, 'is_deleted' => true]);
        $this->assertNull(collect($this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/org')->json('data'))->firstWhere('id', $id));

        // Only the super admin touches any of this.
        $this->as(self::ADMIN)->deleteJson(self::SUPER . "/org/units/{$id}")->assertForbidden();
    }

    //----------------------------- Wiring booking types to a unit ------------------------------------//

    public function test_the_unit_booking_types_are_listed_synced_audited_and_drive_the_requester_catalog(): void
    {
        $foodTypeId = (int) BookingTypeEnum::IN_UNIT_FOOD_BOOKING->getBookingTypeId();

        // The check-list: every type, marked; unit H was seeded with all of them.
        $rows = $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/org/units/1/booking-types')->assertOk()->json('data');
        $this->assertSame(['id', 'name', 'display_name', 'domain', 'assigned'], array_keys($rows[0]));
        $this->assertTrue(collect($rows)->firstWhere('id', $foodTypeId)['assigned']);
        $this->assertContains('ict', array_column($rows, 'domain'));

        // The plain user of unit H sees the food type in the portal before...
        $this->assertContains($foodTypeId, $this->catalogTypeIdsOf(self::PLAIN_USER));

        // ...the super admin takes it away from the unit...
        $keep = UnitHasBookingType::query()->where('unit_id', 1)->where('booking_type_id', '!=', $foodTypeId)
            ->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->values()->all();

        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/units/1/booking-types', ['booking_type_ids' => $keep])
            ->assertOk();

        // ...and the catalog follows at once.
        $this->assertNotContains($foodTypeId, $this->catalogTypeIdsOf(self::PLAIN_USER));
        $this->assertSame(1, AuditLog::query()->where('action', 'org.unit.booking_types')->count());

        // An id that names no booking type is refused whole.
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/units/1/booking-types', ['booking_type_ids' => [999999]])
            ->assertUnprocessable();

        // Admins never reach the wiring.
        $this->as(self::ADMIN)->putJson(self::SUPER . '/org/units/1/booking-types', ['booking_type_ids' => $keep])->assertForbidden();
    }

    public function test_a_units_wiring_reaches_its_departments_explicitly(): void
    {
        $openTypeId = (int) BookingTypeEnum::USER_OPEN_BOOKING->getBookingTypeId();
        $allTypes = \App\Models\BookingType::query()->count();

        // The seeder made every H department's wiring explicit: the dialog shows checked boxes, not an implied state.
        $aderet = Department::query()->where('unit_id', 1)->where('name', 'אדר"ת')->firstOrFail();
        $this->assertSame($allTypes, DepartmentHasBookingType::query()->where('department_id', $aderet->id)->count());

        $rows = $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . "/org/departments/{$aderet->id}/booking-types")->assertOk()->json('data');
        $this->assertTrue(collect($rows)->firstWhere('id', $openTypeId)['assigned']);

        // מקטנא"ר (unit 3) starts unwired; wiring it to one type reaches its three departments at once.
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/units/3/booking-types', ['booking_type_ids' => [$openTypeId]])
            ->assertOk()->assertJsonPath('data.added_to_departments', 3);

        $toam = Department::query()->where('unit_id', 3)->where('name', 'תוא"ם')->firstOrFail();
        $this->assertSame(1, DepartmentHasBookingType::query()->where('department_id', $toam->id)->where('booking_type_id', $openTypeId)->count());

        $rows = $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . "/org/departments/{$toam->id}/booking-types")->assertOk()->json('data');
        $this->assertTrue(collect($rows)->firstWhere('id', $openTypeId)['assigned'], 'the department dialog shows the inherited wiring');

        // A new department under the wired unit inherits it at birth.
        $newId = (int) $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units/3/departments', ['name' => 'מחלקה חדשה', 'application_name' => 'מחלקה חדשה'])
            ->assertCreated()->json('data.id');
        $this->assertSame(1, DepartmentHasBookingType::query()->where('department_id', $newId)->where('booking_type_id', $openTypeId)->count());
    }

    //----------------------------- Wiring booking types to a department ------------------------------------//

    public function test_a_department_is_wired_within_its_units_set_and_loses_what_the_unit_loses(): void
    {
        $foodTypeId = (int) BookingTypeEnum::IN_UNIT_FOOD_BOOKING->getBookingTypeId();
        $barberTypeId = (int) BookingTypeEnum::BARBER_BOOKING->getBookingTypeId();

        $departmentId = (int) $this->as(self::SUPER_ADMIN)
            ->postJson(self::SUPER . '/org/units/1/departments', ['name' => 'לוגיסטיקה', 'application_name' => 'לוגיסטיקה'])
            ->assertCreated()->json('data.id');

        // Wire two of the unit's types to it.
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/departments/{$departmentId}/booking-types", ['booking_type_ids' => [$foodTypeId, $barberTypeId]])
            ->assertOk()->assertJsonPath('data.booking_type_ids', [min($foodTypeId, $barberTypeId), max($foodTypeId, $barberTypeId)]);

        $rows = $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . "/org/departments/{$departmentId}/booking-types")->assertOk()->json('data');
        $this->assertTrue(collect($rows)->firstWhere('id', $foodTypeId)['assigned']);

        // The org listing carries the wiring on the department row.
        $unitRow = collect($this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/org')->json('data'))->firstWhere('id', 1);
        $departmentRow = collect($unitRow['departments'])->firstWhere('id', $departmentId);
        $this->assertEqualsCanonicalizing([$foodTypeId, $barberTypeId], $departmentRow['booking_type_ids']);
        $this->assertIsArray($unitRow['booking_type_ids']);

        // A type outside the unit's set is refused: first take it away from the unit...
        $keep = UnitHasBookingType::query()->where('unit_id', 1)->where('booking_type_id', '!=', $barberTypeId)
            ->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->values()->all();
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/units/1/booking-types', ['booking_type_ids' => $keep])->assertOk();

        // ...the department lost it with the unit (the cascade)...
        $this->assertSame(0, DepartmentHasBookingType::query()->where('department_id', $departmentId)->where('booking_type_id', $barberTypeId)->count());

        // ...and it cannot be wired back while the unit lacks it.
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/departments/{$departmentId}/booking-types", ['booking_type_ids' => [$barberTypeId]])
            ->assertUnprocessable();

        // An empty list clears the wiring.
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/departments/{$departmentId}/booking-types", ['booking_type_ids' => []])
            ->assertOk()->assertJsonPath('data.booking_type_ids', []);
    }

    //----------------------------- A new unit gets a form, not an empty page -------------------//

    /**
     * 2026-12-03: ביטחון מידע and תקשוב forms are per unit, and the seeders only write H. Wiring one of those types to
     * another unit copies H's form - fields, options and the codes the workflow compares - into the new unit's own ids.
     */
    public function test_wiring_a_web_only_type_to_a_new_unit_gives_it_its_own_copy_of_the_form(): void
    {
        $clearance = (int) BookingTypeEnum::CLEARANCE_GRANT_BOOKING->getBookingTypeId();
        $unitId = $this->makeUnit('Q', 'אט"ל');

        $this->assertSame(0, FormField::query()->where('unit_id', $unitId)->where('booking_type_id', $clearance)->count());

        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/units/{$unitId}/booking-types", ['booking_type_ids' => [$clearance]])->assertOk();

        $source = $this->formOf(1, $clearance);
        $copy = $this->formOf($unitId, $clearance);

        $this->assertSame(array_keys($source), array_keys($copy), 'the same fields, by name');
        $this->assertNotSame([], $copy);
        $this->assertSame([], array_intersect(
            array_column($source, 'id'),
            array_column($copy, 'id'),
        ), 'and ids of its own');

        // The ids stay inside the ביטחון מידע block, so nothing of the mobile contract is touched.
        foreach ($copy as $field) {
            $this->assertGreaterThanOrEqual(1001, $field['id']);
            $this->assertLessThanOrEqual(2999, $field['id']);
        }

        // The options come with their codes - the clearance ranking reads them.
        $levels = OptionField::query()
            ->where('form_field_id', $copy[ClearanceGrantFields::REQUESTED_LEVEL]['id'])
            ->orderBy('id')->pluck('code', 'name')->all();
        $this->assertSame(['שמור' => 'restricted', 'סודי' => 'secret', 'סודי ביותר' => 'top_secret', 'סודי ביותר קהילייה' => 'top_secret_community'], $levels);

        // Wiring it again changes nothing: the unit already has its form, and its commander's edits are safe.
        FormField::query()->where('unit_id', $unitId)->where('field_name', 'notes')->update(['field_display_name' => 'הערות היחידה']);
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/units/{$unitId}/booking-types", ['booking_type_ids' => [$clearance]])->assertOk();

        $this->assertSame(count($copy), FormField::query()->where('unit_id', $unitId)->where('booking_type_id', $clearance)->count());
        $this->assertSame('הערות היחידה', FormField::query()->where('unit_id', $unitId)->where('field_name', 'notes')->value('field_display_name'));
    }

    public function test_a_camp_type_is_never_copied_because_its_ids_belong_to_the_mobile_app(): void
    {
        $car = (int) BookingTypeEnum::CAR_BOOKING->getBookingTypeId();
        $unitId = $this->makeUnit('W', 'ז"י');

        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/units/{$unitId}/booking-types", ['booking_type_ids' => [$car]])->assertOk();

        $this->assertSame(0, FormField::query()->where('unit_id', $unitId)->where('booking_type_id', $car)->count());
    }

    /** The unit's fields of a type, keyed by field name. @return array<string, array{id: int}> */
    private function formOf(int $unitId, int $bookingTypeId): array
    {
        return FormField::query()
            ->where('unit_id', $unitId)
            ->where('booking_type_id', $bookingTypeId)
            ->orderBy('position')->orderBy('id')
            ->get()
            ->mapWithKeys(fn (FormField $field): array => [(string) $field->field_name => ['id' => (int) $field->id]])
            ->all();
    }

    /** @return array<int, int> the booking type ids this person's requester catalog offers */
    private function catalogTypeIdsOf(string $personalNumber): array
    {
        $catalog = $this->as($personalNumber)->getJson('/api/requester/catalog')->assertOk()->json('data');

        $topicIds = collect($catalog['topics'] ?? [])
            ->flatMap(fn (array $topic) => collect($topic['groups'] ?? [])->flatMap(fn (array $group) => array_column($group['booking_types'] ?? [], 'id')));

        return $topicIds->merge(array_column($catalog['domains'] ?? [], 'id'))->map(fn ($id): int => (int) $id)->values()->all();
    }
}
