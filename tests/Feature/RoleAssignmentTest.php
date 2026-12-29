<?php

namespace Tests\Feature;

use App\Models\User;

class RoleAssignmentTest extends ManagementTestCase
{
    public function test_a_super_admin_makes_a_new_person_an_admin_of_two_booking_types(): void
    {
        $this->actingAsPersonalNumber(self::SUPER_ADMIN)
            ->postJson('/api/bookings-super-admin-management/assign-admin-role', [
                'personal_number' => '2000002',
                'full_name' => 'מפקד חדש',
                'unit_id' => 1,
                'role_assignments' => [
                    ['booking_type_id' => 1, 'is_admin' => true],
                    ['booking_type_id' => 2, 'is_admin' => true],
                    ['booking_type_id' => 3, 'is_admin' => false],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.0.personal_number', '2000002');

        $user = User::where('personal_number', '2000002')->firstOrFail();

        $this->assertSame(1, $user->unit_id);
        $this->assertTrue($user->hasRole('admin'));
        $this->assertEqualsCanonicalizing(['admin_1', 'admin_2'], $user->getDirectPermissions()->pluck('name')->all());
    }

    public function test_taking_the_last_admin_permission_away_takes_the_admin_role_away_too(): void
    {
        $user = User::factory()->create(['personal_number' => '2000003', 'unit_id' => 1]);

        $assign = fn(bool $isAdmin) => $this->actingAsPersonalNumber(self::SUPER_ADMIN)
            ->postJson('/api/bookings-super-admin-management/assign-admin-role', [
                'uuid' => $user->uuid,
                'role_assignments' => [['booking_type_id' => 1, 'is_admin' => $isAdmin]],
            ])
            ->assertOk();

        $assign(true);
        $this->assertTrue($user->fresh()->hasRole('admin'));

        $this->app['auth']->forgetGuards();

        $assign(false);
        $this->assertFalse($user->fresh()->hasRole('admin'));
        $this->assertEmpty($user->fresh()->getDirectPermissions());
    }

    public function test_an_admin_cannot_assign_admins(): void
    {
        $this->actingAsPersonalNumber(self::ADMIN)
            ->postJson('/api/bookings-super-admin-management/assign-admin-role', [
                'personal_number' => '2000004',
                'full_name' => 'x',
                'unit_id' => 1,
                'role_assignments' => [['booking_type_id' => 1, 'is_admin' => true]],
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('users', ['personal_number' => '2000004']);
    }

    public function test_an_admin_makes_a_person_approver_of_one_type_and_vice_approver_of_another(): void
    {
        // A person already in the admin's unit, named by personal number.
        User::factory()->create(['personal_number' => '2000005', 'unit_id' => User::where('personal_number', self::ADMIN)->value('unit_id')]);

        $this->actingAsPersonalNumber(self::ADMIN)
            ->postJson('/api/bookings-admin-management/assign-approver-role', [
                'personal_number' => '2000005',
                'full_name' => 'גורם חדש',
                'role_assignments' => [
                    ['booking_type_id' => 1, 'is_approver' => true, 'is_vice_approver' => false],
                    ['booking_type_id' => 2, 'is_approver' => false, 'is_vice_approver' => true],
                ],
            ])
            ->assertOk();

        $user = User::where('personal_number', '2000005')->firstOrFail();

        $this->assertSame(User::where('personal_number', self::ADMIN)->value('unit_id'), $user->unit_id);
        $this->assertTrue($user->hasRole('approver'));
        $this->assertTrue($user->hasRole('vice_approver'));
        $this->assertEqualsCanonicalizing(['approver_1', 'vice_approver_2'], $user->getDirectPermissions()->pluck('name')->all());

        $this->app['auth']->forgetGuards();

        $this->actingAsPersonalNumber(self::ADMIN)
            ->getJson('/api/bookings-admin-management/get-approver-permissions/' . $user->uuid)
            ->assertOk()
            ->assertJsonPath('data.user.personal_number', '2000005');
    }

    public function test_the_assignment_needs_a_personal_number_of_seven_or_eight_digits(): void
    {
        $this->actingAsPersonalNumber(self::ADMIN)
            ->postJson('/api/bookings-admin-management/assign-approver-role', [
                'personal_number' => '12',
                'full_name' => 'x',
                'role_assignments' => [['booking_type_id' => 1, 'is_approver' => true, 'is_vice_approver' => false]],
            ])
            ->assertUnprocessable();
    }

    /** 2026-12-22: a new person, from Vatican's details, is the super admin's alone - in the unit the super admin picks. */
    public function test_only_the_super_admin_creates_a_user(): void
    {
        $this->readyUnits(4);

        $this->actingAsPersonalNumber(self::SUPER_ADMIN)
            ->postJson('/api/users', [
                'personal_number' => '3000001',
                'full_name' => 'משתמש חדש',
                'phone' => '0501234567',
                'unit_id' => 4,
            ])
            ->assertCreated()
            ->assertJsonPath('data.personal_number', '3000001');

        $this->assertSame(4, (int) User::where('personal_number', '3000001')->value('unit_id'));

        $this->app['auth']->forgetGuards();

        $this->actingAsPersonalNumber(self::SUPER_ADMIN)
            ->postJson('/api/users', ['personal_number' => '3000001', 'full_name' => 'משתמש חדש', 'unit_id' => 4])
            ->assertUnprocessable();
    }

    public function test_an_admin_creates_no_user_by_any_road(): void
    {
        $this->actingAsPersonalNumber(self::ADMIN)
            ->postJson('/api/users', ['personal_number' => '3000002', 'full_name' => 'משתמש חדש', 'phone' => '0501234567'])
            ->assertForbidden();

        $this->app['auth']->forgetGuards();

        // Nor through a role on a personal number nobody has yet.
        $this->actingAsPersonalNumber(self::ADMIN)
            ->postJson('/api/bookings-admin-management/assign-approver-role', [
                'personal_number' => '3000002',
                'full_name' => 'משתמש חדש',
                'role_assignments' => [['booking_type_id' => 1, 'is_approver' => true, 'is_vice_approver' => false]],
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('users', ['personal_number' => '3000002']);
        // POST /users is closed in the route file (role:super_admin); the grant path refuses in the service, audited.
        $this->assertSame(1, \App\Models\AuditLog::where(['action' => 'user.create', 'result' => 'denied', 'reason' => 'no_permission'])->count());

        // The Vatican lookup that fills the new-user dialog is the super admin's too.
        $this->app['auth']->forgetGuards();
        $this->actingAsPersonalNumber(self::ADMIN)->getJson('/api/users/lookup-vatican?personal_number=3000002')->assertForbidden();
    }
}
