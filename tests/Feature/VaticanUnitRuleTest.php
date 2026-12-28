<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Enums\StatusBookingEnum;
use App\Models\ApplicationLog;
use App\Models\AuditLog;
use App\Models\BarberBooking;
use App\Models\Booking;
use App\Models\BookingTypeHasRole;
use App\Models\Comment;
use App\Models\Rank;
use App\Models\Unit;
use App\Models\UnitHasBookingType;
use App\Models\User;
use App\Models\VaticanSyncRun;
use App\Services\BookingStatusExportService;
use App\Services\OpenBookingCancellationService;
use App\Services\UsersExportService;
use App\Services\VaticanSyncService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Which units people are pulled for, and what happens to a person Vatican no longer has in their unit (2026-12-28).
 * People are pulled only for a unit of this system that the application has: with an application name, and sent (is_exported).
 * Who left their unit, a role holder too: in another unit like that, they are only a user there, on the types it gives users;
 * anywhere else they lose every role and are marked inactive, and the users file sends the 9999 sign.
 * Their open requests are canceled in both cases, each with its own fixed comment.
 */
class VaticanUnitRuleTest extends ManagementTestCase
{
    private const H = 1;

    private const N = 2;

    private const M = 3;

    private const R = 4;

    private const SYNC = '/api/bookings-super-admin-management/vatican/sync-users';

    /** Vatican's number of each unit; R has none, 9555 is only in Vatican's list. */
    private const NUMBERS = [self::H => '9001', self::N => '9002', self::M => '9003'];

    private const NOT_ACTIVATED = '9555';

    /** @var array<string, array<int, string>|int> Vatican unit => the personal numbers in its list, or the status it answers with */
    private array $lists = [];

    /** @var array<string, string|int> personal number => the Vatican unit of the person, or the status it answers with */
    private array $whereIs = [];

    /** How long Vatican takes to answer about one person. */
    private int $secondsPerPerson = 0;

    private int $listedOnlyId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.vatican.url' => 'http://vatican.test', 'services.vatican.token' => 'vatican-secret']);
        Log::spy();

        foreach (self::NUMBERS as $id => $number) {
            Unit::query()->whereKey($id)->update(['vatican_id' => $number, 'vatican_name' => $id === self::H ? 'חט"ל 99' : "יחידה {$number}", 'is_active' => true, 'is_exported' => true]);
        }

        // As the unit list of Vatican is saved: is_exported is true on it too, and says nothing.
        $this->listedOnlyId = (int) Unit::create(['name' => '', 'vatican_id' => self::NOT_ACTIVATED, 'vatican_name' => 'יחידה שלא הוגדרה', 'in_system' => false, 'is_exported' => true, 'is_deleted' => false])->id;

        // N gives its users car booking, maintenance and one more; M gives maintenance alone.
        $this->giveTypes(self::N, [1, 2, 3]);
        $this->giveTypes(self::M, [2]);

        // Everybody the tests did not make stays where they are.
        $this->lists['9001'] = User::query()->where('unit_id', self::H)->pluck('personal_number')->all();
        User::query()->toBase()->update(['in_app' => true, 'is_exported_role' => true]);

        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $person = fn (string $number): array => ['personalNumber' => $number, 'firstName' => 'דנה', 'surname' => 'כהן', 'personalId' => null, 'phoneNumber' => null];

            if ($path === '/api/systems/login') {
                return Http::response(['access_token' => 'vatican-token']);
            }

            if ($path === '/api/users') {
                $list = $this->lists[$query['unitId']] ?? [];

                return is_int($list) ? Http::response(['message' => 'no'], $list) : Http::response((int) $query['page'] === 1 ? array_map($person, $list) : []);
            }

            $this->travel($this->secondsPerPerson)->seconds();
            $unit = $this->whereIs[basename($path)] ?? null;

