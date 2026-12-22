<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Department;
use App\Models\User;

/**
 * Who an admin and the super admin may see and change: nobody changes a super admin through the API (the super admin sees
 * the others, 2026-12-21), and an admin sees no admin (the admins are the super admin's to manage). See
 * User::unmanageableRoleNames(); who is under which commander is in PeopleUnderCommanderTest.
 */
class ProtectedRolesTest extends ManagementTestCase
{
    private const ADMIN_BASE = '/api/bookings-admin-management';
    private const SUPER = '/api/bookings-super-admin-management';

    private const OTHER_ADMIN = '1000098';

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    /** A second admin of the same unit as the admin of the tests, holding approver_1 as well (so the approver list could pick them up). */
    private function otherAdmin(): User
    {
        $other = User::factory()->create(['personal_number' => self::OTHER_ADMIN, 'unit_id' => 1, 'full_name' => 'מפקד מחנה נוסף']);
        $other->assignRole('admin');
        $other->givePermissionTo('admin_1');
        $other->assignRole('approver');
        $other->givePermissionTo('approver_1');

        return $other;
    }

    private function uuidOf(string $personalNumber): string
    {
        return User::where('personal_number', $personalNumber)->firstOrFail()->uuid;
    }

    /** @return array<int, string> The personal numbers GET /api/users[/identifier] returns (the whole list fits in one page). */
    private function listedBy(string $actor, string $identifier = ''): array
    {
        $response = $this->as($actor)->getJson('/api/users' . ($identifier === '' ? '' : '/' . $identifier))->assertOk();

        return collect($response->json('data'))->pluck('personal_number')->sort()->values()->all();
    }

    private function approverBody(string $uuid): array
    {
        return ['uuid' => $uuid, 'role_assignments' => [['booking_type_id' => 1, 'is_approver' => true, 'is_vice_approver' => false]]];
    }

    //----------------------------- The list ------------------------------------//

    public function test_an_admin_lists_neither_a_super_admin_nor_an_admin_not_even_themselves(): void
    {
        $this->otherAdmin();

        $listed = $this->listedBy(self::ADMIN);

        $this->assertEqualsCanonicalizing(
            [self::APPROVER, self::VICE_APPROVER, self::NO_ROLE, self::PLAIN_USER, self::OTHER_PLAIN_USER],
            $listed,
        );

        // Looking one up by number finds nothing, the same answer as for a person who does not exist.
        foreach ([self::SUPER_ADMIN, self::ADMIN, self::OTHER_ADMIN] as $hidden) {
            $this->assertSame([], $this->listedBy(self::ADMIN, $hidden), "admin looked up {$hidden}");
        }

        $this->assertSame([self::APPROVER], $this->listedBy(self::ADMIN, self::APPROVER));
    }

    public function test_the_super_admin_lists_the_admins_and_the_super_admins_the_last_to_be_seen_only(): void
    {
        $this->otherAdmin();

        $listed = $this->listedBy(self::SUPER_ADMIN);

        $this->assertContains(self::SUPER_ADMIN, $listed);
        $this->assertContains(self::ADMIN, $listed);
        $this->assertContains(self::OTHER_ADMIN, $listed);
        $this->assertSame([self::ADMIN], $this->listedBy(self::SUPER_ADMIN, self::ADMIN));

        // can_manage says which rows may be changed: everybody's but a super admin's (the refusals themselves are below).
        $canManage = collect($this->as(self::SUPER_ADMIN)->getJson('/api/users')->assertOk()->json('data'))->pluck('can_manage', 'personal_number');
        $this->assertFalse($canManage[self::SUPER_ADMIN]);
        $this->assertSame([self::SUPER_ADMIN], $canManage->reject(fn (bool $may): bool => $may)->keys()->map(fn ($number): string => (string) $number)->all());
    }

    public function test_what_the_list_shows_of_the_others_is_unchanged(): void
    {
        $row = collect($this->as(self::ADMIN)->getJson('/api/users/' . self::APPROVER)->assertOk()->json('data'))->first();

        $this->assertSame(self::APPROVER, $row['personal_number']);
        $this->assertContains('approver', collect($row['roles'])->pluck('name')->all());
        $this->assertContains('approver_1', collect($row['permissions'])->pluck('name')->all());
    }

    public function test_the_approver_list_of_an_admin_skips_an_admin_who_is_also_an_approver(): void
    {
        $this->otherAdmin();

        $numbers = fn (string $actor): array => collect($this->as($actor)->getJson(self::ADMIN_BASE . '/get-approvers')->assertOk()->json('data'))
            ->pluck('personal_number')->all();

        $this->assertContains(self::APPROVER, $numbers(self::ADMIN));
        $this->assertNotContains(self::OTHER_ADMIN, $numbers(self::ADMIN));

        // The super admin manages admins, so they show for them.
        $this->assertContains(self::OTHER_ADMIN, $numbers(self::SUPER_ADMIN));
    }

