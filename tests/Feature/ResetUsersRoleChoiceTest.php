<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\BookingTypeHasRole;
use App\Models\User;
use Database\Seeders\ProdSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * users:reset --role takes the role by its id as it always has, and now by its name as well - nobody carries in
 * their head that the commander of תקשוב is 152. The list it prints and checks against is the enum itself, so it
 * cannot fall behind the roles the system has: that is how the two system commanders came to be missing from it.
 */
class ResetUsersRoleChoiceTest extends TestCase
{
    use RefreshDatabase;

    private const PERSONAL_ID = '311111111';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ProdSeeder::class);
    }

    private function person(): User
    {
        return User::factory()->create(['personal_number' => '3000777', 'personal_id' => self::PERSONAL_ID]);
    }

    private function reset(string $role): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('users:reset', ['--personalId' => self::PERSONAL_ID, '--role' => $role]);
    }

    /** The permissions the role is supposed to come with, read where the seeder reads them. @return array<int, string> */
    private function expectedPermissions(RoleEnum $role): array
    {
        return BookingTypeHasRole::where('role_id', $role->value)
            ->pluck('booking_type_id')
            ->map(fn ($id): string => $role->toPermissionEnum()->keyForId((int) $id))
            ->all();
    }

    private function assertHolds(User $user, RoleEnum $role): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = $user->fresh();

        $this->assertContains($role->toSpatieRoleName(), $user->getRoleNames()->all());

        $expected = $this->expectedPermissions($role);
        $this->assertNotEmpty($expected, "{$role->name} is linked to booking types, so there is something to grant");

        foreach ($expected as $permission) {
            $this->assertTrue($user->hasDirectPermission($permission), "{$role->name} holds {$permission}");
        }
    }

    //----------------------------- The two system commanders ----------------//

    public function test_the_commander_of_ict_can_be_chosen_by_name(): void
    {
        $user = $this->person();

        $this->reset('ADMIN_ICT')->assertSuccessful();

        $this->assertHolds($user, RoleEnum::ADMIN_ICT);
    }

    public function test_the_commander_of_infosec_can_be_chosen_by_name(): void
    {
        $user = $this->person();

        $this->reset('ADMIN_INFOSEC')->assertSuccessful();

        $this->assertHolds($user, RoleEnum::ADMIN_INFOSEC);
    }

    public function test_the_name_may_be_written_the_way_the_rest_of_the_system_writes_it(): void
    {
        $user = $this->person();

        // "admin_ict" is the name the role carries in the permissions table.
        $this->reset('admin_ict')->assertSuccessful();

        $this->assertHolds($user, RoleEnum::ADMIN_ICT);
    }

    //----------------------------- What must not change ---------------------//

    public function test_the_id_still_works_as_it_always_did(): void
    {
        $user = $this->person();

        $this->reset((string) RoleEnum::ADMIN_ICT->value)->assertSuccessful();

        $this->assertHolds($user, RoleEnum::ADMIN_ICT);
    }

    public function test_every_role_of_the_enum_can_be_named(): void
    {
        foreach (RoleEnum::cases() as $role) {
            $user = User::factory()->create(['personal_number' => '31' . $role->value, 'personal_id' => '4' . str_pad((string) $role->value, 8, '0', STR_PAD_LEFT)]);

            $this->artisan('users:reset', ['--personalId' => $user->personal_id, '--role' => $role->name])->assertSuccessful();

            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $this->assertContains($role->toSpatieRoleName(), $user->fresh()->getRoleNames()->all(), "{$role->name} was assigned by its name");
        }
    }

    public function test_a_name_that_is_not_a_role_is_refused_and_the_real_ones_are_shown(): void
    {
        $user = $this->person();

        $this->artisan('users:reset', ['--personalId' => self::PERSONAL_ID, '--role' => 'COMMANDER_OF_EVERYTHING'])
            ->expectsOutputToContain('Invalid --role value')
            ->assertFailed();

        $this->assertSame([], $user->fresh()->getRoleNames()->all(), 'nothing was assigned');
    }

    public function test_the_list_names_every_role_there_is(): void
    {
        foreach (RoleEnum::cases() as $role) {
            $this->artisan('users:reset', ['--roles' => true])
                ->expectsOutputToContain($role->name)
                ->assertSuccessful();
        }
    }
}
