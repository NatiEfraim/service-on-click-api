<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Enums\StatusBookingEnum;
use App\Enums\UnitEnum;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Department;
use App\Models\User;
use App\Services\OpenBookingCancellationService;
use App\Services\UserService;
use Spatie\Permission\PermissionRegistrar;

class SuperAdminUserUnitTest extends ManagementTestCase
{
    private const SUPER = '/api/bookings-super-admin-management';

    protected function setUp(): void
    {
        parent::setUp();

        $this->readyUnits(UnitEnum::H->value, UnitEnum::N->value);
    }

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

    private function request(int $serial, User $owner, int $unitId, StatusBookingEnum $status = StatusBookingEnum::RECEIVED): Booking
    {
        return Booking::create(['serial_number' => $serial, 'unit_id' => $unitId, 'booking_type_id' => 2, 'user_id' => $owner->id,
            'status_id' => $status->value, 'ext_status_id' => $status->value, 'status_source' => 'external', 'status_changed_at' => now(), 'version' => 1, 'is_status_exported' => true]);
    }

    /** The same rule as when Vatican moves somebody (2026-12-28), but the roles stay: the super admin decides about them on the screen. */
    public function test_the_open_requests_are_canceled_with_the_move(): void
    {
        $user = User::where('personal_number', self::ADMIN)->firstOrFail();
        $roles = $user->getRoleNames()->all();
        $open = $this->request(8800001, $user, UnitEnum::H->value);
        $approved = $this->request(8800002, $user, UnitEnum::H->value, StatusBookingEnum::APPROVED);
        $closed = $this->request(8800003, $user, UnitEnum::H->value, StatusBookingEnum::COMPLETED);

        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/users/{$user->uuid}/unit", ['unit_id' => UnitEnum::N->value, 'department_id' => null])
            ->assertOk()->assertJsonPath('data.canceled_bookings', 2);

        foreach ([$open, $approved] as $booking) {
            $this->assertSame([StatusBookingEnum::CANCELED_BY_USER->value, false], [(int) $booking->fresh()->status_id, (bool) $booking->fresh()->is_status_exported]);
            $this->assertSame([OpenBookingCancellationService::MOVED_BOOKING_COMMENT], $booking->comments()->where('user_id', $user->id)->pluck('comment')->all());
        }

        $this->assertSame(StatusBookingEnum::COMPLETED->value, (int) $closed->fresh()->status_id);
        $this->assertSame($roles, $user->fresh()->getRoleNames()->all(), 'the roles stay');
        $this->assertSame([8800001, 8800002], AuditLog::query()->where('action', 'user.unit.change')->where('entity_id', $user->actorId())->sole()->after['canceled_bookings']);
    }

    public function test_another_department_or_a_first_unit_cancels_nothing(): void
    {
        $user = User::where('personal_number', self::ADMIN)->firstOrFail();
        $request = $this->request(8800001, $user, UnitEnum::H->value);
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/users/{$user->uuid}/unit", ['unit_id' => UnitEnum::H->value, 'department_id' => $this->department(UnitEnum::H->value, 'מחלקה חדשה')->id])
            ->assertOk()->assertJsonPath('data.canceled_bookings', 0);

        $newcomer = User::factory()->create(['personal_number' => '7900001', 'unit_id' => null]);
        $theirs = $this->request(8800002, $newcomer, UnitEnum::H->value);
        $this->putJson(self::SUPER . "/users/{$newcomer->uuid}/unit", ['unit_id' => UnitEnum::N->value, 'department_id' => null])
            ->assertOk()->assertJsonPath('data.canceled_bookings', 0);

        $this->assertSame([1, 1], [(int) $request->fresh()->status_id, (int) $theirs->fresh()->status_id]);
    }

    /** 2026-12-30: with another unit, and also with the first one, a person may open requests in the domains of that unit. */
    public function test_the_first_unit_gives_the_right_to_open_requests(): void
    {
        $newcomer = User::factory()->create(['personal_number' => '7900002', 'unit_id' => null]);
        $rights = fn (): array => $newcomer->fresh()->getAllPermissions()->pluck('name')->all();
        $this->assertSame([], $rights());

        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/users/{$newcomer->uuid}/unit", ['unit_id' => UnitEnum::H->value, 'department_id' => null])->assertOk();

        $this->assertEqualsCanonicalizing(
            array_map(fn (int $id): string => "user_{$id}", app(UserService::class)->requesterBookingTypeIdsOfUnit(UnitEnum::H->value)),
            $rights(),
        );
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