    public function test_the_three_system_commanders_cannot_see_each_other_only_the_super_admin_sees_them(): void
    {
        // The commanders of ביטחון מידע (the infosec officer) and of תקשוב (admin_ict), in the admin's own unit.
        $this->createDomainPeople();
        $this->createPerson('1000031', RoleEnum::ADMIN_ICT, ['full_name' => 'מפקד תקשוב']);

        // The camp commander sees neither peer commander nor (since 2026-12-21) the people of the infosec system: the
        // קב"ט and the מתאם are under the ביטחון מידע commander.
        $listed = $this->listedBy(self::ADMIN);
        $this->assertNotContains(self::INFOSEC_OFFICER, $listed);
        $this->assertNotContains('1000031', $listed);
        $this->assertNotContains(self::SECURITY_OFFICER, $listed);
        $this->assertNotContains(self::INTERVIEW_COORDINATOR, $listed);

        foreach ([self::INFOSEC_OFFICER, '1000031'] as $hidden) {
            $this->assertSame([], $this->listedBy(self::ADMIN, $hidden), "admin looked up {$hidden}");
            $this->as(self::ADMIN)->getJson(self::ADMIN_BASE . '/get-approver-permissions/' . $this->uuidOf($hidden))->assertStatus(400);
        }

        $this->as(self::ADMIN)->postJson(self::ADMIN_BASE . '/assign-approver-role', $this->approverBody($this->uuidOf(self::INFOSEC_OFFICER)))->assertForbidden();

        // The approvers list of the admin skips the infosec officer (an approver-management role, so it would otherwise show).
        $approverNumbers = collect($this->as(self::ADMIN)->getJson(self::ADMIN_BASE . '/get-approvers')->assertOk()->json('data'))->pluck('personal_number')->all();
        $this->assertNotContains(self::INFOSEC_OFFICER, $approverNumbers);

        // Symmetric: the ICT commander (who has the users screen) sees neither the camp commander nor the infosec
        // officer, and not the camp's מפקד תחום either.
        $listedByIct = $this->listedBy('1000031');
        $this->assertNotContains(self::ADMIN, $listedByIct);
        $this->assertNotContains(self::INFOSEC_OFFICER, $listedByIct);
        $this->assertNotContains(self::APPROVER, $listedByIct);

        // The infosec officer has no users screen at all.
        $this->as(self::INFOSEC_OFFICER)->getJson('/api/users')->assertForbidden();

        // Only the super admin sees the three of them.
        $listedBySuper = $this->listedBy(self::SUPER_ADMIN);
        $this->assertContains(self::ADMIN, $listedBySuper);
        $this->assertContains(self::INFOSEC_OFFICER, $listedBySuper);
        $this->assertContains('1000031', $listedBySuper);
    }

    //----------------------------- Reading permissions -------------------------//

    public function test_the_permissions_of_a_super_admin_or_an_admin_are_not_shown_to_an_admin(): void
    {
        $this->otherAdmin();

        foreach ([self::SUPER_ADMIN, self::ADMIN, self::OTHER_ADMIN] as $hidden) {
            $this->as(self::ADMIN)->getJson(self::ADMIN_BASE . '/get-approver-permissions/' . $this->uuidOf($hidden))
                ->assertStatus(400);
        }

        $this->as(self::ADMIN)->getJson(self::ADMIN_BASE . '/get-approver-permissions/' . $this->uuidOf(self::APPROVER))->assertOk();
    }

    public function test_the_super_admin_reads_the_permissions_of_an_admin_but_not_of_a_super_admin(): void
    {
        $this->as(self::SUPER_ADMIN)->getJson(self::ADMIN_BASE . '/get-approver-permissions/' . $this->uuidOf(self::ADMIN))->assertOk();
        $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/get-admin-permissions/' . $this->uuidOf(self::ADMIN))->assertOk();

        $this->as(self::SUPER_ADMIN)->getJson(self::ADMIN_BASE . '/get-approver-permissions/' . $this->uuidOf(self::SUPER_ADMIN))->assertStatus(400);
        $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/get-admin-permissions/' . $this->uuidOf(self::SUPER_ADMIN))->assertStatus(400);
    }

    //----------------------------- Granting and replacing ----------------------//

    public function test_an_admin_cannot_grant_or_replace_anything_of_a_super_admin_or_another_admin(): void
    {
        $other = $this->otherAdmin();
        $before = $other->fresh()->getAllPermissions()->pluck('name')->sort()->values()->all();

        foreach ([self::SUPER_ADMIN, self::OTHER_ADMIN] as $hidden) {
            // By uuid and by personal number: the same person, the same refusal.
            $this->as(self::ADMIN)->postJson(self::ADMIN_BASE . '/assign-approver-role', $this->approverBody($this->uuidOf($hidden)))->assertForbidden();
            $this->as(self::ADMIN)->postJson(self::ADMIN_BASE . '/assign-approver-role', [
                'personal_number' => $hidden,
                'full_name' => 'x',
                'role_assignments' => [['booking_type_id' => 1, 'is_approver' => false, 'is_vice_approver' => true]],
            ])->assertForbidden();
        }

        $this->assertSame($before, $other->fresh()->getAllPermissions()->pluck('name')->sort()->values()->all());
        $this->assertFalse(User::where('personal_number', self::SUPER_ADMIN)->firstOrFail()->hasPermissionTo('approver_1'));
        $this->assertDatabaseHas('audit_log', ['action' => 'user.permissions.change', 'result' => 'denied', 'reason' => 'protected_role']);
        $this->assertDatabaseMissing('audit_log', ['action' => 'user.permissions.change', 'result' => 'success']);
    }

