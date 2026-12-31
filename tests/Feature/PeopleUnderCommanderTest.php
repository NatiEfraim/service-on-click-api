<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\BookingTypeHasRole;
use App\Models\Department;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;

/**
 * Who is under whom on the users screens (2026-12-21), and how many there are.
 *
 * The super admin sees everybody. Each of the three commanders sees and changes the people of their own system and those
 * who work in none - a plain requester, a person with no role yet:
 *   ADMIN          APPROVER, VICE_APPROVER (on the camp's types), TRANSPORTATION_ / OUT_UNIT_FOOD_CONTROL_OFFICER
 *   ADMIN_ICT      ICT_HANDLER, and VICE_APPROVER on the תקשוב types - the desk's handler
 *   ADMIN_INFOSEC  INFOSEC_OFFICER, DEPARTMENT_SECURITY_OFFICER, INTERVIEW_COORDINATOR
 *
 * One rule (User::scopeManageableBy()) stands behind the lists and behind every change, so each case here checks both.
 */
class PeopleUnderCommanderTest extends ManagementTestCase
{
    private const ADMIN_BASE = '/api/bookings-admin-management';
    private const SUPER = '/api/bookings-super-admin-management';

    private const ICT_COMMANDER = '1000040';
    private const INFOSEC_COMMANDER = '1000041';

    /** One person per case; the names say what they hold. */
    private const CAMP_APPROVER = '1000050';
    private const CAMP_VICE = '1000051';
    private const TRANSPORT_OFFICER = '1000052';
    private const FOOD_OFFICER = '1000053';
    private const DESK_VICE = '1000054';
    private const OLD_ICT_HANDLER = '1000055';
    private const CAMP_AND_DESK = '1000056';
    private const CAMP_AND_COORDINATOR = '1000057';
    private const OFFICER_AND_APPROVER = '1000058';
    private const OTHER_UNIT = '1000059';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createDomainPeople();
        $this->createPerson(self::ICT_COMMANDER, RoleEnum::ADMIN_ICT);
        $this->createPerson(self::INFOSEC_COMMANDER, RoleEnum::ADMIN_INFOSEC);

