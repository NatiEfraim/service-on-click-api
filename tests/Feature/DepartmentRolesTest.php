<?php

namespace Tests\Feature;

use App\Enums\DepartmentEnum;
use App\Enums\RoleEnum;
use App\Models\Department;
use App\Models\OptionField;
use App\Models\User;
use App\Services\OrgExportService;
use App\Services\UsersExportService;
use Database\Seeders\ProdSeeder;
use Database\Seeders\ProdSeeders\SharedDepartmentSeeder;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;

/**
 * The department of a person: optional for everybody, REQUIRED for the two רמ"ד תו"ב roles (6 transportation, 7 out-unit
 * food) - they are scoped by their department and the department travels with the role to the mobile app, so the role and
 * the department are granted together or not at all (App\Domain\Org\DepartmentRules).
 *
 * Also: only a department the mobile app knows (DepartmentEnum 1-6) may hold such an officer, those six may be renamed
 * by the super admin but never switched off, and a department change makes the person wait for the next users file.
 */
class DepartmentRolesTest extends ManagementTestCase
{
    private const SUPER = '/api/bookings-super-admin-management';
    private const ADMIN_BASE = '/api/bookings-admin-management';
    private const MANAGEMENT = '/api/bookings-approver-management';

    private const OFFICER = '1000030';
    private const OFFICER_PERSONAL_ID = '300000030';

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    /** A department of unit H the mobile app has never heard of (an id above the shared six). */
    private function webDepartment(string $name = 'לוגיסטיקה'): Department
    {
        return Department::create(['unit_id' => 1, 'name' => $name, 'is_active' => true]);
    }

    /** The transport grant (type 8) as the roles screen sends it: the two answered flags, the officer flag and - when given - the department. */
    private function grantTransport(string $uuid, bool $isOfficer, ?int $departmentId = null, bool $sendNullDepartment = false, string $actor = self::ADMIN): TestResponse
    {
        $payload = [
            'uuid' => $uuid,
            'role_assignments' => [[
                'booking_type_id' => 8,
                'is_approver' => false,
                'is_vice_approver' => false,
                'is_transportation_control_officer' => $isOfficer,
            ]],
        ];

        if ($departmentId !== null || $sendNullDepartment) {
            $payload['department_id'] = $departmentId;
        }

        return $this->as($actor)->postJson(self::ADMIN_BASE . '/assign-approver-role', $payload);
    }

    /** @return array<int, string> the person's permission names, read fresh */
    private function permissionsOf(string $personalNumber): array
    {
        return User::where('personal_number', $personalNumber)->firstOrFail()->getAllPermissions()->pluck('name')->sort()->values()->all();
    }

