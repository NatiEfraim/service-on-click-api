<?php

namespace Tests\Feature;

use App\Enums\DepartmentEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Department;
use App\Models\UnitHasBookingType;
use App\Models\User;
use App\Services\UsersExportService;
use App\Support\AccessScope;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;

/**
 * רמ"ד תו"ב on every camp type (his request of 2026-12-31): role 9, control_officer_<type>, on the seven types where nobody waits for the officer's
 * answer. The officer sees the requests of the own department and changes nothing. On transportation (8) and the food of outside (10) the officer has the
 * roles 6 and 7 as before, with a station of their own. The department is a must, and one of the six the application knows.
 */
class ControlOfficerRoleTest extends ManagementTestCase
{
    private const BASE = '/api/bookings-approver-management';

    private const ADMIN_BASE = '/api/bookings-admin-management';

    private const OFFICER = '1000040';

    private const MINE = 2;

    private const OTHER = 3;

    private const TYPES = [1, 2, 3, 4, 5, 11, 13];

    private int $serial = 700900000;

    protected function setUp(): void
    {
        parent::setUp();

        Booking::query()->delete();
    }

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function officer(array $more = [], array $attributes = []): User
    {
        $user = User::factory()->create($attributes + ['personal_number' => self::OFFICER, 'personal_id' => '300000046', 'phone' => '0501234567', 'unit_id' => 1, 'department_id' => self::MINE]);

        foreach ([...array_map(fn (int $type): string => "control_officer_{$type}", self::TYPES), ...$more] as $name) {
            $user->assignRole(PermissionEnum::parsePermissionName($name)['permission']->toRoleEnum()->value);
            $user->givePermissionTo($name);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    private function booking(int $typeId, ?int $departmentId, int $statusId = 1): Booking
    {
        return Booking::create([
            'serial_number' => ++$this->serial,
            'unit_id' => 1,
            'booking_type_id' => $typeId,
            'user_id' => User::where('personal_number', self::PLAIN_USER)->value('id'),
            'department_id' => $departmentId,
            'status_id' => $statusId,
            'ext_status_id' => $statusId,
            'status_source' => 'external',
            'status_changed_at' => now(),
            'version' => 1,
        ]);
    }

    /** @return array<int, int> the serial numbers in this person's list */
    private function seen(string $person): array
    {
        return collect($this->as($person)->getJson(self::BASE . '/bookings?per_page=200')->assertOk()->json('data'))->pluck('serial_number')->map(fn ($serial): int => (int) $serial)->sort()->values()->all();
    }

    private function me(string $person): array
    {
        return $this->as($person)->getJson(self::BASE . '/me')->assertOk()->json('data');
    }

    //----------------------------- What the officer sees ----------------------//

    public function test_the_officer_sees_every_request_of_the_own_department_and_no_other(): void
    {
        $this->officer();
        $mine = [];

        foreach (self::TYPES as $typeId) {
            foreach ([1, $typeId === 5 ? 11 : 3, $typeId === 5 ? 12 : 4] as $statusId) {
                $mine[] = $this->booking($typeId, self::MINE, $statusId);
            }

            $this->booking($typeId, self::OTHER);
            $this->booking($typeId, null);
        }

        $this->booking(8, self::MINE);
        $this->booking(10, self::MINE);

        $this->assertSame(array_map(fn (Booking $booking): int => (int) $booking->serial_number, $mine), $this->seen(self::OFFICER), 'whatever the status, and nothing without a department');
    }

    public function test_a_request_of_another_department_does_not_open_and_one_of_the_own_does(): void
    {
        $this->officer();
        $mine = $this->booking(1, self::MINE);

        $this->as(self::OFFICER)->getJson(self::BASE . "/bookings/{$mine->serial_number}")->assertOk()->assertJsonPath('data.actions', [])->assertJsonPath('data.department_id', self::MINE);
        $this->postJson(self::BASE . "/bookings/{$mine->serial_number}/seen")->assertOk();

        foreach ([$this->booking(1, self::OTHER), $this->booking(1, null), $this->booking(10, self::MINE)] as $notMine) {
            $this->as(self::OFFICER)->getJson(self::BASE . "/bookings/{$notMine->serial_number}")->assertNotFound();
        }
    }

    public function test_the_officer_changes_nothing(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class); // more than the requests of one minute
        $this->officer();

        foreach (self::TYPES as $typeId) {
            $booking = $this->booking($typeId, self::MINE);
            $before = $booking->fresh()->getAttributes();
            $url = self::BASE . "/bookings/{$booking->serial_number}";

            foreach ([2, 3, 4, 5, 7, 11, 12, 15, 16, 17, 18, 19] as $statusId) {
                $this->as(self::OFFICER)->postJson("{$url}/status", ['status_id' => $statusId, 'version' => 1, 'comment' => 'סיבה'])->assertStatus(403);
            }

            $this->putJson("{$url}/values", ['values' => ['4' => '2030-01-07'], 'version' => 1])->assertStatus(403);
            $this->putJson("{$url}/handler", ['handler_uuid' => null, 'version' => 1])->assertStatus(403);
            $this->putJson("{$url}/supplier-details", ['values' => ['reference_number' => '1'], 'version' => 1])->assertClientError();
            $this->getJson(self::BASE . "/settings/1/{$typeId}")->assertForbidden();

            $this->assertSame($before, $booking->fresh()->getAttributes(), "type {$typeId}");
        }

        foreach (['/targets', '/home', '/reports', '/get-approvers', '/bookings-report'] as $page) {
            $this->as(self::OFFICER)->getJson(self::ADMIN_BASE . $page)->assertForbidden();
        }
    }

    public function test_the_site_is_told_that_this_person_only_looks(): void
    {
        $this->officer();
        $me = $this->me(self::OFFICER);

        $this->assertSame(self::TYPES, collect($me['viewed_booking_types'])->sort()->values()->all());
        $this->assertSame(self::TYPES, collect($me['managed_booking_types'])->sort()->values()->all());
        $this->assertSame(self::TYPES, collect($me['dashboard_booking_types'])->sort()->values()->all());
        $this->assertFalse($me['is_handler_only']);
        $this->assertSame([], array_values(array_intersect(array_keys(array_filter($me['capabilities'])), ['reports.view', 'users.manage', 'targets.manage', 'audit.view', 'sync.view'])));
        $this->assertTrue($me['capabilities']['dashboard.view']);

        foreach ([self::APPROVER, self::VICE_APPROVER, self::ADMIN, self::SUPER_ADMIN] as $person) {
            $this->assertSame([], $this->me($person)['viewed_booking_types'], $person);
        }
    }

    public function test_the_main_screen_counts_only_the_requests_of_the_own_department(): void
    {
        $this->officer();
        $this->booking(1, self::MINE);
        $this->booking(1, self::OTHER);
        $this->booking(2, null);

        $total = fn (string $person): int => count($this->as($person)->getJson(self::BASE . '/bookings?per_page=200')->assertOk()->json('data'));
        $this->assertSame([1, 3], [$total(self::OFFICER), $total(self::ADMIN)]);

        $statistics = json_encode($this->as(self::OFFICER)->getJson(self::BASE . '/statistics')->assertOk()->json('data'));
        $everybodys = json_encode($this->as(self::ADMIN)->getJson(self::BASE . '/statistics')->assertOk()->json('data'));
        $this->assertNotSame($everybodys, $statistics);
    }

    /** Another role on the same type is what counts there: a vice approver who is also the officer goes on working. */
    public function test_a_role_that_works_on_the_type_stands_above_the_one_that_only_looks(): void
    {
        $this->officer(['vice_approver_2', 'approver_3', 'transportation_control_officer_8']);
        $elsewhere = $this->booking(2, self::OTHER);
        $approved = $this->booking(3, null);
        $car = $this->booking(1, self::OTHER);

        $this->assertSame([1, 4, 5, 11, 13], collect($this->me(self::OFFICER)['viewed_booking_types'])->sort()->values()->all());
        $this->assertSame([(int) $elsewhere->serial_number, (int) $approved->serial_number], $this->seen(self::OFFICER));
        $this->as(self::OFFICER)->postJson(self::BASE . "/bookings/{$elsewhere->serial_number}/status", ['status_id' => 3, 'version' => 1])->assertOk();
        $this->as(self::OFFICER)->postJson(self::BASE . "/bookings/{$car->serial_number}/status", ['status_id' => 3, 'version' => 1])->assertNotFound();
    }

    public function test_a_barber_who_is_also_the_officer_answers_the_appointments_of_everybody(): void
    {
        $this->officer(['barber_5']);
        $elsewhere = $this->booking(5, self::OTHER);

        $this->assertSame([(int) $elsewhere->serial_number], $this->seen(self::OFFICER));
        $this->as(self::OFFICER)->getJson(self::BASE . "/bookings/{$elsewhere->serial_number}")->assertOk();
        $this->postJson(self::BASE . "/bookings/{$elsewhere->serial_number}/status", ['status_id' => 11, 'version' => 1])->assertOk();
    }

    public function test_the_right_to_look_gives_no_right_to_order(): void
    {
        $officer = $this->officer();
        $this->assertNotContains(1, collect($this->as(self::OFFICER)->getJson('/api/requester/catalog')->assertOk()->json('data'))->flatten()->filter(fn ($value): bool => is_int($value))->all());
        $this->assertSame([], $officer->getDirectPermissions()->pluck('name')->filter(fn (string $name): bool => str_starts_with($name, 'user_'))->all());
    }

    //----------------------------- Giving and taking the role ------------------//

    private function give(string $actor, string $uuid, array $flags, ?int $departmentId = null): TestResponse
    {
        return $this->as($actor)->postJson(self::ADMIN_BASE . '/assign-approver-role', [
            'uuid' => $uuid,
            'role_assignments' => array_map(fn (int $typeId, bool $given): array => ['booking_type_id' => $typeId, 'is_approver' => false, 'is_vice_approver' => false, 'is_control_officer' => $given], array_keys($flags), $flags),
        ] + ($departmentId === null ? [] : ['department_id' => $departmentId]));
    }

    public function test_the_role_is_given_only_with_a_department_the_application_knows(): void
    {
        $person = User::where('personal_number', self::PLAIN_USER)->firstOrFail();
        $ofTheWebsite = Department::create(['unit_id' => 1, 'name' => 'לוגיסטיקה', 'is_active' => true]);

        $this->give(self::SUPER_ADMIN, $person->uuid, [1 => true])->assertUnprocessable();
        $this->give(self::SUPER_ADMIN, $person->uuid, [1 => true], $ofTheWebsite->id)->assertUnprocessable();
        $this->assertFalse($person->fresh()->hasDirectPermission('control_officer_1'));

        $this->give(self::SUPER_ADMIN, $person->uuid, [1 => true, 11 => true], DepartmentEnum::LID->value)->assertOk();
        $person = $person->fresh();
        $this->assertTrue($person->hasRole('control_officer'));
        $this->assertSame(['control_officer_1', 'control_officer_11'], $person->getDirectPermissions()->pluck('name')->filter(fn (string $name): bool => str_starts_with($name, 'control_'))->sort()->values()->all());
        $this->assertSame([DepartmentEnum::LID->value, false], [(int) $person->department_id, (bool) $person->is_exported_role]);

        // The commander of the camp gives it too, to who has a department already, and takes it back.
        $this->give(self::ADMIN, $person->uuid, [1 => false, 2 => true])->assertOk();
        $this->assertSame(['control_officer_11', 'control_officer_2'], $person->fresh()->getDirectPermissions()->pluck('name')->filter(fn (string $name): bool => str_starts_with($name, 'control_'))->sort()->values()->all());

        $this->give(self::ADMIN, $person->uuid, [2 => false, 11 => false])->assertOk();
        $this->assertFalse($person->fresh()->hasRole('control_officer'), 'the last one takes the role away');
    }

    public function test_who_holds_it_never_stays_without_a_department_until_the_last_one_is_taken(): void
    {
        $officer = $this->officer();
        $leave = fn (?int $departmentId): TestResponse => $this->as(self::SUPER_ADMIN)->putJson(self::ADMIN_BASE . "/users/{$officer->uuid}/department", ['department_id' => $departmentId]);

        $leave(null)->assertUnprocessable();
        $this->assertSame(self::MINE, (int) $officer->fresh()->department_id);
        $leave(self::OTHER)->assertOk();
        $this->assertSame(self::OTHER, (int) $officer->fresh()->department_id);

        $this->give(self::SUPER_ADMIN, $officer->uuid, array_fill_keys(self::TYPES, false))->assertOk();
        $leave(null)->assertOk();
    }

    public function test_the_role_does_not_exist_on_the_two_types_that_have_an_officer_of_their_own(): void
    {
        $person = User::where('personal_number', self::PLAIN_USER)->firstOrFail();
        $person->update(['department_id' => self::MINE]);

        foreach ([8, 10] as $typeId) {
            $this->give(self::SUPER_ADMIN, $person->uuid, [$typeId => true]);
        }

        $this->assertSame([], $person->fresh()->getDirectPermissions()->pluck('name')->filter(fn (string $name): bool => str_contains($name, 'control_officer'))->all());
        $this->assertSame(RoleEnum::TRANSPORTATION_CONTROL_OFFICER, RoleEnum::controlOfficerRoleForBookingType(8));
        $this->assertSame(RoleEnum::OUT_UNIT_FOOD_CONTROL_OFFICER, RoleEnum::controlOfficerRoleForBookingType(10));
        $this->assertSame(RoleEnum::CONTROL_OFFICER, RoleEnum::controlOfficerRoleForBookingType(11));
        $this->assertNull(RoleEnum::controlOfficerRoleForBookingType(15));
    }

    public function test_the_officer_is_named_among_the_people_of_the_type_and_in_the_list_of_roles(): void
    {
        $officer = $this->officer();

        $managers = collect($this->as(self::ADMIN)->getJson(self::BASE . '/settings/1/11')->assertOk()->json('data.managers'));
        $this->assertSame(['control_officer'], $managers->firstWhere('full_name', $officer->full_name)['roles']);

        $row = collect($this->as(self::ADMIN)->getJson(self::ADMIN_BASE . '/get-approvers?identifier=' . self::OFFICER)->assertOk()->json('data'))->firstWhere('uuid', $officer->uuid);
        $this->assertEqualsCanonicalizing(array_map(fn (int $typeId): array => ['control_officer', $typeId], self::TYPES), array_map(fn (array $held): array => [$held['role'], $held['booking_type_id']], $row['permissions']));
    }

    public function test_the_users_file_carries_role_9_with_its_types(): void
    {
        $officer = $this->officer(['transportation_control_officer_8', 'user_1']);
        $row = collect(app(UsersExportService::class)->payload())->firstWhere('personal_id', $officer->personal_id);

        $this->assertEquals([5 => [1], 6 => [8], 9 => self::TYPES], collect($row['booking_type_roles'])->pluck('booking_type_ids', 'role_id')->all());
        $this->assertSame(self::MINE, $row['department_id']);
    }

    //----------------------------- A server that is already running ------------//

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_31_100000_add_the_control_officer_role.php');
    }

