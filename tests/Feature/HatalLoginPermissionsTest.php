<?php

namespace Tests\Feature;

use App\Enums\PermissionEnum;
use App\Models\Unit;
use App\Models\UnitHasBookingType;
use App\Models\User;
use App\Services\UserService;
use Spatie\Permission\Models\Permission;

/**
 * A login hands out the ביטחון מידע (14-16) and תקשוב (20-26) requester permissions on its own only to a person of
 * חט"ל - the unit linked to Vatican's "חט"ל 99". A person of another unit gets the rest of their unit's types, and
 * whatever a super admin gave them by hand stays.
 */
class HatalLoginPermissionsTest extends ManagementTestCase
{
    private const ICT = 20;
    // 15: an infosec type a plain user opens (14, the clearance grant, is the קב"ט's)
    private const INFOSEC = 15;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.vatican.hatal_unit_name' => 'חט"ל 99']);
        Unit::withVatican()->whereKey(1)->update(['vatican_id' => '9001', 'vatican_name' => 'חט״ל 99', 'is_active' => true]);
        // the other unit takes the same types, so only the חט"ל rule can keep them away
        foreach ([1, self::ICT, self::INFOSEC] as $typeId) {
            UnitHasBookingType::query()->firstOrCreate(['unit_id' => 2, 'booking_type_id' => $typeId]);
            UnitHasBookingType::query()->firstOrCreate(['unit_id' => 1, 'booking_type_id' => $typeId]);
        }
    }

    private function loginOf(int $unitId, string $number): User
    {
        $user = User::factory()->create(['personal_number' => $number, 'unit_id' => $unitId]);
        $user->roles()->detach();
        $user->permissions()->detach();
        $this->postJson('/api/login', ['personal_number' => $number])->assertCreated();

        return $user->fresh();
    }

    private function holds(User $user, int $typeId): bool
    {
        return $user->getAllPermissions()->pluck('name')->contains(PermissionEnum::USER->keyForId($typeId));
    }

    public function test_a_person_of_hatal_gets_infosec_and_ict_on_the_first_login(): void
    {
        $user = $this->loginOf(1, '7100001');

        $this->assertTrue($this->holds($user, self::INFOSEC));
        $this->assertTrue($this->holds($user, self::ICT));
    }

    public function test_a_person_of_another_unit_gets_neither_but_keeps_the_other_types(): void
    {
        $user = $this->loginOf(2, '7100002');

        $this->assertFalse($this->holds($user, self::INFOSEC));
        $this->assertFalse($this->holds($user, self::ICT));
        $this->assertTrue($user->hasRole('user'));
    }

    public function test_what_a_super_admin_gave_by_hand_stays(): void
    {
        $user = User::factory()->create(['personal_number' => '7100003', 'unit_id' => 2]);
        $user->givePermissionTo(Permission::query()->where('name', PermissionEnum::USER->keyForId(self::ICT))->firstOrFail());

        $this->postJson('/api/login', ['personal_number' => '7100003'])->assertCreated();

        $this->assertTrue($this->holds($user->fresh(), self::ICT));
    }

    public function test_the_adfs_login_gives_ict_to_hatal_only(): void
    {
        $service = app(UserService::class);
        $inside = User::factory()->create(['personal_number' => '7100004', 'personal_id' => '123456782', 'full_name' => 'א ב', 'unit_id' => 1]);
        $outside = User::factory()->create(['personal_number' => '7100005', 'personal_id' => '123456790', 'full_name' => 'ג ד', 'unit_id' => 2]);

        $service->findForAdfsLogin('7100004');
        $service->findForAdfsLogin('7100005');

        $this->assertTrue($this->holds($inside->fresh(), self::ICT));
        $this->assertFalse($this->holds($outside->fresh(), self::ICT));
    }

    public function test_without_a_linked_hatal_nobody_gets_them_automatically(): void
    {
        Unit::withVatican()->whereKey(1)->update(['vatican_name' => 'שם אחר 1']);

        $user = $this->loginOf(1, '7100006');

        $this->assertFalse($this->holds($user, self::ICT));
    }
}
