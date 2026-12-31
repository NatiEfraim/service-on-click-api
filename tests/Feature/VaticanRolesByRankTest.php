<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Rank;
use App\Models\Unit;
use App\Models\UnitHasBookingType;
use App\Models\User;
use App\Models\VaticanSyncRun;
use App\Services\UsersExportService;
use App\Services\VaticanService;
use App\Services\VaticanSyncService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The super admin divides the roles of a unit by GROUPS OF RANKS before its people are pulled from Vatican (his request of
 * 2026-12-31), and a person Vatican lists twice is saved once, with the rank אה"צ (21) when one of the two is that rank.
 * Without groups a pull is exactly what it was, and so is the night.
 */
class VaticanRolesByRankTest extends ManagementTestCase
{
    private const H = 1;

    private const N = 2;

    private const SYNC = '/api/bookings-super-admin-management/vatican/sync-users';

    private const PRIVATE = ['1', 'טוראי'];

    private const SEGEN = ['13', 'סגן'];

    private const SEREN = ['14', 'סרן'];

    private const RASAN = ['15', 'רס"ן'];

    private const LEADING = ['21', 'אה"צ'];

    private const CAMP_TYPES = [1, 2, 3, 4, 5, 8, 10, 11, 13];

    private const SHOWN_TYPES = [1, 2, 3, 4, 8, 10, 11, 13];

    /** @var array<string, array<int, array<string, mixed>>> Vatican unit => the rows of its list */
    private array $lists = ['9001' => [], '9002' => []];

    /** @var array<string, array<int, array<string, mixed>>|int> personal number => the rows Vatican answers about that person alone, or a status */
    private array $alone = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.vatican.url' => 'http://vatican.test', 'services.vatican.token' => 'vatican-secret']);
        Log::spy();

        Unit::query()->whereKey(self::H)->update(['vatican_id' => '9001', 'vatican_name' => 'חט"ל 99', 'is_active' => true, 'is_exported' => true]);
        Unit::query()->whereKey(self::N)->update(['vatican_id' => '9002', 'vatican_name' => 'כנף צפון 12', 'is_active' => true, 'is_exported' => true]);

        foreach ([1, 2, 3] as $typeId) {
            UnitHasBookingType::query()->create(['unit_id' => self::N, 'booking_type_id' => $typeId]);
        }

        foreach ([self::PRIVATE, self::SEGEN, self::SEREN, self::RASAN, self::LEADING] as [$vaticanId, $name]) {
            Rank::query()->create(['vatican_id' => $vaticanId, 'name' => $name, 'is_active' => true]);
        }

        // Everybody the tests did not make stays where they are, and waits for nothing.
        $this->lists['9001'] = User::query()->where('unit_id', self::H)->pluck('personal_number')->map(fn (string $number): array => $this->row($number, null))->all();
        User::query()->toBase()->update(['in_app' => true, 'is_exported_role' => true]);

        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            if ($path === '/api/systems/login') {
                return Http::response(['access_token' => 'vatican-token']);
            }

            if ($path === '/api/users') {
                return Http::response((int) $query['page'] === 1 ? $this->lists[$query['unitId']] : []);
            }

            $answer = $this->alone[basename($path)] ?? 404;

