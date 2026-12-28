<?php

namespace Tests\Feature;

use App\Models\Unit;
use App\Models\User;
use App\Services\UsersExportService;
use App\Services\VaticanSyncService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

/**
 * A person the Vatican sync marked inactive (is_deleted): the users file sends them as unit_id 9999 + role_id 9999 (unless
 * EXPORT_USERS_DELETED_SIGN=false), and only the super admin still sees them in the people list.
 */
class InactiveUserTest extends ManagementTestCase
{
    private const PERSONAL_ID = '100000007';

    /** Vatican is asked about each person first; here it knows none of them. */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.vatican.url' => 'http://vatican.test', 'services.vatican.token' => 'vatican-secret']);
        Http::fake(['vatican.test/api/systems/login' => Http::response(['access_token' => 'vatican-token']), '*' => Http::response(['message' => 'not found'], 404)]);
    }

    private function markInactive(string $personalNumber, bool $inApp = true): User
    {
        $user = User::where('personal_number', $personalNumber)->firstOrFail();
        $user->forceFill(['personal_id' => self::PERSONAL_ID, 'phone' => '0501234567'])->save();
        User::query()->whereKey($user->id)->update(['in_app' => $inApp, 'is_exported_role' => true]);

        $counts = ['deleted' => 0, 'canceled_bookings' => 0, 'skipped' => 0];
        app(VaticanSyncService::class)->retireSlice([(int) $user->id], $counts, Unit::find(1));
        $this->assertSame(1, $counts['deleted']);

        return $user->fresh();
    }

    private function rowOf(array $rows): ?array
    {
        return collect($rows)->firstWhere('personal_id', self::PERSONAL_ID);
    }

    public function test_an_inactive_person_waits_while_the_sign_is_off(): void
    {
        config(['app.export_json.users_deleted_sign' => false]);

        $user = $this->markInactive(self::OTHER_PLAIN_USER);

        $this->assertTrue($user->is_deleted);
        $this->assertFalse($user->is_exported_role, 'waiting');
        $this->assertNull($this->rowOf(app(UsersExportService::class)->payload()));
    }

    public function test_an_inactive_person_leaves_the_application_once_with_the_9999_sign(): void
    {
        $this->assertTrue(config('app.export_json.users_deleted_sign'), 'on unless a server turns it off');

        $user = $this->markInactive(self::OTHER_PLAIN_USER);
        $waiting = [];
        $row = $this->rowOf(app(UsersExportService::class)->payload($waiting));

        $this->assertSame([
            'personal_id' => self::PERSONAL_ID,
            'phone' => '0501234567',
            'unit_id' => 9999,
            'booking_type_roles' => [['role_id' => 9999, 'booking_type_ids' => [9999]]],
            'department_id' => null,
        ], Arr::except($row, ['created_at', 'updated_at']));
        $this->assertArrayHasKey($user->id, $waiting);

        User::markRolesExported($waiting);

        $this->assertTrue($user->fresh()->is_exported_role);
        $this->assertNull($this->rowOf(app(UsersExportService::class)->payload()), 'sent once');
    }

    public function test_a_person_the_application_never_had_is_not_sent(): void
    {
        config(['app.export_json.users_deleted_sign' => true]);

        $this->markInactive(self::OTHER_PLAIN_USER, inApp: false);

        $this->assertNull($this->rowOf(app(UsersExportService::class)->payload()));
    }

    public function test_the_super_admin_sees_an_inactive_person_who_cannot_be_managed(): void
    {
        $user = $this->markInactive(self::OTHER_PLAIN_USER);

        $rows = $this->actingAsPersonalNumber(self::SUPER_ADMIN)->getJson('/api/users/' . self::OTHER_PLAIN_USER)->assertOk()->json('data');

        $this->assertSame(
            [['uuid' => $user->uuid, 'can_manage' => false, 'is_deleted' => true, 'roles' => [], 'permissions' => []]],
            array_map(fn (array $row): array => Arr::only($row, ['uuid', 'can_manage', 'is_deleted', 'roles', 'permissions']), $rows),
        );
    }

    public function test_an_admin_never_receives_an_inactive_person(): void
    {
        $this->markInactive(self::OTHER_PLAIN_USER);

        $this->actingAsPersonalNumber(self::ADMIN)->getJson('/api/users/' . self::OTHER_PLAIN_USER)->assertOk()->assertJsonCount(0, 'data');
        $this->actingAsPersonalNumber(self::ADMIN)->getJson('/api/users/' . self::PLAIN_USER)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_deleted', false);
    }

    /** @return array<int, string> the personal numbers of every page of a list */
    private function numbersOf(string $path): array
    {
        $numbers = [];
        $page = 1;

        do {
            $answer = $this->getJson($path . (str_contains($path, '?') ? '&' : '?') . 'page=' . $page)->assertOk()->json();
            $numbers = [...$numbers, ...array_column($answer['data'], 'personal_number')];
        } while ($page++ < $answer['meta']['last_page']);

        return $numbers;
    }

    public function test_all_users_keeps_an_inactive_person_only_until_the_users_file_took_them(): void
    {
        $user = $this->markInactive(self::OTHER_PLAIN_USER);
        $this->actingAsPersonalNumber(self::SUPER_ADMIN);

        $this->assertContains(self::OTHER_PLAIN_USER, $this->numbersOf('/api/users'), 'waiting for the users file: still in all users');
        $this->assertSame([self::OTHER_PLAIN_USER], $this->numbersOf('/api/users?inactive=1'));

        User::markRolesExported([$user->id => $user->getRawOriginal('updated_at')]);

        $this->assertNotContains(self::OTHER_PLAIN_USER, $this->numbersOf('/api/users'), 'sent: only in the inactive tab');
        $this->assertContains(self::PLAIN_USER, $this->numbersOf('/api/users'));
        $this->getJson('/api/users/' . self::OTHER_PLAIN_USER . '?inactive=1')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_deleted', true)->assertJsonPath('data.0.is_exported_role', true);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'is_deleted' => true]);
    }

    public function test_the_inactive_tab_lists_only_inactive_people_the_waiting_first(): void
    {
        $sent = $this->markInactive(self::OTHER_PLAIN_USER);
        User::markRolesExported([$sent->id => $sent->getRawOriginal('updated_at')]);
        $waiting = User::where('personal_number', self::NO_ROLE)->firstOrFail();
        $waiting->forceFill(['personal_id' => '100000005', 'phone' => '0501234565'])->save();
        User::query()->whereKey($waiting->id)->update(['in_app' => true]);
        $counts = ['deleted' => 0, 'canceled_bookings' => 0, 'skipped' => 0];
        app(VaticanSyncService::class)->retireSlice([(int) $waiting->id], $counts, Unit::find(1));

        $this->actingAsPersonalNumber(self::SUPER_ADMIN);

        $this->assertSame([self::NO_ROLE, self::OTHER_PLAIN_USER], $this->numbersOf('/api/users?inactive=1'));
    }

    public function test_only_the_super_admin_may_ask_for_the_inactive_tab(): void
    {
        $this->markInactive(self::OTHER_PLAIN_USER);

        $this->actingAsPersonalNumber(self::ADMIN)->getJson('/api/users?inactive=1')->assertForbidden();
    }

    public function test_a_person_the_application_never_had_goes_straight_to_the_inactive_tab(): void
    {
        $user = $this->markInactive(self::OTHER_PLAIN_USER, inApp: false);

        $this->assertTrue($user->is_deleted);
        $this->assertTrue($user->is_exported_role, 'nothing to send to the application');

        $this->actingAsPersonalNumber(self::SUPER_ADMIN);
        $this->assertNotContains(self::OTHER_PLAIN_USER, $this->numbersOf('/api/users'));
        $this->assertSame([self::OTHER_PLAIN_USER], $this->numbersOf('/api/users?inactive=1'));
    }

    public function test_the_users_export_settles_inactive_people_the_application_never_had(): void
    {
        $user = User::where('personal_number', self::OTHER_PLAIN_USER)->firstOrFail();
        User::query()->whereKey($user->id)->update(['is_deleted' => true, 'in_app' => false, 'is_exported_role' => false]);
        $sent = User::where('personal_number', self::PLAIN_USER)->firstOrFail();
        User::query()->whereKey($sent->id)->update(['is_deleted' => true, 'in_app' => true, 'is_exported_role' => false]);

        $this->assertSame(1, app(UsersExportService::class)->settleInactiveNeverSent());

        $this->assertTrue($user->fresh()->is_exported_role);
        $this->assertFalse($sent->fresh()->is_exported_role, 'a person the application has still waits for the sign');
    }
}