    private function stored(): array
    {
        return [
            DB::table('roles')->orderBy('id')->get(['id', 'name', 'display_name', 'guard_name'])->map(fn (object $row): array => (array) $row)->all(),
            DB::table('booking_type_has_roles')->orderBy('booking_type_id')->orderBy('role_id')->get(['booking_type_id', 'role_id'])->map(fn (object $row): array => array_map('intval', (array) $row))->all(),
            DB::table('permissions')->orderBy('name')->get(['name', 'display_name', 'guard_name'])->map(fn (object $row): array => (array) $row)->all(),
        ];
    }

    public function test_the_migration_adds_what_the_seeders_add_and_takes_it_back(): void
    {
        $seeded = $this->stored();
        $officer = $this->officer(['vice_approver_1']);

        $this->migration()->down();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertDatabaseMissing('roles', ['name' => 'control_officer']);
        $this->assertSame(0, DB::table('permissions')->where('name', 'like', 'control_officer_%')->count());
        $this->assertSame(0, DB::table('booking_type_has_roles')->where('role_id', 9)->count());
        $this->assertSame(['vice_approver_1'], $officer->fresh()->getDirectPermissions()->pluck('name')->all(), 'the other roles stay');

        $this->migration()->up();
        $this->assertSame($seeded, $this->stored());

        $this->migration()->up();
        $this->assertSame($seeded, $this->stored(), 'a second run changes nothing');
    }