            return is_int($answer) ? Http::response(['message' => 'no'], $answer) : Http::response($answer);
        });
    }

    /** @param ?array{0: string, 1: string} $rank */
    private function row(string $number, ?array $rank, array $more = []): array
    {
        return $more + [
            'personalNumber' => $number, 'firstName' => 'דנה', 'surname' => 'לוי', 'personalId' => null, 'phoneNumber' => null,
            'rank' => $rank === null ? null : ['id' => $rank[0], 'name' => $rank[1]],
        ];
    }

    private function listed(string $number, ?array $rank, array $more = [], string $unit = '9001'): void
    {
        $this->lists[$unit][] = $this->row($number, $rank, $more);
    }

    private function rankId(array $rank): int
    {
        return (int) Rank::query()->where('vatican_id', $rank[0])->value('id');
    }

    /** @param array<string, array<int, int>> $roles role => booking types */
    private function group(array $ranks, array $roles, ?int $departmentId = null): array
    {
        return [
            'rank_ids' => array_map(fn (?array $rank): int => $rank === null ? 0 : $this->rankId($rank), $ranks),
            'roles' => array_map(fn (string $role, array $ids): array => ['role' => $role, 'booking_type_ids' => $ids], array_keys($roles), $roles),
        ] + ($departmentId === null ? [] : ['department_id' => $departmentId]);
    }

    private function pull(array $groups, array $more = [], int $unitId = self::H): TestResponse
    {
        return $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::SYNC, $more + ['unit_id' => $unitId, 'groups' => $groups]);
    }

    private function counts(TestResponse $response): array
    {
        return $response->assertStatus(202)->assertJsonPath('run.status', 'completed')->json('run.counts');
    }

    private function user(string $number): User
    {
        return User::query()->where('personal_number', $number)->firstOrFail();
    }

    /** The rights of a person, without the ones of the web-only booking types. */
    private function campRights(string $number): array
    {
        return $this->user($number)->getDirectPermissions()->pluck('name')
            ->filter(fn (string $name): bool => in_array((int) substr($name, strrpos($name, '_') + 1), self::CAMP_TYPES, true))
            ->sort()->values()->all();
    }

    private function webOnlyRights(string $number): array
    {
        return array_values(array_diff($this->user($number)->getDirectPermissions()->pluck('name')->sort()->values()->all(), $this->campRights($number)));
    }

    /** What a person who enters gets without any group: everything the unit gives its users, but car booking. */
    private function defaultRights(array $except = [1]): array
    {
        $names = array_map(fn (int $id): string => "user_{$id}", array_diff(self::CAMP_TYPES, $except));
        sort($names);

        return array_values($names);
    }

    //----------------------------- What the window shows ---------------------//

    public function test_the_preview_counts_the_people_by_rank_and_changes_nothing(): void
    {
        User::factory()->create(['personal_number' => '7700001', 'unit_id' => self::H, 'rank_id' => $this->rankId(self::RASAN)]);
        User::factory()->create(['personal_number' => '7700002', 'unit_id' => self::N]);
        User::factory()->create(['personal_number' => '7700003', 'unit_id' => self::H, 'is_deleted' => true]);
        $this->createPerson('7700004', RoleEnum::SUPER_ADMIN);
        $this->lists['9001'] = [
            $this->row('7700001', null),               // here, and Vatican says no rank today: the saved one counts
            $this->row('7700002', self::SEREN),        // comes from another unit
            $this->row('7700003', self::SEREN),        // comes back
            $this->row('7700004', self::SEREN),        // a super admin is never touched, so is not counted
            $this->row('7700005', self::SEREN),        // new
            $this->row('7700006', self::SEREN),        // new, twice
            $this->row('7700006', self::LEADING),
            $this->row('7700007', ['99', 'דרגה חדשה']), // Vatican has the rank, this system does not
            $this->row('7700008', null),
            $this->row('77', self::SEREN),             // no personal number: skipped
        ];
        $users = User::query()->orderBy('id')->get()->toJson();
        $audit = AuditLog::query()->count();

        $answer = $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::SYNC . '/preview', ['unit_id' => self::H])->assertOk();

        $this->assertSame([
            ['id' => $this->rankId(self::SEREN), 'name' => 'סרן', 'new' => 3, 'existing' => 0, 'gets_car_booking' => true],
            ['id' => $this->rankId(self::RASAN), 'name' => 'רס"ן', 'new' => 0, 'existing' => 1, 'gets_car_booking' => false],
            ['id' => $this->rankId(self::LEADING), 'name' => 'אה"צ', 'new' => 1, 'existing' => 0, 'gets_car_booking' => false],
            ['id' => 0, 'name' => 'ללא דרגה', 'new' => 2, 'existing' => 0, 'gets_car_booking' => false],
        ], $answer->json('ranks'));
        $answer->assertJsonPath('data.total', 9)->assertJsonPath('data.merged', 1)->assertJsonPath('data.unknown_rank', 1)->assertJsonPath('data.skipped', 1);
        $this->assertSame($users, User::query()->orderBy('id')->get()->toJson());
        $this->assertSame([$audit, 0], [AuditLog::query()->count(), VaticanSyncRun::query()->count()]);
    }

    public function test_the_window_offers_only_what_the_unit_has(): void
    {
        $choices = fn (int $unitId): array => $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::SYNC . '/preview', ['unit_id' => $unitId])->assertOk()->json('choices');
        $this->lists['9002'] = [$this->row('7700001', self::SEREN)];

        $ofH = $choices(self::H);

        $this->assertSame(
            [['user', 'משתמש', false], ['vice_approver', 'מש"ק תחום', false], ['approver', 'מפקד תחום', false], ['control_officer', 'רמ"ד תו"ב', true], ['admin', 'מפקד מחנה', false]],
            array_map(fn (array $role): array => [$role['role'], $role['label'], $role['needs_department']], $ofH['roles']),
        );
        $this->assertSame(self::CAMP_TYPES, array_column($ofH['booking_types'], 'id'), 'the camp types alone: the others keep what they give today');
        $this->assertSame([1], array_column(array_filter($ofH['booking_types'], fn (array $type): bool => !$type['user_by_default']), 'id'), 'only car booking is not given to everybody');

        foreach ($ofH['booking_types'] as $type) {
            $this->assertSame(['user', 'vice_approver', 'approver', 'control_officer', 'admin'], $type['roles'], $type['display_name']);
        }

        $this->assertSame([1, 2, 3, 4, 5, 6], array_column($ofH['departments'], 'id'));
        $this->assertNull($ofH['previous']);

        // Another unit: its own types, and none of the shared departments.
        $ofN = $choices(self::N);
        $this->assertSame([1, 2, 3], array_column($ofN['booking_types'], 'id'));
        $this->assertSame([], $ofN['departments']);
    }

    //----------------------------- Who gets what -----------------------------//

    public function test_who_enters_gets_exactly_what_the_group_of_the_rank_says(): void
    {
        $this->listed('7700001', self::RASAN);
        $this->listed('7700002', self::SEREN);
        $this->listed('7700003', self::PRIVATE);
        $this->listed('7700004', null);
        $this->listed('7700005', self::LEADING);

        $counts = $this->counts($this->pull([
            $this->group([self::RASAN], ['approver' => [1, 2], 'user' => [2]]),
            $this->group([self::SEREN, self::SEGEN], ['control_officer' => [1, 8, 10], 'vice_approver' => [2]], departmentId: 3),
            $this->group([self::PRIVATE], []),
            $this->group([null], ['user' => [1, 11], 'admin' => [13]]),
        ]));

        $this->assertSame(['approver_1', 'approver_2', 'user_2'], $this->campRights('7700001'), 'only what is marked: no order right on car booking');
        $this->assertSame(['control_officer_1', 'out_unit_food_control_officer_10', 'transportation_control_officer_8', 'user_1', 'vice_approver_2'], $this->campRights('7700002'), 'a סרן always gets car booking');
        $this->assertSame([], $this->campRights('7700003'), 'an empty group: no right at all');
        $this->assertSame(['admin_13', 'user_1', 'user_11'], $this->campRights('7700004'));
        $this->assertSame($this->defaultRights(), $this->campRights('7700005'), 'a rank in no group: as without groups');

        $this->assertEqualsCanonicalizing(['user', 'approver'], $this->user('7700001')->getRoleNames()->all());
        $this->assertEqualsCanonicalizing(['user', 'vice_approver', 'control_officer', 'transportation_control_officer', 'out_unit_food_control_officer'], $this->user('7700002')->getRoleNames()->all());
        $this->assertSame([null, 3, null], [$this->user('7700001')->department_id, (int) $this->user('7700002')->department_id, $this->user('7700005')->department_id]);
        // The fourth is the person of the unit who had no role at all (and no rank): they enter now too.
        $this->assertSame([5, 4, 0], [$counts['created'], $counts['roles_given'], $counts['roles_refused']]);
        $this->assertSame(['admin_13', 'user_1', 'user_11'], $this->campRights(self::NO_ROLE));

        // The types only the website has give what they always gave.
        $this->assertNotSame([], $this->webOnlyRights('7700005'));

        foreach (['7700001', '7700002', '7700003', '7700004'] as $number) {
            $this->assertSame($this->webOnlyRights('7700005'), $this->webOnlyRights($number), $number);
            $this->assertFalse((bool) $this->user($number)->is_exported_role, "{$number} waits for the users file");
        }
    }

    public function test_the_application_hears_of_the_roles_and_the_log_says_who_gave_them(): void
    {
        $this->listed('7700001', self::RASAN, ['personalId' => '300000007', 'phoneNumber' => '0501234567']);
        $this->listed('7700002', self::PRIVATE, ['personalId' => '300000015', 'phoneNumber' => '0507654321']);

        $this->counts($this->pull([
            $this->group([self::RASAN], ['control_officer' => [1, 8, 10], 'user' => [8]], departmentId: 2),
            $this->group([self::PRIVATE], ['user' => [3]]),
        ]));

        $rows = collect(app(UsersExportService::class)->payload())->keyBy('personal_id');
        $roles = fn (string $personalId): array => collect($rows[$personalId]['booking_type_roles'])->sortBy('role_id')->pluck('booking_type_ids', 'role_id')->all();

        $this->assertSame([5 => [8], 6 => [8], 7 => [10], 9 => [1]], $roles('300000007'));
        $this->assertSame(2, $rows['300000007']['department_id']);
        $this->assertSame([5 => [3]], $roles('300000015'));

        $changes = AuditLog::query()->where('action', 'user.permissions.change')->get();
        $this->assertSame([['7700001', self::SUPER_ADMIN, 'משיכה מ-Vatican לפי דרגות']], $changes->map(fn (AuditLog $row): array => [$row->entity_id, $row->actor_id, $row->reason])->all(), 'a role is written down, plain order rights are not');

        $pull = AuditLog::query()->where('action', 'org.unit.people_by_rank')->sole();
        $this->assertSame([self::SUPER_ADMIN, '1'], [$pull->actor_id, $pull->entity_id]);
        $group = $pull->after['groups'][0];
        $this->assertSame([['רס"ן'], Department::query()->whereKey(2)->value('name'), ['רמ"ד תו"ב', 'משתמש']], [$group['ranks'], $group['department'], array_column($group['roles'], 'role')]);
    }

    public function test_the_people_already_in_the_unit_change_only_when_asked_and_only_get_more(): void
    {
        $approver = $this->user(self::APPROVER);
        $before = $this->campRights(self::APPROVER);
        $this->lists['9001'] = [$this->row(self::APPROVER, self::RASAN), $this->row(self::PLAIN_USER, self::PRIVATE), $this->row(self::SUPER_ADMIN, self::RASAN)];
        $groups = [$this->group([self::RASAN], ['vice_approver' => [2], 'user' => [1]])];

        $this->alone = array_fill_keys(User::query()->pluck('personal_number')->all(), 500); // who is not in this list is left alone
        $counts = $this->counts($this->pull($groups));

        $this->assertSame($before, $this->campRights(self::APPROVER), 'only who enters');
        $this->assertSame(0, $counts['roles_given']);
        $this->assertTrue((bool) $approver->fresh()->is_exported_role);

        $counts = $this->counts($this->pull($groups, ['apply_to' => 'all']));

        $this->assertEqualsCanonicalizing([...$before, 'vice_approver_2', 'user_1'], $this->campRights(self::APPROVER), 'on top of what they have');
        $this->assertSame([1, 1], [$counts['roles_given'], $counts['updated']]);
        $this->assertFalse((bool) $approver->fresh()->is_exported_role);
        $this->assertSame(['super_admin'], $this->user(self::SUPER_ADMIN)->getRoleNames()->all(), 'a super admin is never touched');
        $this->assertSame([], $this->user(self::SUPER_ADMIN)->getDirectPermissions()->all());
        $this->assertSame([self::APPROVER], AuditLog::query()->where('action', 'user.permissions.change')->pluck('entity_id')->all());

        // The same again changes nobody.
        $this->assertSame([0, 0], array_values(array_intersect_key($this->counts($this->pull($groups, ['apply_to' => 'all'])), ['roles_given' => 1, 'updated' => 1])));
    }

    public function test_who_comes_back_and_who_moves_here_enter_like_a_new_person(): void
    {
        $this->createPerson('7700001', RoleEnum::ADMIN, ['unit_id' => self::N]);
        User::factory()->create(['personal_number' => '7700002', 'unit_id' => self::H, 'is_deleted' => true]);
        User::factory()->create(['personal_number' => '7700003', 'unit_id' => null])->assignRole(RoleEnum::USER->value);

        foreach (['7700001', '7700002', '7700003'] as $number) {
            $this->listed($number, self::RASAN);
        }

        $counts = $this->counts($this->pull([$this->group([self::RASAN], ['approver' => [2], 'user' => [3]])]));

        foreach (['7700001', '7700002', '7700003'] as $number) {
            $this->assertSame(['approver_2', 'user_3'], $this->campRights($number), $number);
            $this->assertEqualsCanonicalizing(['approver', 'user'], $this->user($number)->getRoleNames()->all(), $number);
        }

        $this->assertSame([1, 1, 3], [$counts['moved'], $counts['restored'], $counts['roles_given']]);
    }

    public function test_an_officer_is_always_of_a_shared_department(): void
    {
        $internal = (int) Department::query()->where('unit_id', self::H)->where('id', '>', 6)->value('id');
        $shared = User::factory()->create(['personal_number' => '7700001', 'unit_id' => self::H, 'department_id' => 2]);
        $other = User::factory()->create(['personal_number' => '7700002', 'unit_id' => self::H, 'department_id' => $internal]);
        $shared->assignRole(RoleEnum::USER->value);
        $other->assignRole(RoleEnum::USER->value);
        $this->listed('7700001', self::RASAN);
        $this->listed('7700002', self::RASAN);

        $counts = $this->counts($this->pull([$this->group([self::RASAN], ['control_officer' => [1], 'approver' => [3]], departmentId: 4)], ['apply_to' => 'all']));

        $this->assertSame(['approver_3', 'control_officer_1'], $this->campRights('7700001'));
        $this->assertSame(2, (int) $shared->fresh()->department_id, 'the own shared department stays');
        $this->assertSame(['approver_3'], $this->campRights('7700002'), 'of a department only the website has: not an officer, the rest is given');
        $this->assertSame($internal, (int) $other->fresh()->department_id);
        $this->assertSame([2, 1], [$counts['roles_given'], $counts['roles_refused']]);
    }

    public function test_a_type_the_window_did_not_show_keeps_its_default(): void
    {
        $existing = User::factory()->create(['personal_number' => '7700001', 'unit_id' => self::H]);
        $existing->assignRole(RoleEnum::USER->value);
        $this->listed('7700001', self::PRIVATE);
        $this->listed('7700002', self::PRIVATE);

        $this->counts($this->pull([$this->group([self::PRIVATE], ['user' => [2]])], ['apply_to' => 'all', 'booking_type_ids' => self::SHOWN_TYPES]));

        $this->assertSame(['user_2', 'user_5'], $this->campRights('7700002'), 'who enters: the barber as today');
        $this->assertSame(['user_2'], $this->campRights('7700001'), 'who is here already gets nothing the window did not show');
    }

    //----------------------------- What is refused ---------------------------//

    /** @return array<string, array{0: callable, 1: string}> */
    public static function wrongRequests(): array
    {
        $officer = fn (self $test, ?int $department, array $ranks = [self::SEREN]): array => $test->group($ranks, ['control_officer' => [1]], $department);

        return [
            'no group' => [fn (self $test): array => ['groups' => []], 'groups'],
            'a group without a rank' => [fn (self $test): array => ['groups' => [$test->group([], ['user' => [2]])]], 'groups.0.rank_ids'],
            'a rank nobody knows' => [fn (self $test): array => ['groups' => [['rank_ids' => [9999], 'roles' => []]]], 'groups.0.rank_ids'],
            'a rank in two groups' => [fn (self $test): array => ['groups' => [$test->group([self::SEREN], []), $test->group([self::SEGEN, self::SEREN], [])]], 'groups.1.rank_ids'],
            'a role nobody knows' => [fn (self $test): array => ['groups' => [$test->group([self::SEREN], ['super_admin' => [1]])]], 'groups.0.roles.0.role'],
            'a role without a type' => [fn (self $test): array => ['groups' => [$test->group([self::SEREN], ['user' => []])]], 'groups.0.roles.0.booking_type_ids'],
            'a type of the website only' => [fn (self $test): array => ['groups' => [$test->group([self::SEREN], ['user' => [2], 'approver' => [2, 14]])]], 'groups.0.roles.1.booking_type_ids'],
            'a type the window did not show' => [fn (self $test): array => ['booking_type_ids' => [1, 2], 'groups' => [$test->group([self::SEREN], ['user' => [3]])]], 'groups.0.roles.0.booking_type_ids'],
            'a shown type the unit does not have' => [fn (self $test): array => ['booking_type_ids' => [1, 14], 'groups' => [$test->group([self::SEREN], [])]], 'booking_type_ids'],
            'an officer without a department' => [fn (self $test): array => ['groups' => [$officer($test, null)]], 'groups.0.department_id'],
            'an officer of an internal department' => [fn (self $test): array => ['groups' => [$officer($test, 7)]], 'groups.0.department_id'],
            'a department without an officer' => [fn (self $test): array => ['groups' => [$test->group([self::SEREN], ['user' => [2]], 3)]], 'groups.0.department_id'],
            'for some other people' => [fn (self $test): array => ['apply_to' => 'nobody', 'groups' => [$test->group([self::SEREN], [])]], 'apply_to'],
            'no unit' => [fn (self $test): array => ['unit_id' => null, 'groups' => [$test->group([self::SEREN], [])]], 'unit_id'],
        ];
    }

    #[DataProvider('wrongRequests')]
    public function test_a_wrong_request_starts_nothing_and_says_where(callable $body, string $path): void
    {
        $answer = $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::SYNC, $body($this) + ['unit_id' => self::H])->assertUnprocessable();

        $this->assertSame([$path], array_keys($answer->json('errors')), $answer->content());
        $this->assertMatchesRegularExpression('/^[א-ת]/u', $answer->json('message'));
        $this->assertDoesNotMatchRegularExpression('/[a-z]{3}/i', str_replace('Vatican', '', $answer->json('message')));
        $this->assertSame(0, VaticanSyncRun::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'org.unit.people_by_rank')->count());
    }

    public function test_only_a_super_admin_divides_roles(): void
    {
        $body = ['unit_id' => self::H, 'groups' => [$this->group([self::SEREN], ['admin' => [1]])]];

        $this->postJson(self::SYNC, $body)->assertUnauthorized();
        $this->actingAsPersonalNumber(self::ADMIN)->postJson(self::SYNC, $body)->assertForbidden();
        $this->assertSame(0, VaticanSyncRun::query()->count());
    }

    //----------------------------- The next pull -----------------------------//

    public function test_the_groups_of_the_last_pull_are_offered_again_without_what_no_longer_exists(): void
    {
        $previous = fn (): ?array => $this->postJson(self::SYNC . '/preview', ['unit_id' => self::H])->assertOk()->json('choices.previous');
        $groups = [
            $this->group([self::SEREN, self::SEGEN], ['control_officer' => [1], 'user' => [2, 3]], departmentId: 3),
            $this->group([self::PRIVATE], ['approver' => [3]]),
        ];
        $this->counts($this->pull($groups, ['apply_to' => 'all', 'booking_type_ids' => self::SHOWN_TYPES]));

        $this->assertSame(['all', self::SHOWN_TYPES], [$previous()['apply_to'], $previous()['booking_type_ids']]);
        $this->assertEqualsCanonicalizing([$this->rankId(self::SEREN), $this->rankId(self::SEGEN)], $previous()['groups'][0]['rank_ids']);
        $this->assertSame([3, null], array_column($previous()['groups'], 'department_id'));

        // A pull without groups in between changes nothing about it, and the night has none.
        $this->postJson(self::SYNC, ['unit_id' => self::H])->assertStatus(202);
        app(VaticanSyncService::class)->syncUsers();
        $this->assertCount(2, $previous()['groups']);

        UnitHasBookingType::query()->where('unit_id', self::H)->where('booking_type_id', 3)->delete();
        Department::query()->whereKey(3)->toBase()->update(['is_active' => false]);
        Rank::query()->where('vatican_id', self::PRIVATE[0])->delete();

        $this->assertSame(
            [[[['role' => 'user', 'booking_type_ids' => [2]]], null]],
            array_map(fn (array $group): array => [$group['roles'], $group['department_id']], $previous()['groups']),
        );
        $this->assertNotContains(3, $previous()['booking_type_ids']);
    }

    //----------------------------- A person listed twice ---------------------//

    /** @return array<string, array{0: bool}> */
    public static function order(): array
    {
        return ['אה"צ first' => [true], 'אה"צ last' => [false]];
    }

    #[DataProvider('order')]
    public function test_a_person_listed_twice_is_saved_once_with_the_leading_rank(bool $leadingFirst): void
    {
        $twice = [
            $this->row('7700001', self::LEADING, ['personalId' => '300000007', 'phoneNumber' => null]),
            $this->row('7700001', self::SEREN, ['personalId' => null, 'phoneNumber' => '0501234567', 'firstName' => 'דניאל']),
        ];
        $byId = [
            $this->row('7700002', self::LEADING, ['personalId' => '300000015']),
            $this->row('7700003', self::PRIVATE, ['personalId' => '300000015']),
        ];
        array_push($this->lists['9001'], ...($leadingFirst ? $twice : array_reverse($twice)), ...($leadingFirst ? $byId : array_reverse($byId)));

        $counts = $this->counts($this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::SYNC, ['unit_id' => self::H]));

        $user = $this->user('7700001');
        $this->assertSame(['אה"צ', 'דנה לוי', '300000007', '0501234567'], [$user->rank->name, $user->full_name, $user->personal_id, $user->phone]);
        $this->assertFalse($user->hasDirectPermission('user_1'), 'the other rank gives nothing');
        $this->assertSame('אה"צ', $this->user('7700002')->rank->name);
        $this->assertNull(User::query()->where('personal_number', '7700003')->first(), 'one person, one row');
        $this->assertSame([2, 2], [$counts['created'], $counts['merged']]);

        // The next night changes nothing.
        $night = app(VaticanSyncService::class)->syncUsers()['counts'];
        $this->assertSame([0, 0, 0, 2], [$night['created'], $night['updated'], $night['moved'], $night['merged']]);
    }

    public function test_of_two_other_ranks_the_last_one_counts_as_before(): void
    {
        $this->listed('7700001', self::PRIVATE);
        $this->listed('7700001', self::SEREN);

        app(VaticanSyncService::class)->syncUsers();

        $this->assertSame('סרן', $this->user('7700001')->rank->name);
    }

    public function test_who_has_the_leading_rank_in_one_unit_is_not_moved_by_the_list_of_another(): void
    {
        $user = $this->createPerson('7700001', RoleEnum::APPROVER, ['unit_id' => self::N, 'rank_id' => $this->rankId(self::LEADING)]);
        $rights = $this->campRights('7700001');
        $this->listed('7700001', self::SEREN);
        $inUnit = fn (string $unit, array $rank): array => $this->row('7700001', $rank, ['unit' => ['value' => $unit, 'name' => 'יחידה']]);

        // Vatican has them in both units, with the leading rank in N.
        $this->alone['7700001'] = [$inUnit('9001', self::SEREN), $inUnit('9002', self::LEADING)];
        $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::SYNC . '/preview', ['unit_id' => self::H])->assertOk()->assertJsonPath('data.moved', 0);
        $counts = $this->counts($this->postJson(self::SYNC, ['unit_id' => self::H]));

        $this->assertSame([self::N, 'אה"צ', $rights], [(int) $user->fresh()->unit_id, $user->fresh()->rank->name, $this->campRights('7700001')]);
        $this->assertSame([0, 0], [$counts['moved'], $counts['skipped']]);

        // Vatican does not answer: left as they are until the next run.
        $this->alone['7700001'] = 500;
        $this->assertSame([0, 1], array_values(array_intersect_key($this->counts($this->postJson(self::SYNC, ['unit_id' => self::H])), ['moved' => 1, 'skipped' => 1])));
        $this->assertSame(self::N, (int) $user->fresh()->unit_id);

        // They really moved: the only place Vatican knows is this one.
        $this->alone['7700001'] = [$inUnit('9001', self::SEREN)];
        $this->assertSame(1, $this->counts($this->postJson(self::SYNC, ['unit_id' => self::H]))['moved']);
        $this->assertSame([self::H, 'סרן'], [(int) $user->fresh()->unit_id, $user->fresh()->rank->name]);
    }

    public function test_one_person_asked_about_alone_is_the_row_with_the_leading_rank_too(): void
    {
        $this->alone['7700001'] = [$this->row('7700001', self::SEREN, ['firstName' => 'רון']), $this->row('7700001', self::LEADING)];
        $this->alone['7700002'] = [$this->row('7700002', self::SEREN, ['firstName' => 'רון']), $this->row('7700002', self::PRIVATE)];

        $this->assertSame(['דנה לוי', '21'], array_values(array_intersect_key(app(VaticanService::class)->person('7700001'), ['full_name' => 1, 'rank_vatican_id' => 1])));
        $this->assertSame('רון לוי', app(VaticanService::class)->person('7700002')['full_name'], 'no such rank: the first row, as before');
    }

    public function test_the_leading_rank_is_known_by_its_number_or_by_its_name_alone(): void
    {
        $this->assertTrue(Rank::isLeading(['vatican_id' => '21', 'name' => null]));
        $this->assertTrue(Rank::isLeading(['vatican_id' => null, 'name' => 'אה״צ']));
        $this->assertFalse(Rank::isLeading(['vatican_id' => '14', 'name' => 'אה"צ']), 'the number decides');
        $this->assertFalse(Rank::isLeading(['vatican_id' => null, 'name' => 'סרן']));
        $this->assertFalse(Rank::isLeading(null));
    }
}