    public function test_taking_a_permission_away_from_an_admin_is_refused_to_an_admin_too(): void
    {
        $other = $this->otherAdmin();

        $this->as(self::ADMIN)->postJson(self::ADMIN_BASE . '/assign-approver-role', [
            'uuid' => $other->uuid,
            'role_assignments' => [['booking_type_id' => 1, 'is_approver' => false, 'is_vice_approver' => false]],
        ])->assertForbidden();

        $this->assertTrue($other->fresh()->hasPermissionTo('approver_1'));
    }

    public function test_nobody_grants_anything_to_a_super_admin_not_even_a_super_admin(): void
    {
        $superAdmin = User::where('personal_number', self::SUPER_ADMIN)->firstOrFail();

        $this->as(self::SUPER_ADMIN)->postJson(self::ADMIN_BASE . '/assign-approver-role', $this->approverBody($superAdmin->uuid))->assertForbidden();
        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/assign-admin-role', [
            'uuid' => $superAdmin->uuid,
            'role_assignments' => [['booking_type_id' => 1, 'is_admin' => true]],
        ])->assertForbidden();

        $this->assertSame(['super_admin'], $superAdmin->fresh()->getRoleNames()->all());
        $this->assertEmpty($superAdmin->fresh()->getDirectPermissions());
    }

    public function test_the_super_admin_still_changes_an_admin_and_an_admin_still_changes_an_approver(): void
    {
        $other = $this->otherAdmin();

        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/assign-admin-role', [
            'uuid' => $other->uuid,
            'role_assignments' => [['booking_type_id' => 2, 'is_admin' => true]],
        ])->assertOk();
        $this->assertTrue($other->fresh()->hasPermissionTo('admin_2'));

        $this->as(self::SUPER_ADMIN)->postJson(self::ADMIN_BASE . '/assign-approver-role', $this->approverBody($other->uuid))->assertOk();

        $this->as(self::ADMIN)->postJson(self::ADMIN_BASE . '/assign-approver-role', $this->approverBody($this->uuidOf(self::PLAIN_USER)))->assertOk();
        $this->assertTrue(User::where('personal_number', self::PLAIN_USER)->firstOrFail()->hasPermissionTo('approver_1'));
    }

    public function test_the_admin_list_of_the_super_admin_shows_the_admins_and_the_super_admins(): void
    {
        $this->otherAdmin();

        $rows = collect($this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/get-admins')->assertOk()->json('data'))->keyBy('personal_number');

        $this->assertEqualsCanonicalizing([self::SUPER_ADMIN, self::ADMIN, self::OTHER_ADMIN], $rows->keys()->map(fn ($number): string => (string) $number)->all());

        // The super admins are told apart, and marked as not to be changed.
        $this->assertSame([true, false], [$rows[self::SUPER_ADMIN]['is_super_admin'], $rows[self::SUPER_ADMIN]['can_manage']]);
        $this->assertSame([false, true], [$rows[self::ADMIN]['is_super_admin'], $rows[self::ADMIN]['can_manage']]);
    }

    //----------------------------- Department ---------------------------------//

    public function test_the_department_of_a_super_admin_or_an_admin_is_not_changed_by_an_admin(): void
    {
        $this->otherAdmin();
        $department = Department::create(['unit_id' => 1, 'name' => 'לוגיסטיקה', 'is_active' => true]);

        foreach ([self::SUPER_ADMIN, self::OTHER_ADMIN] as $hidden) {
            $this->as(self::ADMIN)->putJson(self::ADMIN_BASE . '/users/' . $this->uuidOf($hidden) . '/department', ['department_id' => $department->id])->assertForbidden();
            $this->assertNull(User::where('personal_number', $hidden)->value('department_id'));
        }

        $this->assertDatabaseHas('audit_log', ['action' => 'user.department.change', 'result' => 'denied', 'reason' => 'protected_role']);

        // The super admin puts an admin in a department, and a super admin too (2026-12-22: their details are the super
        // admin's to change; only their roles and permissions stay out of reach).
        $this->as(self::SUPER_ADMIN)->putJson(self::ADMIN_BASE . '/users/' . $this->uuidOf(self::OTHER_ADMIN) . '/department', ['department_id' => $department->id])->assertOk();
        $this->as(self::SUPER_ADMIN)->putJson(self::ADMIN_BASE . '/users/' . $this->uuidOf(self::SUPER_ADMIN) . '/department', ['department_id' => $department->id])->assertOk();
        $this->assertSame((int) $department->id, (int) User::where('personal_number', self::SUPER_ADMIN)->value('department_id'));
    }
}