    /** A רמ"ד תו"ב of the out-unit food type (role 7 + out_unit_food_control_officer_10) with an ID number, in a shared department. */
    private function foodOfficer(DepartmentEnum $department = DepartmentEnum::BORDERS_AND_EXPOSURE): User
    {
        // With a phone: the users file carries one, and UsersExportService leaves out a person who has none.
        $officer = $this->createPerson(self::OFFICER, RoleEnum::OUT_UNIT_FOOD_CONTROL_OFFICER, [
            'personal_id' => self::OFFICER_PERSONAL_ID,
            'phone' => '0501234567',
            'department_id' => $department->value,
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $officer;
    }

    /** @return ?array<string, mixed> the officer's row in the r2b users payload */
    private function userFileRow(): ?array
    {
        return collect(app(UsersExportService::class)->payload())->firstWhere('personal_id', self::OFFICER_PERSONAL_ID);
    }

    //----------------------------- The role needs a department ---------------------------//

    public function test_a_control_officer_role_is_refused_when_no_department_comes_with_it(): void
    {
        $uuid = User::where('personal_number', self::PLAIN_USER)->value('uuid');

        $this->grantTransport($uuid, true)->assertUnprocessable();

        $this->assertNotContains('transportation_control_officer_8', $this->permissionsOf(self::PLAIN_USER), 'nothing was written');
        $this->assertNull(User::where('uuid', $uuid)->value('department_id'));
        $this->assertDatabaseHas('audit_log', ['action' => 'user.permissions.change', 'result' => 'denied', 'reason' => 'department_required']);
    }

    public function test_a_control_officer_role_granted_with_a_department_puts_the_person_in_it(): void
    {
        $uuid = User::where('personal_number', self::PLAIN_USER)->value('uuid');

        // A department comes with a grant from the super admin alone (2026-12-22: a commander changes roles only).
        $this->grantTransport($uuid, true, DepartmentEnum::LID->value, false, self::SUPER_ADMIN)->assertOk();

        $user = User::where('uuid', $uuid)->firstOrFail();

        $this->assertContains('transportation_control_officer_8', $this->permissionsOf(self::PLAIN_USER));
        $this->assertTrue($user->hasRole(RoleEnum::TRANSPORTATION_CONTROL_OFFICER->toSpatieRoleName()));
        $this->assertSame(DepartmentEnum::LID->value, (int) $user->department_id);
        $this->assertFalse((bool) $user->is_exported_role, 'the department goes to the mobile app with the role');
        $this->assertDatabaseHas('audit_log', ['action' => 'user.department.change', 'result' => 'success']);
        $this->assertDatabaseHas('audit_log', ['action' => 'user.permissions.change', 'result' => 'success']);
    }

    public function test_a_department_the_mobile_app_does_not_know_cannot_hold_a_control_officer_but_holds_anybody_else(): void
    {
        $department = $this->webDepartment();
        $uuid = User::where('personal_number', self::PLAIN_USER)->value('uuid');

        $this->grantTransport($uuid, true, $department->id, false, self::SUPER_ADMIN)->assertUnprocessable();
        $this->assertNotContains('transportation_control_officer_8', $this->permissionsOf(self::PLAIN_USER));
        $this->assertNull(User::where('uuid', $uuid)->value('department_id'));

        // The same department with a grant that is not a control officer's: nothing is demanded and the person is put in it.
        $this->grantTransport($uuid, false, $department->id, false, self::SUPER_ADMIN)->assertOk();
        $this->assertSame($department->id, (int) User::where('uuid', $uuid)->value('department_id'));
    }

    public function test_the_department_a_person_already_has_is_enough_and_is_never_cleared_by_a_grant(): void
    {
        $uuid = User::where('personal_number', self::PLAIN_USER)->value('uuid');
        User::where('uuid', $uuid)->update(['department_id' => DepartmentEnum::ADERET->value]);

        // No department_id in the call: the one the person has answers for the role (this is how the xlsx-imported officers are granted).
        $this->grantTransport($uuid, true)->assertOk();
        $this->assertContains('transportation_control_officer_8', $this->permissionsOf(self::PLAIN_USER));

        // A screen that always posts the field cannot strip a department, and taking the role away leaves it alone.
        $this->grantTransport($uuid, true, null, true)->assertOk();
        $this->grantTransport($uuid, false)->assertOk();

        $this->assertNotContains('transportation_control_officer_8', $this->permissionsOf(self::PLAIN_USER));
        $this->assertSame(DepartmentEnum::ADERET->value, (int) User::where('uuid', $uuid)->value('department_id'));
    }

    public function test_a_department_of_another_unit_is_refused_with_the_grant(): void
    {
        $other = Department::create(['unit_id' => 2, 'name' => 'מחשוב', 'is_active' => true]);
        $uuid = User::where('personal_number', self::PLAIN_USER)->value('uuid');

        $this->grantTransport($uuid, false, $other->id, false, self::SUPER_ADMIN)->assertUnprocessable();
        $this->assertNull(User::where('uuid', $uuid)->value('department_id'));
    }

    /** 2026-12-22: a commander grants roles, never a department - the person's department is the super admin's to change. */
    public function test_a_commander_grants_the_role_but_never_changes_the_department(): void
    {
        $uuid = User::where('personal_number', self::PLAIN_USER)->value('uuid');

        // A department the person does not have: refused before anything is written, the role too.
        $this->grantTransport($uuid, true, DepartmentEnum::LID->value)->assertForbidden();
        $this->assertNotContains('transportation_control_officer_8', $this->permissionsOf(self::PLAIN_USER));
        $this->assertNull(User::where('uuid', $uuid)->value('department_id'));
        $this->assertDatabaseHas('audit_log', ['action' => 'user.department.change', 'result' => 'denied', 'reason' => 'no_permission']);

        // Once the super admin put them in a shared department, the commander grants the role; sending that same department is fine.
        $this->as(self::SUPER_ADMIN)->putJson(self::ADMIN_BASE . "/users/{$uuid}/department", ['department_id' => DepartmentEnum::LID->value])->assertOk();
        $this->grantTransport($uuid, true, DepartmentEnum::LID->value)->assertOk();
        $this->assertContains('transportation_control_officer_8', $this->permissionsOf(self::PLAIN_USER));

        // Moving them to another shared department is still the super admin's.
        $this->grantTransport($uuid, true, DepartmentEnum::ADERET->value)->assertForbidden();
        $this->assertSame(DepartmentEnum::LID->value, (int) User::where('uuid', $uuid)->value('department_id'));
    }

    //----------------------------- A control officer keeps a department -------------------//

    public function test_a_control_officer_can_be_moved_between_shared_departments_but_never_left_without_one(): void
    {
        $officer = $this->foodOfficer();
        $route = self::ADMIN_BASE . "/users/{$officer->uuid}/department";

        $this->as(self::SUPER_ADMIN)->putJson($route, ['department_id' => null])->assertUnprocessable();
        $this->as(self::SUPER_ADMIN)->putJson($route, ['department_id' => $this->webDepartment()->id])->assertUnprocessable();
        $this->assertSame(DepartmentEnum::BORDERS_AND_EXPOSURE->value, (int) $officer->fresh()->department_id);

        $this->as(self::SUPER_ADMIN)->putJson($route, ['department_id' => DepartmentEnum::STRIKE_AND_FIRE->value])
            ->assertOk()->assertJsonPath('data.department_name', DepartmentEnum::STRIKE_AND_FIRE->displayName());

        $this->assertSame(DepartmentEnum::STRIKE_AND_FIRE->value, (int) $officer->fresh()->department_id);
    }

    public function test_moving_a_person_to_another_department_sends_them_in_the_next_users_file(): void
    {
        $officer = $this->foodOfficer();

        $waiting = [];
        $this->assertSame(DepartmentEnum::BORDERS_AND_EXPOSURE->value, collect(app(UsersExportService::class)->payload($waiting))
            ->firstWhere('personal_id', self::OFFICER_PERSONAL_ID)['department_id']);

        User::markRolesExported($waiting);
        $this->assertTrue((bool) $officer->fresh()->is_exported_role, 'their row went out');

        $route = self::ADMIN_BASE . "/users/{$officer->uuid}/department";

        // The same department again changes nothing: they stay sent.
        $this->as(self::SUPER_ADMIN)->putJson($route, ['department_id' => DepartmentEnum::BORDERS_AND_EXPOSURE->value])->assertOk();
        $this->assertTrue((bool) $officer->fresh()->is_exported_role);
        $this->assertNull($this->userFileRow(), 'nobody is waiting');

        $this->as(self::SUPER_ADMIN)->putJson($route, ['department_id' => DepartmentEnum::ROBOTICS_AND_MANEUVER->value])->assertOk();

        $this->assertFalse((bool) $officer->fresh()->is_exported_role, 'the department changed, so the person waits again');
        $this->assertSame(DepartmentEnum::ROBOTICS_AND_MANEUVER->value, $this->userFileRow()['department_id']);
    }

    public function test_a_department_the_mobile_app_does_not_know_goes_out_as_null(): void
    {
        $officer = $this->foodOfficer();

        // Not through the API (which refuses it for an officer): a row that got there before the rule, or a person whose
        // department was switched for them on the organization screen.
        $officer->forceFill(['department_id' => $this->webDepartment()->id])->save();

        $this->assertNull($this->userFileRow()['department_id'], 'only the shared departments travel');
    }

    public function test_the_users_file_names_the_unit_and_the_department_by_their_application_ids_under_the_same_keys(): void
    {
        $keys = ['personal_id', 'phone', 'unit_id', 'booking_type_roles', 'department_id', 'created_at', 'updated_at'];
        $officer = $this->foodOfficer(DepartmentEnum::LID);

        // Nobody set an application id: the file holds the row ids, exactly what it always held.
        $row = $this->userFileRow();

        $this->assertSame($keys, array_keys($row));
        $this->assertSame(1, $row['unit_id']);
        $this->assertSame(DepartmentEnum::LID->value, $row['department_id']);

        // The super admin gives the unit and the department other application ids on the organization screen...
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/units/1', ['code' => 'H', 'name' => 'חט"ל', 'application_id' => 100])->assertOk();
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/departments/' . DepartmentEnum::LID->value, ['application_id' => 50, 'application_name' => 'ליווי ודיווח'])->assertOk();

        // ...and the SAME keys carry the new numbers. Nothing of the person's own row moved.
        $row = $this->userFileRow();

        $this->assertSame($keys, array_keys($row), 'the keys of a row never change');
        $this->assertSame(100, $row['unit_id']);
        $this->assertSame(50, $row['department_id']);
        $this->assertSame([1, DepartmentEnum::LID->value], [(int) $officer->fresh()->unit_id, (int) $officer->fresh()->department_id]);

        // They are the very numbers the org file sends the unit and the department under (its key there is application_id
        // since the evening of 2026-12-13): what the two systems share.
        $unit = collect(app(OrgExportService::class)->payload())->firstWhere('application_id', 100);

        $this->assertNotNull($unit, 'the org file names the unit by the number the users file carries');
        $this->assertContains(50, array_column($unit['departments'], 'application_id'));
    }

    public function test_a_person_already_sent_goes_out_again_when_the_application_id_of_their_unit_or_department_changes(): void
    {
        $officer = $this->foodOfficer(DepartmentEnum::LID);

        $waiting = [];
        app(UsersExportService::class)->payload($waiting);
        User::markRolesExported($waiting);
        $this->assertNull($this->userFileRow(), 'nobody is waiting');

        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/departments/' . DepartmentEnum::LID->value, ['application_id' => 50, 'application_name' => 'ליווי ודיווח'])->assertOk();

        $this->assertFalse((bool) $officer->fresh()->is_exported_role);
        $this->assertSame(50, $this->userFileRow()['department_id']);
    }

    //----------------------------- The shared six are a contract --------------------------//

    public function test_a_shared_department_is_renamed_by_the_super_admin_alone_and_never_switched_off(): void
    {
        $shared = self::SUPER . '/org/departments/' . DepartmentEnum::LID->value;

        $this->as(self::ADMIN)->putJson($shared, ['name' => 'אחר'])->assertForbidden();
        $this->as(self::SUPER_ADMIN)->putJson($shared, ['is_active' => false])->assertUnprocessable();
        $this->as(self::SUPER_ADMIN)->deleteJson($shared)->assertUnprocessable();

        $this->assertDatabaseHas('departments', ['id' => DepartmentEnum::LID->value, 'name' => DepartmentEnum::LID->displayName(), 'is_active' => true]);

        // As the organization screen saves it: the name, and the same name for the application.
        $this->as(self::SUPER_ADMIN)->putJson($shared, ['name' => 'ליווי ודיווח', 'application_name' => 'ליווי ודיווח'])
            ->assertOk()
            ->assertJsonPath('data.name', 'ליווי ודיווח')
            ->assertJsonPath('data.application_name', 'ליווי ודיווח')
            ->assertJsonPath('data.application_id', DepartmentEnum::LID->value);

        // Still the shared department: its id did not move, so a רמ"ד תו"ב still belongs to it.
        $row = collect($this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/org/units/1/departments')->json('data'))->firstWhere('id', DepartmentEnum::LID->value);
        $this->assertSame(['ליווי ודיווח', true], [$row['name'], $row['is_shared']]);
        $this->grantTransport(User::where('personal_number', self::PLAIN_USER)->value('uuid'), true, DepartmentEnum::LID->value, false, self::SUPER_ADMIN)->assertOk();

        // A sibling's name is refused for it like for any other.
        $this->as(self::SUPER_ADMIN)->putJson($shared, ['name' => DepartmentEnum::ADERET->displayName()])->assertUnprocessable();

        // A refused grant names the departments as they are called today.
        $message = (string) $this->grantTransport(User::where('personal_number', self::PLAIN_USER)->value('uuid'), true, $this->webDepartment()->id, false, self::SUPER_ADMIN)->assertUnprocessable()->json('message');
        $this->assertStringContainsString('ליווי ודיווח', $message);
        $this->assertStringNotContainsString(DepartmentEnum::LID->displayName(), $message);
    }

    public function test_the_deploy_seeder_keeps_a_renamed_shared_department(): void
    {
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/departments/' . DepartmentEnum::LID->value, ['name' => 'ליווי ודיווח', 'application_name' => 'ליווי ודיווח'])->assertOk();

        // Its old name is free now, and another department of the unit may take it.
        $other = $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units/1/departments', ['name' => DepartmentEnum::LID->displayName(), 'application_name' => DepartmentEnum::LID->displayName()])->assertCreated()->json('data.id');

        $this->seed(ProdSeeder::class);

        $this->assertDatabaseHas('departments', ['id' => DepartmentEnum::LID->value, 'name' => 'ליווי ודיווח', 'application_name' => 'ליווי ודיווח', 'is_active' => true]);
        $this->assertDatabaseHas('departments', ['id' => $other, 'name' => DepartmentEnum::LID->displayName()]);
        $this->assertDatabaseHas('departments', ['id' => DepartmentEnum::ADERET->value, 'name' => DepartmentEnum::ADERET->displayName()]);
    }

    public function test_the_deploy_seeder_still_stops_on_an_id_another_department_took(): void
    {
        // A database from before the shared ids were pinned: no option stands for a department yet.
        OptionField::query()->whereNotNull('department_id')->update(['department_id' => null]);
        Department::query()->whereKey(DepartmentEnum::LID->value)->update(['name' => 'לוגיסטיקה']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('id 5 is taken by "לוגיסטיקה"');

        $this->seed(SharedDepartmentSeeder::class);
    }

    public function test_a_department_of_the_unit_is_added_listed_and_archived_by_the_super_admin_only(): void
    {
        // Creation is open again (2026-12-01): an added department is internal - it exports as null in the users file,
        // and a רמ"ד תו"ב still may belong only to the shared six (the tests above).
        $id = $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units/1/departments', ['name' => 'לוגיסטיקה', 'application_name' => 'לוגיסטיקה'])
            ->assertCreated()->json('data.id');

        $departments = $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/org/units/1/departments')->assertOk()->json('data');
        $added = collect($departments)->firstWhere('id', $id);

        // Unit H carries the six shared ones, the two seeded internal ones (נס"א, לשכת רחט"ל) and the one just made.
        $this->assertCount(count(DepartmentEnum::cases()) + 3, $departments, 'the six shared, the two seeded internal and the new one');
        $this->assertFalse($added['is_shared']);
        $this->assertSame(0, $added['users']);
        $this->assertTrue(collect($departments)->firstWhere('id', DepartmentEnum::LID->value)['is_shared']);

        // Archived, not deleted: the row stays, switched off.
        $this->as(self::SUPER_ADMIN)->deleteJson(self::SUPER . "/org/departments/{$id}")->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertDatabaseHas('departments', ['id' => $id, 'is_active' => false]);

        $this->as(self::ADMIN)->getJson(self::SUPER . '/org/units/1/departments')->assertForbidden();
        $this->as(self::ADMIN)->deleteJson(self::SUPER . "/org/departments/{$id}")->assertForbidden();
    }

    //----------------------------- What the screens are told ------------------------------//

    public function test_the_catalog_marks_which_departments_are_shared_with_the_mobile_app(): void
    {
        $webDepartment = $this->webDepartment();

        $departments = collect($this->as(self::ADMIN)->getJson(self::MANAGEMENT . '/catalog')->assertOk()->json('data.departments'));

        // booking_type_ids (2026-12-13): what the service-areas screen shows a card for when the department is picked.
        $this->assertSame(['id', 'unit_id', 'name', 'is_shared', 'booking_type_ids'], array_keys($departments->first()));
        $this->assertTrue($departments->firstWhere('id', DepartmentEnum::ECONOMY_AND_HQ->value)['is_shared']);
        $this->assertFalse($departments->firstWhere('id', $webDepartment->id)['is_shared']);
        $this->assertSame([1], $departments->pluck('unit_id')->unique()->all(), 'an admin knows their own unit');
    }

    public function test_the_roles_screen_is_told_which_flags_need_a_department_and_where_the_person_is(): void
    {
        $officer = $this->foodOfficer();

        $data = $this->as(self::ADMIN)->getJson(self::ADMIN_BASE . "/get-approver-permissions/{$officer->uuid}")->assertOk()->json('data');

        $this->assertSame(['is_transportation_control_officer', 'is_out_unit_food_control_officer', 'is_control_officer'], $data['department_required_flags']);
        $this->assertSame(DepartmentEnum::BORDERS_AND_EXPOSURE->value, $data['user']['department_id']);
        $this->assertSame(DepartmentEnum::BORDERS_AND_EXPOSURE->displayName(), $data['user']['department_name']);
        $this->assertSame(1, $data['user']['unit_id']);

        // The approvers list (the answer of a grant, too) carries the department of each person.
        $row = collect($this->as(self::ADMIN)->getJson(self::ADMIN_BASE . '/get-approvers?identifier=' . self::OFFICER)->assertOk()->json('data'))
            ->firstWhere('uuid', $officer->uuid);

        $this->assertSame(DepartmentEnum::BORDERS_AND_EXPOSURE->value, $row['department_id']);
        $this->assertSame(DepartmentEnum::BORDERS_AND_EXPOSURE->displayName(), $row['department_name']);
    }

    public function test_the_users_sync_screen_shows_the_department_that_travels(): void
    {
        $officer = $this->foodOfficer();

        $row = collect($this->as(self::SUPER_ADMIN)->getJson('/api/bookings-super-admin-management/application-sync/users?per_page=100')
            ->assertOk()->json('data'))->firstWhere('uuid', $officer->uuid);

        $this->assertSame(DepartmentEnum::BORDERS_AND_EXPOSURE->value, $row['department_id']);
        $this->assertSame(DepartmentEnum::BORDERS_AND_EXPOSURE->displayName(), $row['department_name']);
        $this->assertFalse($row['sent_to_application']);
    }
}