        // On the site everybody is a requester too (user_1), whatever else they are.
        $this->person(self::CAMP_APPROVER, [RoleEnum::APPROVER], ['approver_1']);
        $this->person(self::CAMP_VICE, [RoleEnum::VICE_APPROVER], ['vice_approver_1']);
        $this->person(self::TRANSPORT_OFFICER, [RoleEnum::TRANSPORTATION_CONTROL_OFFICER], ['transportation_control_officer_8']);
        $this->person(self::FOOD_OFFICER, [RoleEnum::OUT_UNIT_FOOD_CONTROL_OFFICER], ['out_unit_food_control_officer_10']);
        $this->person(self::DESK_VICE, [RoleEnum::VICE_APPROVER], ['vice_approver_20']);
        $this->person(self::OLD_ICT_HANDLER, [RoleEnum::ICT_HANDLER], []);
        $this->person(self::CAMP_AND_DESK, [RoleEnum::VICE_APPROVER], ['vice_approver_1', 'vice_approver_20']);
        $this->person(self::CAMP_AND_COORDINATOR, [RoleEnum::APPROVER, RoleEnum::INTERVIEW_COORDINATOR], ['approver_1', 'interview_coordinator_14']);
        $this->person(self::OFFICER_AND_APPROVER, [RoleEnum::INFOSEC_OFFICER, RoleEnum::APPROVER], ['infosec_officer_15', 'approver_1']);
        $this->person(self::OTHER_UNIT, [RoleEnum::APPROVER], ['approver_1'], 2);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** @param array<int, RoleEnum> $roles @param array<int, string> $permissions */
    private function person(string $personalNumber, array $roles, array $permissions, int $unitId = 1): User
    {
        $user = User::factory()->create(['personal_number' => $personalNumber, 'unit_id' => $unitId]);
        $user->assignRole(array_map(fn (RoleEnum $role): int => $role->value, [RoleEnum::USER, ...$roles]));
        $user->givePermissionTo(['user_1', ...$permissions]);

        return $user;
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

    /** @return array<int, string> every personal number of a paged list, and the total it names */
    private function all(string $actor, string $path): array
    {
        $numbers = [];
        $page = 1;

        do {
            $answer = $this->as($actor)->getJson($path . (str_contains($path, '?') ? '&' : '?') . 'page=' . $page)->assertOk()->json();
            $numbers = [...$numbers, ...array_map('strval', array_column($answer['data'], 'personal_number'))];
        } while ($page++ < $answer['meta']['last_page']);

        // The total the screen shows is the number of people the list really holds.
        $this->assertSame(count($numbers), $answer['meta']['total'], "total of {$path} for {$actor}");

        return $numbers;
    }

    /** @return array<string, array{0: string, 1: array<int, string>, 2: array<int, string>}> commander, who is under them, who is not */
    public static function commanders(): array
    {
        $plain = [self::PLAIN_USER, self::OTHER_PLAIN_USER, self::NO_ROLE];
        $commanders = [self::SUPER_ADMIN, self::ADMIN, self::ICT_COMMANDER, self::INFOSEC_COMMANDER];

        return [
            'the camp commander' => [
                self::ADMIN,
                [...$plain, self::APPROVER, self::VICE_APPROVER, self::CAMP_APPROVER, self::CAMP_VICE, self::TRANSPORT_OFFICER, self::FOOD_OFFICER, self::CAMP_AND_DESK, self::CAMP_AND_COORDINATOR],
                [...$commanders, self::DESK_VICE, self::OLD_ICT_HANDLER, self::INFOSEC_OFFICER, self::SECURITY_OFFICER, self::INTERVIEW_COORDINATOR, self::OFFICER_AND_APPROVER, self::OTHER_UNIT],
            ],
            'the תקשוב commander' => [
                self::ICT_COMMANDER,
                // The seeded vice approver of the tests holds the role on every type that has it, the desk's too.
                [...$plain, self::VICE_APPROVER, self::DESK_VICE, self::OLD_ICT_HANDLER, self::CAMP_AND_DESK],
                [...$commanders, self::APPROVER, self::CAMP_APPROVER, self::CAMP_VICE, self::TRANSPORT_OFFICER, self::FOOD_OFFICER, self::CAMP_AND_COORDINATOR, self::INFOSEC_OFFICER, self::SECURITY_OFFICER, self::INTERVIEW_COORDINATOR, self::OFFICER_AND_APPROVER, self::OTHER_UNIT],
            ],
            'the ביטחון מידע commander' => [
                self::INFOSEC_COMMANDER,
                [...$plain, self::INFOSEC_OFFICER, self::SECURITY_OFFICER, self::INTERVIEW_COORDINATOR, self::CAMP_AND_COORDINATOR, self::OFFICER_AND_APPROVER],
                [...$commanders, self::APPROVER, self::VICE_APPROVER, self::CAMP_APPROVER, self::CAMP_VICE, self::TRANSPORT_OFFICER, self::FOOD_OFFICER, self::DESK_VICE, self::OLD_ICT_HANDLER, self::CAMP_AND_DESK, self::OTHER_UNIT],
            ],
        ];
    }

    /** @param array<int, string> $under @param array<int, string> $notUnder */
    #[DataProvider('commanders')]
    public function test_a_commander_lists_exactly_the_people_under_them(string $commander, array $under, array $notUnder): void
    {
        $this->assertEqualsCanonicalizing($under, $this->all($commander, '/api/users'));

        // The role holders' tab: of the same people, those who hold a role that is handed out there.
        $holders = $this->all($commander, self::ADMIN_BASE . '/get-approvers');
        $this->assertNotEmpty($holders);
        $this->assertSame([], array_values(array_diff($holders, $under)), 'nobody the users list does not show');

        // Looked up by number, a person who is not under them answers like one who does not exist.
        foreach ($notUnder as $personalNumber) {
            $this->as($commander)->getJson('/api/users/' . $personalNumber)->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
        }
    }

    /** @param array<int, string> $under @param array<int, string> $notUnder */
    #[DataProvider('commanders')]
    public function test_a_commander_changes_exactly_the_people_under_them(string $commander, array $under, array $notUnder): void
    {
        $department = Department::query()->where('unit_id', 1)->orderBy('id')->firstOrFail();
        $isCampCommander = $commander === self::ADMIN;

        foreach ($under as $personalNumber) {
            $uuid = $this->uuidOf($personalNumber);
            $this->as($commander)->getJson(self::ADMIN_BASE . "/get-approver-permissions/{$uuid}")->assertOk();
            // Their roles, and since 2026-12-30 the camp commander their department too; the phone and the rank are the super admin's alone.
            $this->as($commander)->putJson(self::ADMIN_BASE . "/users/{$uuid}/department", ['department_id' => $department->id])->assertStatus($isCampCommander ? 200 : 403);
            $this->as($commander)->putJson(self::ADMIN_BASE . "/users/{$uuid}/details", ['phone' => '0501234567'])->assertForbidden();
            $this->assertSame($isCampCommander ? (int) $department->id : null, User::where('uuid', $uuid)->value('department_id'));
        }

        // A role on a type the commander does lead, so it is the person that is refused and not the type.
        $assignment = [
            self::ADMIN => ['booking_type_id' => 1, 'is_approver' => false, 'is_vice_approver' => true],
            self::ICT_COMMANDER => ['booking_type_id' => 20, 'is_vice_approver' => true],
            self::INFOSEC_COMMANDER => ['booking_type_id' => 15, 'is_infosec_officer' => true],
        ][$commander];

        foreach ($notUnder as $personalNumber) {
            $uuid = $this->uuidOf($personalNumber);
            $before = User::where('uuid', $uuid)->firstOrFail()->getAllPermissions()->pluck('name')->sort()->values()->all();

            $this->as($commander)->getJson(self::ADMIN_BASE . "/get-approver-permissions/{$uuid}")->assertStatus(400);
            $this->as($commander)->putJson(self::ADMIN_BASE . "/users/{$uuid}/department", ['department_id' => $department->id])->assertForbidden();
            $this->as($commander)->putJson(self::ADMIN_BASE . "/users/{$uuid}/details", ['phone' => '0501234567'])->assertForbidden();
            $this->as($commander)->postJson(self::ADMIN_BASE . '/assign-approver-role', ['uuid' => $uuid, 'role_assignments' => [$assignment]])->assertForbidden();

            $after = User::where('uuid', $uuid)->firstOrFail();
            $this->assertNull($after->department_id, "{$commander} moved {$personalNumber}");
            $this->assertSame($before, $after->getAllPermissions()->pluck('name')->sort()->values()->all());
        }
    }

    public function test_a_plain_requester_is_under_all_three_until_one_of_them_gives_them_a_role(): void
    {
        $sees = fn (string $commander): bool => in_array(self::PLAIN_USER, $this->all($commander, '/api/users'), true);

        $this->assertTrue($sees(self::ICT_COMMANDER));

        $this->as(self::ADMIN)->postJson(self::ADMIN_BASE . '/assign-approver-role', [
            'uuid' => $this->uuidOf(self::PLAIN_USER),
            'role_assignments' => [['booking_type_id' => 1, 'is_approver' => false, 'is_vice_approver' => true]],
        ])->assertOk();

        // Now the camp's: the other two no longer see them.
        $this->assertTrue($sees(self::ADMIN));
        $this->assertFalse($sees(self::ICT_COMMANDER));
        $this->assertFalse($sees(self::INFOSEC_COMMANDER));

        // Taken away again, they are a plain requester again.
        $this->as(self::ADMIN)->postJson(self::ADMIN_BASE . '/assign-approver-role', [
            'uuid' => $this->uuidOf(self::PLAIN_USER),
            'role_assignments' => [['booking_type_id' => 1, 'is_approver' => false, 'is_vice_approver' => false]],
        ])->assertOk();

        $this->assertTrue($sees(self::ICT_COMMANDER));
    }

    public function test_the_super_admin_sees_everybody_and_changes_a_super_admins_details_but_never_their_roles(): void
    {
        $peer = User::factory()->create(['personal_number' => '1000060', 'unit_id' => 2]);
        $peer->assignRole(RoleEnum::SUPER_ADMIN->value);
        $this->readyUnits(1);
        $department = Department::query()->where('unit_id', 1)->where('is_active', true)->orderBy('id')->firstOrFail();

        $everybody = User::query()->where('is_deleted', false)->pluck('personal_number')->map(fn ($number): string => (string) $number)->all();
        $this->assertEqualsCanonicalizing($everybody, $this->all(self::SUPER_ADMIN, '/api/users'));
        $this->assertContains('1000060', $this->all(self::SUPER_ADMIN, self::SUPER . '/get-admins'));

        foreach ([$peer->uuid, $this->uuidOf(self::SUPER_ADMIN)] as $uuid) {
            // Their details - phone, rank, unit, department - the super admin changes (2026-12-22)...
            $this->as(self::SUPER_ADMIN)->putJson(self::ADMIN_BASE . "/users/{$uuid}/details", ['phone' => '0501234567'])->assertOk();
            $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/users/{$uuid}/unit", ['unit_id' => 1, 'department_id' => null])->assertOk();
            $this->as(self::SUPER_ADMIN)->putJson(self::ADMIN_BASE . "/users/{$uuid}/department", ['department_id' => $department->id])->assertOk();

            $saved = User::where('uuid', $uuid)->firstOrFail();
            $this->assertSame(['0501234567', 1, (int) $department->id], [$saved->phone, (int) $saved->unit_id, (int) $saved->department_id]);

            // ...their roles and permissions nobody changes.
            $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . "/get-admin-permissions/{$uuid}")->assertStatus(400);
            $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/assign-admin-role', [
                'uuid' => $uuid,
                'role_assignments' => [['booking_type_id' => 1, 'is_admin' => true]],
            ])->assertForbidden();
        }

        $this->assertSame(['super_admin'], $peer->fresh()->getRoleNames()->all());
        $this->assertFalse((bool) $peer->fresh()->is_exported_role, 'a new unit or department goes out in the next users file');

        // A commander sees no super admin, and changes none of their details either.
        $this->as(self::ADMIN)->putJson(self::ADMIN_BASE . "/users/{$peer->uuid}/details", ['phone' => '0507654321'])->assertForbidden();
        $this->as(self::ADMIN)->putJson(self::ADMIN_BASE . "/users/{$peer->uuid}/department", ['department_id' => null])->assertForbidden();
        $this->assertSame('0501234567', $peer->fresh()->phone);
    }

    public function test_a_long_list_names_its_total_on_every_page_and_for_every_search(): void
    {
        User::factory()->count(45)->create(['unit_id' => 1, 'full_name' => 'חייל בדיקה']);

        $total = User::query()->where('is_deleted', false)->count();
        $first = $this->as(self::SUPER_ADMIN)->getJson('/api/users')->assertOk();

        $this->assertCount(20, $first->json('data'));
        $this->assertSame(['total' => $total, 'page' => 1, 'last_page' => (int) ceil($total / 20), 'per_page' => 20], $first->json('meta'));
        $this->as(self::SUPER_ADMIN)->getJson('/api/users?page=2')->assertOk()->assertJsonPath('meta.total', $total)->assertJsonPath('meta.page', 2);
        $this->as(self::SUPER_ADMIN)->getJson('/api/users/' . rawurlencode('חייל בדיקה'))->assertOk()->assertJsonPath('meta.total', 45);
    }

    public function test_a_deleted_person_stays_only_on_the_super_admins_people_list_marked_inactive(): void
    {
        $lists = ['/api/users', self::ADMIN_BASE . '/get-approvers', self::SUPER . '/get-admins'];
        $before = array_map(fn (string $path): int => count($this->all(self::SUPER_ADMIN, $path)), $lists);
        $this->assertContains(self::CAMP_APPROVER, $this->all(self::ADMIN, '/api/users'));

        User::where('personal_number', self::CAMP_APPROVER)->update(['is_deleted' => true]);
        User::where('personal_number', self::ICT_COMMANDER)->update(['is_deleted' => true]);

        $after = array_map(fn (string $path): int => count($this->all(self::SUPER_ADMIN, $path)), $lists);

        // The super admin's people list keeps them, marked inactive; the lists of role holders drop them.
        $this->assertSame([$before[0], $before[1] - 1, $before[2] - 1], $after);
        $row = collect($this->as(self::SUPER_ADMIN)->getJson('/api/users/' . self::CAMP_APPROVER)->assertOk()->json('data'))->firstWhere('personal_number', self::CAMP_APPROVER);
        $this->assertTrue($row['is_deleted']);
        $this->assertFalse($row['can_manage']);

        // Anybody else never receives them.
        $this->assertNotContains(self::CAMP_APPROVER, $this->all(self::ADMIN, '/api/users'));
    }

    public function test_every_row_names_the_unit_and_the_department_of_the_person(): void
    {
        $department = Department::query()->where('unit_id', 1)->orderBy('id')->firstOrFail();
        User::whereIn('personal_number', [self::ADMIN, self::CAMP_APPROVER])->update(['department_id' => $department->id]);

        foreach ([
            ['/api/users/' . self::ADMIN, self::ADMIN],
            [self::SUPER . '/get-admins?identifier=' . self::ADMIN, self::ADMIN],
            [self::ADMIN_BASE . '/get-approvers?identifier=' . self::CAMP_APPROVER, self::CAMP_APPROVER],
        ] as [$path, $personalNumber]) {
            $row = collect($this->as(self::SUPER_ADMIN)->getJson($path)->assertOk()->json('data'))->firstWhere('personal_number', $personalNumber);
            $this->assertSame('חט"ל', $row['unit_name'], $path);
            $this->assertSame($department->name, $row['department_name'], $path);
        }
    }

    public function test_the_map_of_roles_covers_every_role_that_is_handed_out(): void
    {
        $under = array_merge(...array_map(fn (RoleEnum $commander): array => $commander->rolesUnder(), RoleEnum::commanderRoles()));
        $handedOut = BookingTypeHasRole::approverManagementRoleEnums()->all();

        // A new role must be placed under a commander, or nobody but the super admin would ever see its holders.
        $this->assertSame([], array_values(array_udiff($handedOut, $under, fn (RoleEnum $a, RoleEnum $b): int => $a->value <=> $b->value)));
        $this->assertSame([], RoleEnum::APPROVER->rolesUnder(), 'only a commander has people under them');
    }
}
