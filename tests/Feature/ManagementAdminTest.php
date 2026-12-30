<?php

namespace Tests\Feature;

use App\Enums\UnitEnum;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\FormField;
use App\Models\Unit;
use App\Models\User;
use App\Services\AuditService;
use Database\Seeders\ProdSeeders\UnitSeeder;

/** Units and departments, the people in them, which fields may be corrected, the audit log, and what an admin may grant. */
class ManagementAdminTest extends ManagementTestCase
{
    private const SUPER = '/api/bookings-super-admin-management';
    private const ADMIN_BASE = '/api/bookings-admin-management';

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    //----------------------------- Org ---------------------------------------//

    public function test_the_super_admin_sees_the_units_and_adds_one_with_its_letter_and_name(): void
    {
        $units = $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/org')->assertOk()->json('data');
        $this->assertSame(['H', 'N', 'M', 'R'], array_column($units, 'code'));
        $this->assertSame('חט"ל', $units[0]['name'], 'the seeded display name (2026-12-01)');
        $this->assertSame('N', $units[1]['name'], 'a unit shows its letter until it is given a name');

        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units', ['code' => 'k', 'vatican_id' => $this->vaticanUnit('כנף צפון')])
            ->assertCreated()
            ->assertJsonPath('data.code', 'K')
            ->assertJsonPath('data.name', 'כנף צפון');

        $this->assertDatabaseHas('units', ['name' => 'K', 'internal_name' => 'כנף צפון']);
        $this->assertDatabaseHas('audit_log', ['action' => 'org.unit.create']);
    }

    /** 2026-12-28: three names - Vatican's, the letter the application shows, and the internal one, Vatican's unless the super admin gives another. */
    public function test_the_internal_name_is_vaticans_until_the_super_admin_gives_another(): void
    {
        $unit = fn (string $code): Unit => Unit::query()->where('name', $code)->sole();

        // Typed with the new unit, or left empty.
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units', ['code' => 'K', 'vatican_id' => $this->vaticanUnit('כנף צפון 12'), 'name' => ' הכנף שלנו '])
            ->assertCreated()->assertJsonPath('data.name', 'הכנף שלנו')->assertJsonPath('data.vatican_name', 'כנף צפון 12')->assertJsonPath('data.application_name', 'K');
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units', ['code' => 'J', 'vatican_id' => $this->vaticanUnit('כנף דרום 13'), 'name' => ''])
            ->assertCreated()->assertJsonPath('data.name', 'כנף דרום 13');

        // Another unit's internal name is refused, typed or Vatican's own.
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units', ['code' => 'Q', 'vatican_id' => $this->vaticanUnit('כנף מזרח 14'), 'name' => 'הכנף שלנו'])->assertUnprocessable();
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units', ['code' => 'Q', 'vatican_id' => $this->vaticanUnit('הכנף שלנו')])->assertUnprocessable();

        // Emptied later, it is Vatican's again; a save that does not send it at all is refused, so no name is lost by accident.
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/units/' . $unit('K')->id, ['code' => 'K', 'name' => ''])
            ->assertOk()->assertJsonPath('data.name', 'כנף צפון 12');
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/units/' . $unit('K')->id, ['code' => 'K'])->assertUnprocessable();
        $this->assertSame(['כנף צפון 12', 'כנף צפון 12'], [$unit('K')->internal_name, $unit('K')->vatican_name]);

        // A unit Vatican does not know has no name to fall back to - until the save that links it.
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/units/2', ['code' => 'N', 'name' => ''])->assertUnprocessable();
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/units/2', ['code' => 'N', 'name' => '', 'vatican_id' => $this->vaticanUnit('נשר 15 (מרחב)')])
            ->assertOk()->assertJsonPath('data.name', 'נשר 15 (מרחב)')->assertJsonPath('data.vatican_name', 'נשר 15 (מרחב)');
    }