    /** Whoever is רמ"ד תו"ב of the transport or of the food of outside today is the officer of the other domains of their unit too. */
    public function test_the_migration_gives_the_role_to_the_officers_of_today(): void
    {
        $this->migration()->down();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $person = function (string $number, string $permission, array $attributes = []): User {
            $user = User::factory()->create($attributes + ['personal_number' => $number, 'unit_id' => 1, 'department_id' => self::MINE]);
            $user->assignRole(PermissionEnum::parsePermissionName($permission)['permission']->toRoleEnum()->value);
            $user->givePermissionTo($permission);

            return $user;
        };
        $ofTheWebsite = Department::create(['unit_id' => 1, 'name' => 'לוגיסטיקה', 'is_active' => true]);
        UnitHasBookingType::query()->create(['unit_id' => 2, 'booking_type_id' => 2]);
        UnitHasBookingType::query()->create(['unit_id' => 2, 'booking_type_id' => 10]);

        $transport = $person('1000041', 'transportation_control_officer_8');
        $food = $person('1000042', 'out_unit_food_control_officer_10');
        $elsewhere = $person('1000043', 'out_unit_food_control_officer_10', ['unit_id' => 2]);
        $left = $person('1000044', 'transportation_control_officer_8', ['is_deleted' => true]);
        $noDepartment = $person('1000045', 'transportation_control_officer_8', ['department_id' => null]);
        $notShared = $person('1000046', 'transportation_control_officer_8', ['department_id' => $ofTheWebsite->id]);
        $approver = $person('1000047', 'approver_2');

        $this->migration()->up();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $given = fn (User $user): array => $user->fresh()->getDirectPermissions()->pluck('name')->filter(fn (string $name): bool => str_starts_with($name, 'control_officer_'))->map(fn (string $name): int => (int) substr($name, 16))->sort()->values()->all();
        $this->assertSame([self::TYPES, self::TYPES], [$given($transport), $given($food)]);
        $this->assertSame([2], $given($elsewhere), 'only the domains the unit has');
        $this->assertSame([[], [], [], []], [$given($left), $given($noDepartment), $given($notShared), $given($approver)]);
        $this->assertTrue($transport->fresh()->hasRole('control_officer') && $transport->fresh()->hasRole('transportation_control_officer'));
        $this->assertFalse($approver->fresh()->hasRole('control_officer'));
        $this->assertSame([], $transport->fresh()->getDirectPermissions()->pluck('name')->filter(fn (string $name): bool => str_starts_with($name, 'user_'))->all(), 'it gives no right to order');
        $this->assertSame(0, AuditLog::query()->where('action', 'user.permissions.change')->count());
    }