            return match (true) {
                $unit === null => Http::response(['message' => 'not found'], 404),
                is_int($unit) => Http::response(['message' => 'no'], $unit),
                default => Http::response([$person(basename($path)) + ['unit' => ['value' => $unit, 'name' => 'יחידה']]]),
            };
        });
    }

    private function giveTypes(int $unitId, array $typeIds): void
    {
        foreach ($typeIds as $typeId) {
            UnitHasBookingType::query()->create(['unit_id' => $unitId, 'booking_type_id' => $typeId]);
        }
    }

    /** Somebody with managing roles, an open request of their own in their unit and an open one they handle. */
    private function holder(string $number, ?int $unitId = self::H, array $attributes = []): User
    {
        $user = User::factory()->create($attributes + ['personal_number' => $number, 'unit_id' => $unitId, 'in_app' => true]);
        $user->assignRole(RoleEnum::USER->value, RoleEnum::ADMIN->value, RoleEnum::APPROVER->value, RoleEnum::VICE_APPROVER->value);
        $user->givePermissionTo(['admin_1', 'approver_2', 'vice_approver_3', 'user_4', 'user_1']);

        $this->booking((int) $number, (int) User::where('personal_number', self::PLAIN_USER)->value('id'), $user->id);
        $this->booking((int) $number + 10000, $user->id, unitId: $unitId ?? self::H);
        User::query()->whereKey($user->id)->toBase()->update(['is_exported_role' => true]);

        return $user;
    }

    private function booking(int $serial, int $ownerId, ?int $handlerId = null, int $unitId = self::H, int $typeId = 2, StatusBookingEnum $status = StatusBookingEnum::RECEIVED): Booking
    {
        return Booking::create(['serial_number' => $serial, 'unit_id' => $unitId, 'booking_type_id' => $typeId, 'user_id' => $ownerId, 'handler_user_id' => $handlerId,
            'status_id' => $status->value, 'ext_status_id' => $status->value, 'status_source' => 'external', 'status_changed_at' => now(), 'version' => 1, 'is_status_exported' => true]);
    }

    private function ownRequest(User $user): Booking
    {
        return Booking::query()->where('serial_number', (int) $user->personal_number + 10000)->sole();
    }

    private function assertCanceledWithTheMove(Booking $booking): void
    {
        $this->assertSame(StatusBookingEnum::CANCELED_BY_USER->value, (int) $booking->fresh()->status_id, "{$booking->serial_number} is canceled");
        $this->assertSame([[(int) $booking->user_id, 'בקשה זו בוטלה עקב משתמש שאינו זמין במערכת.']], Comment::query()->where('booking_id', $booking->id)->get()->map(fn (Comment $comment): array => [(int) $comment->user_id, $comment->comment])->all());
    }

    private function assertStaysAsItWas(Booking $booking): void
    {
        $this->assertSame([(int) $booking->status_id, 1, true], [(int) $booking->fresh()->status_id, (int) $booking->fresh()->version, (bool) $booking->fresh()->is_status_exported], "{$booking->serial_number} stays as it was");
        $this->assertSame(0, Comment::query()->where('booking_id', $booking->id)->count());
    }

    private function assertOnlyUserIn(int $unitId, User $user, array $typeIds): void
    {
        $user = $user->fresh();

        $this->assertFalse($user->is_deleted, "{$user->personal_number} is active");
        $this->assertSame([$unitId, null], [(int) $user->unit_id, $user->department_id]);
        $this->assertSame(['user'], $user->getRoleNames()->all(), "{$user->personal_number} has role USER alone");
        $this->assertEqualsCanonicalizing(array_map(fn (int $id): string => "user_{$id}", $typeIds), $user->permissions()->pluck('name')->all(), "{$user->personal_number}: the unit's types alone");
        $this->assertFalse($user->is_exported_role, "{$user->personal_number} goes to the application");
        $this->assertSame(0, Booking::query()->where('handler_user_id', $user->id)->count(), "{$user->personal_number} handles nothing");
        $this->assertCanceledWithTheMove($this->ownRequest($user));
    }

    private function assertInactive(User $user): void
    {
        $user = $user->fresh();

        $this->assertTrue($user->is_deleted, "{$user->personal_number} is inactive");
        $this->assertSame([[], []], [$user->getRoleNames()->all(), $user->permissions()->pluck('name')->all()], "{$user->personal_number} has no role and no permission");
        $this->assertFalse($user->is_exported_role, "{$user->personal_number} goes to the application");
        $this->assertSame(0, Booking::query()->where('handler_user_id', $user->id)->count(), "{$user->personal_number} handles nothing");
        $this->assertSame(0, Booking::query()->where('user_id', $user->id)->whereNotIn('status_id', StatusBookingEnum::terminalIds())->count(), 'no open request of an inactive person');
    }

    private function assertUntouched(User $user, int $unitId): void
    {
        $user = $user->fresh();

        $this->assertSame([false, $unitId, true], [$user->is_deleted, (int) $user->unit_id, $user->is_exported_role], "{$user->personal_number} is as before");
        $this->assertEqualsCanonicalizing(['user', 'admin', 'approver', 'vice_approver'], $user->getRoleNames()->all());
        $this->assertEqualsCanonicalizing(['admin_1', 'approver_2', 'vice_approver_3', 'user_4', 'user_1'], $user->permissions()->pluck('name')->all());
        $this->assertSame(1, Booking::query()->where('handler_user_id', $user->id)->count());
        $this->assertSame(StatusBookingEnum::RECEIVED->value, (int) $this->ownRequest($user)->status_id);
    }

    //----------------------------- Which units people are pulled for -----------------------------//

    /** @return array<string, array{0: int, 1: array<string, mixed>, 2: string}> the unit, what is wrong with it, and what the answer says */
    public static function closedUnits(): array
    {
        return [
            'only in the list of Vatican' => [0, [], 'is not an active unit of this system'],
            'taken out of the system' => [self::N, ['is_deleted' => true], 'is not an active unit of this system'],
            'without a name in the application' => [self::N, ['application_name' => ''], 'is not an active unit of this system'],
            'not sent to the application yet' => [self::N, ['is_exported' => false], 'היחידה יחידה 9002 עוד לא נשלחה לאפליקציה'],
            'without a unit in Vatican' => [self::R, ['is_exported' => true], 'is not linked to a Vatican unit'],
        ];
    }

    #[DataProvider('closedUnits')]
    public function test_the_people_of_a_unit_the_application_does_not_have_are_not_pulled(int $unitId, array $change, string $says): void
    {
        $unitId = $unitId ?: $this->listedOnlyId;
        $holder = $this->holder('7900001', $unitId);

        if ($change !== []) {
            Unit::withVatican()->whereKey($unitId)->toBase()->update($change);
        }

        $this->actingAsPersonalNumber(self::SUPER_ADMIN);

        foreach (['/preview', ''] as $endpoint) {
            $message = $this->postJson(self::SYNC . $endpoint, ['unit_id' => $unitId])->assertUnprocessable()->json('message');
            $this->assertStringContainsString($says, $message);
        }

        $this->assertSame(0, VaticanSyncRun::query()->count(), 'no run was started');
        $this->assertUntouched($holder, $unitId);
        Http::assertNothingSent();
    }

    public function test_the_people_of_a_sent_unit_are_pulled_by_hand(): void
    {
        $this->lists['9002'] = ['7900050'];
        $this->actingAsPersonalNumber(self::SUPER_ADMIN);

        $this->assertSame(1, $this->postJson(self::SYNC . '/preview', ['unit_id' => self::N])->assertOk()->json('data.created'));
        $this->postJson(self::SYNC, ['unit_id' => self::N])->assertAccepted();

        $new = User::query()->where('personal_number', '7900050')->sole();
        $this->assertSame([self::N, ['user']], [(int) $new->unit_id, $new->getRoleNames()->all()]);
        $this->assertEqualsCanonicalizing(['user_2', 'user_3'], $new->permissions()->pluck('name')->all());
    }

    public function test_the_night_does_not_wait_for_the_unit_file_of_hatal(): void
    {
        Unit::query()->whereKey(self::H)->toBase()->update(['is_exported' => false]);
        $this->lists['9001'][] = '7900050';
        $moved = $this->holder('7900001');
        $this->whereIs['7900001'] = '9002';

        $this->artisan('vatican:sync-users')->assertSuccessful();

        $this->assertSame(self::H, (int) User::query()->where('personal_number', '7900050')->sole()->unit_id);
        $this->assertOnlyUserIn(self::N, $moved, [2, 3]);
    }

    //----------------------------- Who is no longer in their unit --------------------------------//

    /** @return array<string, array{0: string}> the two ways the command runs: on the queue (the night), or at once */
    public static function runs(): array
    {
        return ['on the queue' => ['vatican:sync-users'], 'here' => ['vatican:sync-users --sync']];
    }

    #[DataProvider('runs')]
    public function test_who_moved_to_a_unit_the_application_has_is_only_a_user_on_its_types(string $command): void
    {
        // The two ways a move shows: missing from the list of חט"ל, or in the list of חט"ל and here still in another unit.
        $left = $this->holder('7900001');
        $came = $this->holder('7900002', self::N);
        $this->whereIs['7900001'] = '9002';
        $this->lists['9001'][] = '7900002';

        $this->artisan($command)->assertSuccessful();

        // N has car booking too, but that goes by rank and they have none.
        $this->assertOnlyUserIn(self::N, $left, [2, 3]);
        $typesOfHatal = BookingTypeHasRole::query()->where('role_id', RoleEnum::USER->value)
            ->whereIn('booking_type_id', UnitHasBookingType::query()->where('unit_id', self::H)->select('booking_type_id'))->where('booking_type_id', '!=', 1)->pluck('booking_type_id')->all();
        $this->assertOnlyUserIn(self::H, $came, $typesOfHatal);

        $audit = AuditLog::query()->where('action', 'user.move')->where('entity_id', $left->actorId())->sole();
        $this->assertSame(['admin_1', 'approver_2', 'user_1', 'user_4', 'vice_approver_3'], $audit->before['permissions'], 'the audit keeps what was taken');
        $this->assertSame([[7900001], [7910001]], [$audit->after['released_bookings'], $audit->after['canceled_bookings']]);

        // The run on the queue is saved with its counts; the one that runs here prints them.
        if (($run = VaticanSyncRun::query()->first()) !== null) {
            $this->assertSame([2, 2], [$run->counts['moved'], $run->counts['canceled_bookings']]);
        }
    }

    #[DataProvider('runs')]
    public function test_who_moved_to_a_unit_the_application_does_not_have_is_marked_inactive(string $command): void
    {
        $notInSystem = $this->holder('7900001');
        $notSent = $this->holder('7900002');
        $unknown = $this->holder('7900003');
        Unit::query()->whereKey(self::N)->toBase()->update(['is_exported' => false]);
        $this->whereIs = ['7900001' => self::NOT_ACTIVATED, '7900002' => '9002'];

        $this->artisan($command)->assertSuccessful();

        foreach ([$notInSystem, $notSent, $unknown] as $user) {
            $this->assertInactive($user);
        }
    }

    public function test_the_same_holds_when_the_super_admin_pulls_one_unit(): void
    {
        $moved = $this->holder('7900001', self::N);
        $gone = $this->holder('7900002', self::N);
        $notSent = $this->holder('7900003', self::N);
        $ofM = $this->holder('7900004', self::M);
        $this->lists['9002'] = ['7900050'];
        $this->lists['9003'] = ['7900051'];
        Unit::query()->whereKey(self::M)->toBase()->update(['is_exported' => false]);
        $this->whereIs = ['7900001' => '9001', '7900002' => self::NOT_ACTIVATED, '7900003' => '9003', '7900004' => self::NOT_ACTIVATED];

        $this->actingAsPersonalNumber(self::SUPER_ADMIN);
        $preview = $this->postJson(self::SYNC . '/preview', ['unit_id' => self::N])->assertOk()->json('data');
        $this->assertSame(
            ['deleted' => 2, 'moved_away' => 1, 'unit_not_sent' => 1, 'unanswered' => 0, 'unchecked' => 0, 'canceled_bookings' => 3],
            Arr::only($preview, ['deleted', 'moved_away', 'unit_not_sent', 'unanswered', 'unchecked', 'canceled_bookings']),
        );

        $counts = $this->postJson(self::SYNC, ['unit_id' => self::N])->assertAccepted()->json('run.counts');
        $this->assertSame([1, 2, 3], [$counts['moved'], $counts['deleted'], $counts['canceled_bookings']], 'as the preview said');

        $this->assertFalse($moved->fresh()->is_deleted);
        $this->assertSame([self::H, ['user']], [(int) $moved->fresh()->unit_id, $moved->fresh()->getRoleNames()->all()]);
        $this->assertInactive($gone);
        $this->assertInactive($notSent);
        $this->assertUntouched($ofM, self::M);
    }

    public function test_the_users_file_tells_the_application_about_both(): void
    {
        $moved = $this->holder('7900001', self::H, ['personal_id' => '300000101', 'phone' => '0501111111']);
        $gone = $this->holder('7900002', self::H, ['personal_id' => '300000102', 'phone' => '0502222222']);
        $this->whereIs['7900001'] = '9002';
        Unit::query()->whereKey(self::N)->toBase()->update(['application_id' => 12]);

        $this->artisan('vatican:sync-users')->assertSuccessful();

        $waiting = [];
        $rows = collect(app(UsersExportService::class)->payload($waiting))->keyBy('personal_id')->map(fn (array $row): array => Arr::except($row, ['created_at', 'updated_at']));
        $this->assertSame([
            '300000101' => ['personal_id' => '300000101', 'phone' => '0501111111', 'unit_id' => 12, 'booking_type_roles' => [['role_id' => 5, 'booking_type_ids' => [2, 3]]], 'department_id' => null],
            '300000102' => ['personal_id' => '300000102', 'phone' => '0502222222', 'unit_id' => 9999, 'booking_type_roles' => [['role_id' => 9999, 'booking_type_ids' => [9999]]], 'department_id' => null],
        ], $rows->only(['300000101', '300000102'])->all());

        User::markRolesExported($waiting);
        $this->assertSame([], app(UsersExportService::class)->payload(), 'each of them is sent once');
    }

    public function test_a_rank_gives_car_booking_only_in_a_unit_that_has_it(): void
    {
        $rank = Rank::query()->create(['vatican_id' => '14', 'name' => 'סרן', 'is_active' => true]);
        $toN = $this->holder('7900001', self::H, ['rank_id' => $rank->id]);
        $toM = $this->holder('7900002', self::H, ['rank_id' => $rank->id]);
        $this->whereIs = ['7900001' => '9002', '7900002' => '9003'];

        $this->artisan('vatican:sync-users')->assertSuccessful();

        $this->assertOnlyUserIn(self::N, $toN, [1, 2, 3]);
        $this->assertOnlyUserIn(self::M, $toM, [2]);
    }

    #[DataProvider('runs')]
    public function test_every_night_the_people_of_the_other_units_are_checked_too(string $command): void
    {
        $listed = $this->holder('7900001', self::N);
        $moved = $this->holder('7900002', self::N);
        $notActivated = $this->holder('7900003', self::N);
        $unknown = $this->holder('7900004', self::N);
        $stillThere = $this->holder('7900005', self::N);
        $noAnswer = $this->holder('7900006', self::N);
        $ofM = $this->holder('7900007', self::M);
        // In the list of N and not here: only the people of חט"ל are created.
        $this->lists['9002'] = ['7900001', '7999999'];
        $this->lists['9003'] = ['7900099'];
        $this->whereIs = ['7900002' => '9003', '7900003' => self::NOT_ACTIVATED, '7900005' => '9002', '7900006' => 500, '7900007' => self::NOT_ACTIVATED];

        $this->artisan($command)->assertSuccessful();

        $this->assertUntouched($listed, self::N);
        $this->assertOnlyUserIn(self::M, $moved, [2]);
        $this->assertInactive($notActivated);
        $this->assertInactive($unknown);
        $this->assertUntouched($stillThere, self::N);
        $this->assertUntouched($noAnswer, self::N);
        $this->assertInactive($ofM);
        $this->assertSame(0, User::query()->whereIn('personal_number', ['7999999', '7900099'])->count());
        $this->assertSame(0, User::query()->where('unit_id', self::H)->where('is_deleted', true)->count(), 'nobody of חט"ל left');
    }

    public function test_who_stays_in_a_unit_that_waits_to_be_sent_again_is_not_touched(): void
    {
        $listed = $this->holder('7900001', self::N);
        $stillThere = $this->holder('7900002', self::N);
        $this->lists['9002'] = ['7900001'];
        $this->whereIs['7900002'] = '9002';
        Unit::query()->whereKey(self::N)->toBase()->update(['is_exported' => false]);

        $this->artisan('vatican:sync-users')->assertSuccessful();

        $this->assertUntouched($listed, self::N);
        $this->assertUntouched($stillThere, self::N);
    }

    public function test_a_person_without_an_activated_unit_is_placed_or_marked_inactive(): void
    {
        // Without a unit, and in a unit that is only in Vatican's list.
        $placed = $this->holder('7900001', null);
        $nowhere = $this->holder('7900002', null);
        $moved = $this->holder('7900003', $this->listedOnlyId);
        $notActivated = $this->holder('7900004', $this->listedOnlyId);
        $noNumber = User::factory()->create(['personal_number' => null, 'unit_id' => null, 'in_app' => true]);
        $noAnswer = $this->holder('7900005', null);
        $this->whereIs = ['7900001' => '9002', '7900002' => self::NOT_ACTIVATED, '7900003' => '9003', '7900004' => self::NOT_ACTIVATED, '7900005' => 500];

        $this->artisan('vatican:sync-users')->assertSuccessful();

        // Their first unit is no move: the roles stay, and the unit's types for users are added.
        $placed->refresh();
        $this->assertSame([false, self::N], [$placed->is_deleted, (int) $placed->unit_id]);
        $this->assertEqualsCanonicalizing(['user', 'admin', 'approver', 'vice_approver'], $placed->getRoleNames()->all());
        $this->assertEqualsCanonicalizing(['admin_1', 'approver_2', 'vice_approver_3', 'user_4', 'user_1', 'user_2', 'user_3'], $placed->permissions()->pluck('name')->all());
        $this->assertStaysAsItWas($this->ownRequest($placed));

        $this->assertInactive($nowhere);
        $this->assertOnlyUserIn(self::M, $moved, [2]);
        $this->assertInactive($notActivated);
        $this->assertInactive($noNumber);
        $this->assertSame([false, null], [$noAnswer->fresh()->is_deleted, $noAnswer->fresh()->unit_id]);
    }

    public function test_a_super_admin_who_moved_stays_one_and_who_left_does_not(): void
    {
        $moved = $this->createPerson('7900001', RoleEnum::SUPER_ADMIN);
        $request = $this->booking(7910001, $moved->id);
        $gone = $this->createPerson('7900002', RoleEnum::SUPER_ADMIN);
        $this->whereIs = ['7900001' => '9002', '7900002' => self::NOT_ACTIVATED];

        $this->artisan('vatican:sync-users')->assertSuccessful();

        $this->assertSame([false, self::N, true], [$moved->fresh()->is_deleted, (int) $moved->fresh()->unit_id, $moved->fresh()->isSuperAdmin()]);
        $this->assertCanceledWithTheMove($request);
        $this->assertSame([true, []], [$gone->fresh()->is_deleted, $gone->fresh()->getRoleNames()->all()]);
    }

    //----------------------------- The open requests of who moved --------------------------------//

    /** @return array<string, array{0: int, 1: int}> the unit they leave and the one they are in now: missing from the list of חט"ל, or new in it */
    public static function moves(): array
    {
        return ['out of חט"ל' => [self::H, self::N], 'into חט"ל' => [self::N, self::H]];
    }

    /** Whatever unit the request is saved under: one that came from the application is saved here under חט"ל, also of a person of another unit. */
    #[DataProvider('moves')]
    public function test_every_open_request_of_who_moved_is_canceled(int $from, int $to): void
    {
        $user = User::factory()->create(['personal_number' => '7900001', 'unit_id' => $from, 'in_app' => true]);
        $user->assignRole(RoleEnum::USER->value);
        $to === self::H ? $this->lists['9001'][] = '7900001' : $this->whereIs['7900001'] = '9002';

        $open = [
            $this->booking(7910001, $user->id, null, $from),
            $this->booking(7910002, $user->id, null, $from, 3, StatusBookingEnum::PROCESSING),
            $this->booking(7910003, $user->id, null, $from, 1, StatusBookingEnum::APPROVED),
            $this->booking(7910004, $user->id, null, $from, 8, StatusBookingEnum::CONTROL_OFFICER_APPROVED),
            $this->booking(7910005, $user->id, null, $from, 10, StatusBookingEnum::WAITING_FOR_EXTERNAL_PARTY),
            $this->booking(7910006, $user->id, null, $from, 11, StatusBookingEnum::WAITING_FOR_CANCELLATION_APPROVAL),
            $haircut = $this->booking(7910007, $user->id, null, $from, 5, StatusBookingEnum::APPROVED_BY_BARBER),
            $this->booking(7910008, $user->id, null, self::M),
            $this->booking(7910015, $user->id, null, $to),
        ];
        $onlyHere = $this->booking(7910009, $user->id, null, $from, 14, StatusBookingEnum::INTERVIEW_ASSIGNMENT);
        BarberBooking::create(['booking_id' => $haircut->id, 'user_id' => $user->id, 'date' => now()->addDay()->toDateString(), 'start_time' => '10:00', 'end_time' => '10:45', 'is_deleted' => false]);
        $stay = [
            $this->booking(7910011, $user->id, null, $from, 2, StatusBookingEnum::REJECTED),
            $this->booking(7910012, $user->id, null, $from, 2, StatusBookingEnum::COMPLETED),
            $this->booking(7910013, $user->id, null, $from, 11, StatusBookingEnum::CANCELED_BY_APPROVER),
            $this->booking(7910014, $user->id, null, $from, 5, StatusBookingEnum::CANCELED_BY_BARBER),
            // Somebody else's, in the same unit.
            $this->booking(7910016, (int) User::where('personal_number', self::PLAIN_USER)->value('id'), null, $from),
        ];

        $this->artisan('vatican:sync-users')->assertSuccessful();

        $this->assertSame([$to, false], [(int) $user->fresh()->unit_id, $user->fresh()->is_deleted]);
        $this->assertSame(10, VaticanSyncRun::query()->sole()->counts['canceled_bookings']);

        foreach ([...$open, $onlyHere] as $booking) {
            $this->assertCanceledWithTheMove($booking);
            $this->assertSame([[StatusBookingEnum::CANCELED_BY_USER->value, 'system', (int) $user->id]], ApplicationLog::query()->where('booking_id', $booking->id)->get()->map(fn (ApplicationLog $log): array => [(int) $log->status_id, $log->source, (int) $log->user_id])->all());
            $audit = AuditLog::query()->where('action', 'booking.canceled_requester_moved')->where('booking_serial', $booking->serial_number)->sole();
            $this->assertSame([(int) $booking->status_id, 'automation'], [$audit->before['status_id'], $audit->source]);
            $this->assertStringContainsString(Unit::query()->find($to)->displayName(), $audit->reason);
        }

        $this->assertTrue((bool) BarberBooking::query()->where('booking_id', $haircut->id)->value('is_deleted'), 'the time is free again');
        array_map($this->assertStaysAsItWas(...), $stay);

        // The application hears of each one in the booking status file; it does not know the clearance request at all.
        [$rows] = app(BookingStatusExportService::class)->waitingRows();
        $this->assertEqualsCanonicalizing(array_map(fn (Booking $booking): int => (int) $booking->serial_number, $open), array_keys($rows));

        foreach ($rows as $row) {
            $this->assertSame([StatusBookingEnum::CANCELED_BY_USER->value, OpenBookingCancellationService::MOVED_BOOKING_COMMENT], [$row['status_id'], $row['comment']]);
        }

        // A request they opened after the move; the next night finds them in their unit, and nothing more is canceled or written.
        $request = $this->booking(7910020, $user->id, null, $to);
        $to === self::H ?: $this->lists['9002'] = ['7900001'];
        $this->artisan('vatican:sync-users')->assertSuccessful();

        array_map($this->assertCanceledWithTheMove(...), $open);
        $this->assertStaysAsItWas($request);
    }

    public function test_who_left_and_who_moved_each_get_their_own_comment(): void
    {
        $moved = $this->holder('7900001');
        $gone = $this->holder('7900002');
        $this->whereIs['7900001'] = '9002';

        $this->artisan('vatican:sync-users')->assertSuccessful();

        $comments = fn (User $user): array => Comment::query()->where('user_id', $user->id)->pluck('comment', 'booking_id')->all();
        $this->assertSame([$this->ownRequest($moved)->id => 'בקשה זו בוטלה עקב משתמש שאינו זמין במערכת.'], $comments($moved));
        $this->assertSame([$this->ownRequest($gone)->id => 'בקשה בוטלה באופן אוטומטי עקב משתמש שאינו פעיל במערכת'], $comments($gone));
    }

    public function test_a_unit_without_a_vatican_unit_has_nothing_to_be_compared_with(): void
    {
        $user = $this->holder('7900001', self::R);
        $this->whereIs['7900001'] = self::NOT_ACTIVATED;

        $this->artisan('vatican:sync-users')->assertSuccessful();

        $this->assertUntouched($user, self::R);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/api/users/7900001'));
    }

    public function test_a_failed_list_touches_nobody_and_an_empty_one_asks_about_each_person(): void
    {
        $failed = $this->holder('7900001', self::N);
        $there = $this->holder('7900002', self::M);
        $gone = $this->holder('7900003', self::M);
        $noNumber = User::factory()->create(['personal_number' => null, 'personal_id' => '300000777', 'unit_id' => self::M]);
        $this->lists['9002'] = 500;
        $this->lists['9003'] = [];
        $this->whereIs = ['7900001' => self::NOT_ACTIVATED, '7900002' => '9003', '7900003' => self::NOT_ACTIVATED];

        $this->artisan('vatican:sync-users')->assertSuccessful();

        $this->assertUntouched($failed, self::N);
        $this->assertUntouched($there, self::M);
        $this->assertInactive($gone);
        $this->assertFalse($noNumber->fresh()->is_deleted, 'an empty list says nothing about somebody Vatican cannot be asked about');
    }

    public function test_an_application_name_is_what_makes_a_unit_activated(): void
    {
        // Vatican's list left N out tonight: N is still a unit of this system. M was taken out of it.
        $toN = $this->holder('7900001');
        $toM = $this->holder('7900002');
        Unit::query()->whereKey(self::N)->toBase()->update(['is_active' => false]);
        Unit::query()->whereKey(self::M)->toBase()->update(['application_name' => '']);
        $this->whereIs = ['7900001' => '9002', '7900002' => '9003'];

        $this->artisan('vatican:sync-users')->assertSuccessful();

        $this->assertOnlyUserIn(self::N, $toN, [2, 3]);
        $this->assertInactive($toM);
    }

    public function test_a_unit_given_by_name_alone_is_found_and_an_unknown_name_takes_nothing(): void
    {
        $byName = $this->holder('7900001');
        $unclear = $this->holder('7900002');
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return match (true) {
                $path === '/api/systems/login' => Http::response(['access_token' => 'vatican-token']),
                $path === '/api/users' => Http::response((int) $query['page'] === 1 ? array_map(fn (string $number): array => ['personalNumber' => $number], $this->lists[$query['unitId']] ?? []) : []),
                default => Http::response([['personalNumber' => basename($path), 'unit' => basename($path) === '7900001' ? 'יחידה  9002' : 'שם שאין ברשימה']]),
            };
        });

        $this->artisan('vatican:sync-users')->assertSuccessful();

        $this->assertOnlyUserIn(self::N, $byName, [2, 3]);
        $this->assertUntouched($unclear, self::H);
    }

    public function test_more_people_than_one_job_checks_are_all_checked(): void
    {
        $this->lists['9002'] = ['7999999'];

        foreach (['N' => self::N, 'none' => null] as $unitId) {
            User::factory()->count(VaticanSyncService::ASKED_SLICE_ROWS + 3)->create(['unit_id' => $unitId, 'in_app' => true]);
        }

        $this->artisan('vatican:sync-users')->assertSuccessful();

        $this->assertSame(2 * (VaticanSyncService::ASKED_SLICE_ROWS + 3), User::query()->where('is_deleted', true)->count());
        $this->assertSame(2 * (VaticanSyncService::ASKED_SLICE_ROWS + 3), VaticanSyncRun::query()->sole()->counts['deleted']);
        $this->assertSame(VaticanSyncRun::COMPLETED, VaticanSyncRun::query()->sole()->status);
    }

    public function test_the_dry_run_and_the_preview_count_everybody_and_save_nothing(): void
    {
        $moved = $this->holder('7900001', self::N);
        $gone = $this->holder('7900002', self::N);
        $this->whereIs = ['7900001' => '9003'];

        $this->withoutMockingConsoleOutput();
        $this->assertSame(0, Artisan::call('vatican:sync-users', ['--dry-run' => true]));
        $output = Artisan::output();
        $this->assertMatchesRegularExpression('/\| moved\s+\| 1\s/', $output);
        $this->assertMatchesRegularExpression('/\| deleted\s+\| 1\s/', $output);
        $this->assertStringContainsString('nothing was saved', $output);

        $counts = $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::SYNC . '/preview')->assertOk()->json('data');
        $this->assertSame([1, 1, 0, 2], [$counts['moved_away'], $counts['deleted'], $counts['unanswered'], $counts['canceled_bookings']]);
        // Of חט"ל alone, nobody moved or left.
        $counts = $this->postJson(self::SYNC . '/preview', ['unit_id' => self::H])->assertOk()->json('data');
        $this->assertSame([0, 0, 0], [$counts['moved_away'], $counts['deleted'], $counts['canceled_bookings']]);

        $this->assertUntouched($moved, self::N);
        $this->assertUntouched($gone, self::N);
    }

    /** The preview answers a browser: it stops asking in time and says how many are left for the pull itself. */
    public function test_the_preview_stops_asking_in_time_and_the_pull_checks_everybody(): void
    {
        $this->lists['9002'] = ['7999999'];
        $people = collect(['7900001', '7900002', '7900003', '7900004', '7900005'])->map(fn (string $number): User => $this->holder($number, self::N));
        $this->secondsPerPerson = intdiv(VaticanSyncService::PREVIEW_ASKS_SECONDS, 2) + 1;

        $this->actingAsPersonalNumber(self::SUPER_ADMIN);
        $counts = $this->postJson(self::SYNC . '/preview', ['unit_id' => self::N])->assertOk()->json('data');
        $this->assertSame([2, 3], [$counts['deleted'], $counts['unchecked']]);

        $this->postJson(self::SYNC, ['unit_id' => self::N])->assertAccepted();
        $people->each(fn (User $user) => $this->assertInactive($user));
    }
}