    public function test_the_super_admin_changes_a_units_letter_and_the_unit_is_still_found_by_its_id(): void
    {
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/units/2', ['code' => 'N', 'name' => 'נשר'])
            ->assertOk()->assertJsonPath('data.name', 'נשר');

        // The letter is the super admin's to change too (2026-12-13): the application knows a unit by its application
        // id, and UnitEnum finds the four units by their pinned ids.
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/units/2', ['code' => 'z', 'name' => 'נשר'])
            ->assertOk()->assertJsonPath('data.code', 'Z')->assertJsonPath('data.name', 'נשר');

        $this->assertSame('Z', Unit::find(2)->name);
        $this->assertSame(2, UnitEnum::N->getUnitId());
        $this->assertDatabaseHas('audit_log', ['action' => 'org.unit.update', 'entity_id' => 2]);

        // A letter another unit answers to - a deleted unit's included - is refused, and so is one that is not 1-3 English letters.
        Unit::query()->create(['name' => 'Q', 'is_deleted' => true]);

        foreach (['H', 'Q', 'Z1', ''] as $taken) {
            $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/units/2', ['code' => $taken, 'name' => 'נשר'])->assertUnprocessable();
        }

        $this->assertSame('Z', Unit::find(2)->name);

        // The base unit too: it keeps its id, stays the base that cannot be deleted, and the deploy seeder leaves the new letter.
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/units/1', ['code' => 'B', 'name' => 'חט"ל'])->assertOk();
        $this->assertSame(1, UnitEnum::H->getUnitId());

        $this->seed(UnitSeeder::class);

        $this->assertSame(['B', 'Z', 'M', 'R'], Unit::query()->whereKey([1, 2, 3, 4])->orderBy('id')->pluck('name')->all(), 'the seeder never puts an old letter back');
        $this->as(self::SUPER_ADMIN)->deleteJson(self::SUPER . '/org/units/1')->assertUnprocessable();
    }

