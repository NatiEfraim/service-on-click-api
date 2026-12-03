<?php

namespace Tests\Feature;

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
 * The org screen's full CRUD (2026-12-01): units and departments carry the future-export fields (name_en, code_name,
 * code_num - the numeric code defaults to the row id), a unit can be archived (never deleted), and the super admin
 * wires booking types to each unit - which is LIVE (the unit's people's catalog follows) - and to each department
 * within its unit's set (stored and shown; the catalog itself stays unit-scoped for now).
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
            ->postJson(self::SUPER . '/org/units', ['code' => $code, 'name' => $name])
            ->assertCreated()->json('data.id');
    }

    //----------------------------- The future-export fields ------------------------------------//

    public function test_a_unit_carries_the_future_export_fields_and_the_numeric_code_defaults_to_the_id(): void
    {
        $id = (int) $this->as(self::SUPER_ADMIN)
            ->postJson(self::SUPER . '/org/units', ['code' => 'K', 'name' => 'כנף בדיקה', 'name_en' => 'Test Wing'])
            ->assertCreated()
            ->assertJsonPath('data.name_en', 'Test Wing')
            ->json('data.id');

        $listing = collect($this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/org')->assertOk()->json('data'));
        $row = $listing->firstWhere('id', $id);

        $this->assertSame('K', $row['code_name'], 'the letter is the code name');
        $this->assertSame($id, $row['code_num'], 'unset, the numeric code is the id');
        $this->assertSame('Test Wing', $row['name_en']);
        $this->assertSame('כנף בדיקה', $row['display_name']);

        // An explicit code_num sticks; one another unit presents (its id default) is refused.
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/units/{$id}", ['code' => 'K', 'name' => 'כנף בדיקה', 'code_num' => 901])
            ->assertOk()->assertJsonPath('data.code_num', 901);
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/units/{$id}", ['code' => 'K', 'name' => 'כנף בדיקה', 'code_num' => 1])
            ->assertUnprocessable();
    }

    public function test_a_department_carries_the_future_export_fields(): void
    {
        $id = (int) $this->as(self::SUPER_ADMIN)
            ->postJson(self::SUPER . '/org/units/1/departments', ['name' => 'לוגיסטיקה', 'name_en' => 'Logistics', 'code_name' => 'LOG', 'code_num' => 801])
            ->assertCreated()
            ->assertJsonPath('data.name_en', 'Logistics')
            ->assertJsonPath('data.code_name', 'LOG')
            ->assertJsonPath('data.code_num', 801)
            ->json('data.id');

        // A bad code name and a taken numeric code are refused with the Hebrew reason.
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units/1/departments', ['name' => 'חינוך', 'code_name' => 'קוד בעברית'])
            ->assertUnprocessable();
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units/1/departments', ['name' => 'חינוך', 'code_num' => 801])
            ->assertUnprocessable();

        // The shared six take the metadata too - only their display name and state are locked.
        $shared = collect($this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/org/units/1/departments')->json('data'))->firstWhere('is_shared', true);
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/departments/' . $shared['id'], ['name_en' => 'Borders'])
            ->assertOk()->assertJsonPath('data.name_en', 'Borders');
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/departments/' . $shared['id'], ['name' => 'שם אחר'])
            ->assertUnprocessable();

        $this->assertNotNull($id);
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
        $newId = (int) $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units/3/departments', ['name' => 'מחלקה חדשה'])
            ->assertCreated()->json('data.id');
        $this->assertSame(1, DepartmentHasBookingType::query()->where('department_id', $newId)->where('booking_type_id', $openTypeId)->count());
    }

    //----------------------------- Wiring booking types to a department ------------------------------------//

    public function test_a_department_is_wired_within_its_units_set_and_loses_what_the_unit_loses(): void
    {
        $foodTypeId = (int) BookingTypeEnum::IN_UNIT_FOOD_BOOKING->getBookingTypeId();
        $barberTypeId = (int) BookingTypeEnum::BARBER_BOOKING->getBookingTypeId();

        $departmentId = (int) $this->as(self::SUPER_ADMIN)
            ->postJson(self::SUPER . '/org/units/1/departments', ['name' => 'לוגיסטיקה'])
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
