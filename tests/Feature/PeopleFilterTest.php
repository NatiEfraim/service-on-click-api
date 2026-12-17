<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Department;
use App\Models\User;

/** The people screens' filters (?roles, ?unit_id, ?department_id), asked of the server on top of the search. */
class PeopleFilterTest extends ManagementTestCase
{
    private function names(string $url): array
    {
        return collect($this->actingAsPersonalNumber(self::SUPER_ADMIN)->getJson($url)->assertOk()->json('data'))
            ->map(fn (array $row): ?string => $row['name'] ?? $row['full_name'] ?? null)->all();
    }

    public function test_the_users_list_is_cut_by_unit_department_and_role(): void
    {
        $department = Department::create(['unit_id' => 1, 'name' => 'מחלקת בדיקה', 'is_active' => true]);
        User::factory()->create(['full_name' => 'פלוני בדיקה', 'personal_number' => '5551001', 'unit_id' => 1, 'department_id' => $department->id])
            ->assignRole(RoleEnum::VICE_APPROVER->toSpatieRoleName());
        User::factory()->create(['full_name' => 'אלמוני בדיקה', 'personal_number' => '5551002', 'unit_id' => 2]);

        $this->assertSame(['פלוני בדיקה'], array_values(array_intersect($this->names("/api/users?department_id={$department->id}"), ['פלוני בדיקה', 'אלמוני בדיקה'])));
        $this->assertContains('אלמוני בדיקה', $this->names('/api/users?unit_id=2'));
        $this->assertNotContains('פלוני בדיקה', $this->names('/api/users?unit_id=2'));
        $this->assertContains('פלוני בדיקה', $this->names('/api/users?roles=vice_approver'));
        $this->assertNotContains('אלמוני בדיקה', $this->names('/api/users?roles=vice_approver,approver'));
        $this->assertNotContains('אלמוני בדיקה', $this->names('/api/users/בדיקה?roles=vice_approver&unit_id=1'));
    }

    public function test_the_role_holders_are_cut_the_same_way(): void
    {
        User::factory()->create(['full_name' => 'מש״ק בדיקה', 'personal_number' => '5551003', 'unit_id' => 1])
            ->assignRole(RoleEnum::VICE_APPROVER->toSpatieRoleName());
        User::factory()->create(['full_name' => 'מפקד בדיקה', 'personal_number' => '5551004', 'unit_id' => 2])
            ->assignRole(RoleEnum::APPROVER->toSpatieRoleName());

        $base = '/api/bookings-admin-management/get-approvers';
        $this->assertContains('מש״ק בדיקה', $this->names("{$base}?roles=vice_approver"));
        $this->assertNotContains('מפקד בדיקה', $this->names("{$base}?roles=vice_approver"));
        $this->assertSame(['מפקד בדיקה'], array_values(array_intersect($this->names("{$base}?unit_id=2"), ['מש״ק בדיקה', 'מפקד בדיקה'])));
    }
}