    public function test_a_unit_letter_and_its_vatican_unit_are_checked(): void
    {
        $wing = $this->vaticanUnit('כנף');
        $eagle = $this->vaticanUnit('נשר (מרחב) - צפון');
        $this->vaticanUnit('יחידה שנסגרה', 'gone', active: false);

        // The letter as before: taken, or not 1-3 English letters.
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units', ['code' => 'H', 'vatican_id' => $wing])->assertUnprocessable();
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units', ['code' => 'K1', 'vatican_id' => $wing])->assertUnprocessable();

        // A name alone makes no unit: it is picked from Vatican's list, an active one that exists.
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units', ['code' => 'K', 'name' => 'כנף'])->assertUnprocessable();
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units', ['code' => 'K', 'vatican_id' => 'no-such-unit'])->assertUnprocessable();
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units', ['code' => 'K', 'vatican_id' => 'gone'])->assertUnprocessable();

        // Vatican's name is taken as it is - parentheses and all - and the unit remembers where it came from.
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units', ['code' => 'K', 'vatican_id' => $eagle])
            ->assertCreated()->assertJsonPath('data.name', 'נשר (מרחב) - צפון');
        $this->assertDatabaseHas('units', ['name' => 'K', 'vatican_id' => $eagle]);

        // One unit of ours per Vatican unit.
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units', ['code' => 'J', 'vatican_id' => $eagle])->assertUnprocessable();

        $list = collect($this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/org/vatican-units')->assertOk()->json('data'));
        $this->assertSame(['כנף', 'נשר (מרחב) - צפון'], $list->pluck('name')->all(), 'only the active ones, by name');
        $this->assertTrue($list->firstWhere('vatican_id', $eagle)['used']);
        $this->assertFalse($list->firstWhere('vatican_id', $wing)['used']);
    }

    public function test_only_the_super_admin_manages_the_organisation(): void
    {
        $this->as(self::ADMIN)->getJson(self::SUPER . '/org')->assertForbidden();
        $this->as(self::ADMIN)->postJson(self::SUPER . '/org/units', ['code' => 'K', 'vatican_id' => $this->vaticanUnit('כנף')])->assertForbidden();
        $this->as(self::APPROVER)->putJson(self::SUPER . '/org/departments/1', ['name' => 'לוגיסטיקה'])->assertForbidden();
    }

    public function test_departments_are_added_renamed_and_switched_off_only_when_empty(): void
    {
        // Creation is open again (2026-12-01, the product's word). The English name and the name the application
        // shows ride along; the application id defaults to the new row's id.
        $id = $this->as(self::SUPER_ADMIN)
            ->postJson(self::SUPER . '/org/units/1/departments', ['name' => 'לוגיסטיקה', 'name_en' => 'Logistics', 'application_name' => 'LOG'])
            ->assertCreated()
            ->assertJsonPath('data.name_en', 'Logistics')
            ->assertJsonPath('data.application_name', 'LOG')
            ->json('data.id');

        $this->assertSame($id, (int) Department::find($id)->application_id);

        // The same name twice in one unit is refused.
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units/1/departments', ['name' => 'לוגיסטיקה'])->assertUnprocessable();
        Department::create(['unit_id' => 1, 'name' => 'חינוך', 'is_active' => true]);

        // A sibling's name is still refused on a rename; a free name is taken.
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/departments/{$id}", ['name' => 'חינוך'])->assertUnprocessable();
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/departments/{$id}", ['name' => 'הדרכה'])->assertOk()->assertJsonPath('data.name', 'הדרכה');

        // A person in it keeps it from being switched off.
        $this->as(self::SUPER_ADMIN)->putJson(self::ADMIN_BASE . '/users/' . User::where('personal_number', self::APPROVER)->value('uuid') . '/department', ['department_id' => $id])->assertOk();
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/departments/{$id}", ['is_active' => false])->assertStatus(409);

        $this->as(self::SUPER_ADMIN)->putJson(self::ADMIN_BASE . '/users/' . User::where('personal_number', self::APPROVER)->value('uuid') . '/department', ['department_id' => null])->assertOk();
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/departments/{$id}", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);

        // Unit H also holds the six shared רמ"ד תו"ב departments (SharedDepartmentSeeder): find this one by its id.
        $org = collect($this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/org')->json('data.0.departments'))->firstWhere('id', $id);
        $this->assertSame('הדרכה', $org['name']);
        $this->assertSame(0, $org['users']);
    }

    //----------------------------- People and departments --------------------//

    /** 2026-12-30: the camp commander picks the department of the people of their own unit, as the super admin does for everybody. */
    public function test_the_super_admin_and_the_camp_commander_put_a_person_in_a_department(): void
    {
        $department = Department::create(['unit_id' => 1, 'name' => 'לוגיסטיקה', 'is_active' => true]);
        $other = Department::create(['unit_id' => 2, 'name' => 'מחשוב', 'is_active' => true]);
        $uuid = User::where('personal_number', self::VICE_APPROVER)->value('uuid');

        foreach ([self::ADMIN, self::SUPER_ADMIN] as $person) {
            User::where('uuid', $uuid)->update(['department_id' => null, 'is_exported_role' => true]);

            $this->as($person)->putJson(self::ADMIN_BASE . "/users/{$uuid}/department", ['department_id' => $department->id])
                ->assertOk()->assertJsonPath('data.department_name', 'לוגיסטיקה');

            $saved = User::where('uuid', $uuid)->firstOrFail();
            $this->assertSame([$department->id, false], [$saved->department_id, (bool) $saved->is_exported_role], 'the new department goes out in the next users file');
            $this->assertDatabaseHas('audit_log', ['action' => 'user.department.change', 'result' => 'success', 'actor_id' => $person]);

            // A department of another unit is refused.
            $this->as($person)->putJson(self::ADMIN_BASE . "/users/{$uuid}/department", ['department_id' => $other->id])->assertUnprocessable();
        }

        // A person of another unit: only the super admin.

        $stranger = User::factory()->create(['personal_number' => '1000090', 'unit_id' => 2]);
        $this->as(self::ADMIN)->putJson(self::ADMIN_BASE . "/users/{$stranger->uuid}/department", ['department_id' => $other->id])->assertForbidden();
        $this->as(self::SUPER_ADMIN)->putJson(self::ADMIN_BASE . "/users/{$stranger->uuid}/department", ['department_id' => $other->id])->assertOk();

        // The approver cannot reach the route.
        $this->as(self::APPROVER)->putJson(self::ADMIN_BASE . "/users/{$uuid}/department", ['department_id' => null])->assertForbidden();
    }

    public function test_a_user_is_created_in_a_department_and_the_list_shows_unit_and_department(): void
    {
        $this->readyUnits(1);
        $department = Department::create(['unit_id' => 1, 'name' => 'לוגיסטיקה', 'is_active' => true]);

        // A new person is the super admin's to make (2026-12-22); the unit is the one picked in the dialog.
        $this->as(self::SUPER_ADMIN)->postJson('/api/users', [
            'personal_number' => '3000009', 'full_name' => 'משתמש חדש', 'phone' => '0501234567', 'unit_id' => 1, 'department_id' => $department->id,
        ])->assertCreated()->assertJsonPath('data.department_name', 'לוגיסטיקה')->assertJsonPath('data.unit_name', 'חט"ל');

        // A department of another unit is refused.
        $other = Department::create(['unit_id' => 2, 'name' => 'מחשוב', 'is_active' => true]);
        $this->as(self::SUPER_ADMIN)->postJson('/api/users', [
            'personal_number' => '3000010', 'full_name' => 'משתמש אחר', 'unit_id' => 1, 'department_id' => $other->id,
        ])->assertUnprocessable();

        $listed = $this->as(self::ADMIN)->getJson('/api/users/3000009')->assertOk()->json('data.0');
        $this->assertSame('לוגיסטיקה', $listed['department_name']);
        $this->assertDatabaseHas('audit_log', ['action' => 'user.create', 'entity_id' => '3000009']);
    }

    /** Vatican fills the new-user dialog with 054-3524993 as often as 0543524993: both are saved as plain digits. */
    public function test_a_new_user_takes_the_phone_in_the_spelling_vatican_returns_it(): void
    {
        $this->readyUnits(1);
        $accepted = [
            '3000020' => ['054-3524993', '0543524993'],
            '3000021' => ['0543524993', '0543524993'],
            '3000022' => ['03-7368839', '037368839'],
            '3000023' => ['037368839', '037368839'],
            '3000024' => ['+972-54-3524993', '0543524993'],
        ];

        foreach ($accepted as $personalNumber => [$sent, $stored]) {
            $this->as(self::SUPER_ADMIN)->postJson('/api/users', [
                'personal_number' => (string) $personalNumber, 'full_name' => 'משתמש חדש', 'phone' => $sent, 'unit_id' => 1,
            ])->assertCreated();

            $this->assertSame($stored, User::where('personal_number', (string) $personalNumber)->value('phone'), "sent {$sent}");
        }

        // A number that cannot be an Israeli one is still refused, with the field's message.
        $this->as(self::SUPER_ADMIN)->postJson('/api/users', [
            'personal_number' => '3000025', 'full_name' => 'משתמש פסול', 'phone' => '(754) 825-1913', 'unit_id' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors(['phone']);
    }

    //----------------------------- Editable fields ---------------------------//

    /**
     * 2026-12-02: the editable flag is seeded, never toggled through the API - the form structure is frozen
     * (see FormStructureTest). What the flag still does for an approver is covered by the booking-value tests.
     */
    public function test_the_editable_flag_is_not_changed_through_the_api(): void
    {
        $field = FormField::findOrFail(2);
        $this->assertTrue($field->editable, 'the start date of a car booking is editable as seeded');

        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/form-fields/2/editable', ['editable' => false, 'version' => $field->version])
            ->assertNotFound();

        $this->assertTrue(FormField::findOrFail(2)->editable, 'and stays as seeded');
    }

    //----------------------------- Audit endpoints ---------------------------//

    public function test_the_super_admin_reads_and_filters_the_audit_log_and_checks_its_chain(): void
    {
        $this->as(self::SUPER_ADMIN)->putJson(self::ADMIN_BASE . '/targets', ['booking_type_id' => 1, 'target_hours' => 24])->assertOk();
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units', ['code' => 'K', 'vatican_id' => $this->vaticanUnit('כנף צפון')])->assertCreated();

        $all = $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/audit')->assertOk()->json();
        $this->assertSame(2, $all['meta']['total']);
        $this->assertSame('org.unit.create', $all['data'][0]['action'], 'newest first');
        $this->assertArrayNotHasKey('hash', $all['data'][0]);

        $this->assertSame(1, $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/audit?action=config.sla')->json('meta.total'));
        $this->assertSame(1, $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/audit?type=1')->json('meta.total'));
        $this->assertSame(0, $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/audit?result=denied')->json('meta.total'));
        $this->assertSame(0, $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/audit?from=' . now()->addDay()->toDateString())->json('meta.total'));
        $this->assertSame(2, $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/audit?from=' . now()->toDateString() . '&to=' . now()->toDateString())->json('meta.total'));

        $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/audit/verify')->assertOk()
            ->assertJsonPath('data.valid', true)->assertJsonPath('data.checked', 2);

        $this->artisan('audit:verify')->assertExitCode(0);
    }

    public function test_nobody_else_reads_the_audit_log_and_nobody_changes_it(): void
    {
        $this->as(self::ADMIN)->getJson(self::SUPER . '/audit')->assertForbidden();
        $this->as(self::APPROVER)->getJson(self::SUPER . '/audit/verify')->assertForbidden();

        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/audit/1', ['action' => 'x'])->assertStatus(405);
        $this->as(self::SUPER_ADMIN)->deleteJson(self::SUPER . '/audit/1')->assertStatus(405);

        $this->assertSame(2, AuditLog::where('action', 'audit.modify')->where('result', 'denied')->count());
        $this->assertTrue(app(AuditService::class)->verify()['valid']);
    }

    public function test_a_broken_chain_makes_the_command_fail(): void
    {
        $this->as(self::SUPER_ADMIN)->putJson(self::ADMIN_BASE . '/targets', ['booking_type_id' => 1, 'target_hours' => 24])->assertOk();

        \DB::unprepared('DROP TRIGGER audit_log_no_update');
        \DB::table('audit_log')->update(['reason' => 'rewritten']);

        $this->artisan('audit:verify')->assertExitCode(1);
        $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/audit/verify')->assertOk()->assertJsonPath('data.valid', false);
    }

    //----------------------------- Granting roles ----------------------------//

    /** An admin (camp commander) of booking type 1 only, in unit H. */
    private function adminOfTypeOne(): void
    {
        $admin = User::factory()->create(['personal_number' => '1000097', 'unit_id' => 1]);
        $admin->assignRole('admin');
        $admin->givePermissionTo('admin_1');
    }

    public function test_granting_a_role_is_audited_with_what_the_person_could_do_before_and_after(): void
    {
        // A person already in the commander's unit: a new one is the super admin's to make (2026-12-22).
        User::factory()->create(['personal_number' => '2000009', 'unit_id' => 1]);

        $this->as(self::ADMIN)->postJson(self::ADMIN_BASE . '/assign-approver-role', [
            'personal_number' => '2000009', 'full_name' => 'גורם חדש', 'reason' => 'מינוי חדש',
            'role_assignments' => [['booking_type_id' => 1, 'is_approver' => true, 'is_vice_approver' => false]],
        ])->assertOk();

        $audit = AuditLog::where('action', 'user.permissions.change')->firstOrFail();
        $this->assertSame('2000009', $audit->entity_id);
        $this->assertSame([], $audit->before['permissions']);
        $this->assertSame(['approver_1'], $audit->after['permissions']);
        $this->assertSame('מינוי חדש', $audit->reason);
        $this->assertSame(1, (int) $audit->unit_id);
    }

    public function test_an_admin_grants_only_on_the_booking_types_they_administer(): void
    {
        $this->adminOfTypeOne();
        User::factory()->create(['personal_number' => '2000010', 'unit_id' => 1]);

        $grant = fn (int $bookingTypeId) => $this->as('1000097')->postJson(self::ADMIN_BASE . '/assign-approver-role', [
            'personal_number' => '2000010', 'full_name' => 'גורם חדש',
            'role_assignments' => [['booking_type_id' => $bookingTypeId, 'is_approver' => true, 'is_vice_approver' => false]],
        ]);

        $grant(2)->assertForbidden();
        $this->assertFalse(User::where('personal_number', '2000010')->firstOrFail()->hasPermissionTo('approver_2'));
        $this->assertDatabaseHas('audit_log', ['action' => 'user.permissions.change', 'result' => 'denied', 'reason' => 'outside_admin_scope']);

        $grant(1)->assertOk();
        $this->assertTrue(User::where('personal_number', '2000010')->firstOrFail()->hasPermissionTo('approver_1'));
    }

    public function test_an_admin_grants_only_to_the_people_of_their_own_unit_and_the_super_admin_to_anyone(): void
    {
        $stranger = User::factory()->create(['personal_number' => '1000091', 'unit_id' => 2]);
        $body = ['uuid' => $stranger->uuid, 'role_assignments' => [['booking_type_id' => 1, 'is_approver' => true, 'is_vice_approver' => false]]];

        $this->as(self::ADMIN)->postJson(self::ADMIN_BASE . '/assign-approver-role', $body)->assertForbidden();
        $this->assertFalse($stranger->fresh()->hasPermissionTo('approver_1'));

        $this->as(self::SUPER_ADMIN)->postJson(self::ADMIN_BASE . '/assign-approver-role', $body)->assertOk();
        $this->assertTrue($stranger->fresh()->hasPermissionTo('approver_1'));
    }

    public function test_taking_a_role_away_is_audited_too_and_a_no_op_is_not(): void
    {
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/assign-admin-role', [
            'personal_number' => '2000011', 'full_name' => 'מפקד חדש', 'unit_id' => 1,
            'role_assignments' => [['booking_type_id' => 1, 'is_admin' => true]],
        ])->assertOk();
        $this->assertSame(1, AuditLog::where('action', 'user.permissions.change')->count());

        $uuid = User::where('personal_number', '2000011')->value('uuid');
        $body = fn (bool $isAdmin) => ['uuid' => $uuid, 'role_assignments' => [['booking_type_id' => 1, 'is_admin' => $isAdmin]]];

        // The same again: nothing changed, nothing is written.
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/assign-admin-role', $body(true))->assertOk();
        $this->assertSame(1, AuditLog::where('action', 'user.permissions.change')->count());

        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/assign-admin-role', $body(false))->assertOk();
        $removed = AuditLog::where('action', 'user.permissions.change')->orderByDesc('id')->firstOrFail();
        $this->assertSame(['admin_1'], $removed->before['permissions']);
        $this->assertSame([], $removed->after['permissions']);
    }
}