    /** The application stops giving a right to order to who only manages, so everybody who manages a camp type is sent once more. */
    public function test_the_migration_marks_who_manages_a_camp_type_for_the_next_users_file(): void
    {
        $this->createDomainPeople();
        User::query()->toBase()->update(['in_app' => true, 'is_exported_role' => true]);
        $versions = User::query()->pluck('updated_at', 'personal_number');

        $this->travel(1)->minutes();
        $this->migration()->up();

        $waiting = User::query()->where('is_exported_role', false)->orderBy('personal_number')->pluck('personal_number')->all();
        $this->assertSame([self::ADMIN, self::APPROVER, self::VICE_APPROVER], $waiting, 'not the plain users, not the people of ביטחון מידע');
        $this->assertGreaterThan($versions[self::ADMIN]->getTimestamp(), User::where('personal_number', self::ADMIN)->first()->updated_at->getTimestamp(), 'newer than what the application has');
        $this->assertEquals($versions[self::PLAIN_USER], User::where('personal_number', self::PLAIN_USER)->first()->updated_at);
    }

    public function test_the_migration_waits_for_the_seeders_on_an_empty_database(): void
    {
        DB::table('booking_type_has_roles')->delete();
        DB::table('permissions')->delete();
        DB::table('roles')->delete();

        $this->migration()->up();

        $this->assertSame([0, 0, 0], [DB::table('roles')->count(), DB::table('permissions')->count(), DB::table('booking_type_has_roles')->count()]);
    }

    public function test_the_scope_of_a_super_admin_never_only_looks(): void
    {
        $this->assertSame([], (new AccessScope(User::where('personal_number', self::SUPER_ADMIN)->firstOrFail()))->viewedBookingTypeIds());
    }
}
