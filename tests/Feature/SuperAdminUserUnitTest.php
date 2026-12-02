<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Enums\UnitEnum;
use App\Models\Department;
use App\Models\User;
use Spatie\Permission\PermissionRegistrar;

class SuperAdminUserUnitTest extends ManagementTestCase
{
    private const SUPER = '/api/bookings-super-admin-management';

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function uuidOf(string $personalNumber): string
    {
        return User::where('personal_number', $personalNumber)->firstOrFail()->uuid;
    }

    private function department(int $unitId, string $name = 'לוגיסטיקה'): Department
    {
        return Department::create(['unit_id' => $unitId, 'name' => $name, 'is_active' => true]);
    }

    public function test_the_screen_carries_the_unit_department_cascade_for_the_super_admin(): void
    {
        $this->department(UnitEnum::N->value, 'מחלקה בנ');

        $data = $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/get-admin-permissions/' . $this->uuidOf(self::ADMIN))
            ->assertOk()->json('data');

        $this->assertTrue($data['can_edit_unit']);
        $this->assertSame(UnitEnum::H->value, $data['user']['unit_id']);
        $this->assertNotEmpty($data['units']);

        $unitN = collect($data['units'])->firstWhere('id', UnitEnum::N->value);
        $this->assertNotNull($unitN);
        $this->assertContains('מחלקה בנ', collect($unitN['departments'])->pluck('name')->all());
    }

    public function test_super_admin_moves_a_user_to_another_unit(): void
    {
        $uuid = $this->uuidOf(self::ADMIN);

        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/users/' . $uuid . '/unit', [
            'unit_id' => UnitEnum::N->value,
            'department_id' => null,
        ])->assertOk()->assertJsonPath('data.unit_id', UnitEnum::N->value);

        $user = User::where('uuid', $uuid)->firstOrFail();
        $this->assertSame(UnitEnum::N->value, (int) $user->unit_id);
        $this->assertNull($user->department_id);
        $this->assertFalse((bool) $user->is_exported_role, 'the move must re-flag the person for the mobile export');
    }

    public function test_the_department_must_belong_to_the_chosen_unit(): void
    {
        $departmentOfN = $this->department(UnitEnum::N->value);

        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/users/' . $this->uuidOf(self::ADMIN) . '/unit', [
            'unit_id' => UnitEnum::H->value,
            'department_id' => $departmentOfN->id,
        ])->assertStatus(422);
    }

    public function test_a_department_of_the_chosen_unit_is_accepted(): void
    {
        $uuid = $this->uuidOf(self::ADMIN);
        $departmentOfN = $this->department(UnitEnum::N->value);

        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/users/' . $uuid . '/unit', [
            'unit_id' => UnitEnum::N->value,
            'department_id' => $departmentOfN->id,
        ])->assertOk();

        $user = User::where('uuid', $uuid)->firstOrFail();
        $this->assertSame(UnitEnum::N->value, (int) $user->unit_id);
        $this->assertSame($departmentOfN->id, (int) $user->department_id);
    }

    public function test_an_admin_may_not_change_a_unit(): void
    {
        $this->as(self::ADMIN)->putJson(self::SUPER . '/users/' . $this->uuidOf(self::APPROVER) . '/unit', [
            'unit_id' => UnitEnum::N->value,
            'department_id' => null,
        ])->assertForbidden();
    }
}
