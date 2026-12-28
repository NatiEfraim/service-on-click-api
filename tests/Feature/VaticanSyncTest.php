<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Enums\StatusBookingEnum;
use App\Jobs\RunVaticanSyncJob;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Department;
use App\Models\Unit;
use App\Models\User;
use App\Models\VaticanSyncRun;
use App\Services\BookingStatusExportService;
use App\Services\OpenBookingCancellationService;
use App\Services\VaticanSyncService;
use Illuminate\Support\Arr;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/**
 * The two nightly Vatican commands: vatican:sync-units (00:00) and vatican:sync-users (00:15).
 * Unit 1 (H) is seeded as חט"ל: the units sync links it to Vatican's חט"ל by name, and the users sync fills it.
 */
class VaticanSyncTest extends ManagementTestCase
{
    private const HATAL = '9001';

    private const SUPER = '/api/bookings-super-admin-management';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.vatican.url' => 'http://vatican.test', 'services.vatican.token' => 'vatican-secret']);
        Log::spy();
    }

    /** Vatican with these units and, for חט"ל, these pages of people. */
    private function fakeVatican(array $units, array $pages = []): void
    {
        Http::fake(function (Request $request) use ($units, $pages) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return match (true) {
                $path === '/api/systems/login' => Http::response(['access_token' => 'vatican-token']),
                $path === '/api/units' => Http::response($units),
                $path === '/api/users' && ($query['unitId'] ?? null) === self::HATAL => Http::response($pages[(int) $query['page'] - 1] ?? []),
                default => Http::response(['message' => 'not found'], 404),
            };
        });
    }

    private function units(): array
    {
        return [
            // As Vatican names them: the unit's number at the end (and here gershayim instead of a plain quote).
            ['value' => self::HATAL, 'name' => 'חט״ל 99'],
            ['value' => '9002', 'name' => 'כנף צפון 12'],
        ];
    }

    private function person(string $personalNumber, string $first, string $last, ?string $personalId = null, ?string $phone = null): array
    {
        return ['personalNumber' => $personalNumber, 'firstName' => $first, 'surname' => $last, 'personalId' => $personalId, 'phoneNumber' => $phone];
    }

    public function test_the_units_are_copied_updated_and_deactivated_and_hatal_is_linked_by_name(): void
    {
        $this->vaticanUnit('יחידה שנסגרה', '9003');
        $this->vaticanUnit('שם ישן', '9002');
        $this->fakeVatican($this->units());

        $this->artisan('vatican:sync-units')->assertSuccessful();

        // Kept as Vatican spells them, number included.
        $this->assertDatabaseHas('units', ['id' => 1, 'vatican_id' => self::HATAL, 'vatican_name' => 'חט״ל 99', 'is_active' => true, 'in_system' => true]);
        $this->assertDatabaseHas('units', ['vatican_id' => '9002', 'vatican_name' => 'כנף צפון 12', 'is_active' => true, 'in_system' => false]);
        $this->assertDatabaseHas('units', ['vatican_id' => '9003', 'is_active' => false]);
        $this->assertSame(1, Unit::withVatican()->where('vatican_id', self::HATAL)->count(), 'חט"ל is one row, not two');

        // Our unit 1 is חט"ל (with a plain quote): linked to Vatican's חט״ל (with gershayim); no other unit of ours matched.
        $this->assertSame(self::HATAL, Unit::find(1)->vatican_id);
        $this->assertSame(1, Unit::query()->whereNotNull('vatican_id')->count());

        // Running it again changes nothing and links nothing twice.
        $this->artisan('vatican:sync-units')->assertSuccessful();
        $this->assertSame(1, Unit::query()->whereNotNull('vatican_id')->count());
    }

    public function test_vatican_numbers_its_unit_names_and_its_deleted_units_are_left_out(): void
    {
        // As the real Vatican answers: id/name/sap_id/deleted_at, and every name ends with the unit's number.
        $this->fakeVatican([
            ['id' => 1, 'name' => 'חט"ל 99', 'sap_id' => null, 'deleted_at' => null],
            ['id' => 2, 'name' => 'חטיבה 40', 'sap_id' => null, 'deleted_at' => null],
            ['id' => 3, 'name' => 'יחידה שנמחקה 7', 'sap_id' => null, 'deleted_at' => '2026-01-01 00:00:00'],
        ]);

        $this->artisan('vatican:sync-units')->assertSuccessful();

        $this->assertSame('1', Unit::find(1)->vatican_id, 'our חט"ל is Vatican\'s חט"ל 99');
        $this->assertNull(Unit::withVatican()->where('vatican_id', '3')->first(), 'deleted in Vatican');
    }

    public function test_two_numbered_units_of_one_name_are_not_guessed_between(): void
    {
        $this->fakeVatican([['id' => 1, 'name' => 'חט"ל 99'], ['id' => 5, 'name' => 'חט"ל 12']]);

        $this->artisan('vatican:sync-units')->assertSuccessful();
        $this->assertNull(Unit::find(1)->vatican_id, 'two candidates: nothing linked');

        $this->artisan('vatican:sync-users')->assertFailed();
    }

    public function test_hatal_is_found_by_its_full_name_number_included(): void
    {
        // Another numbered חט"ל is not ours: VATICAN_HATAL_UNIT_NAME names the one (default "חט"ל 99").
        $this->fakeVatican([['value' => '5', 'name' => 'חט"ל 12'], ['value' => self::HATAL, 'name' => 'חט"ל 99']], [[$this->person(self::PLAIN_USER, 'דנה', 'כהן')]]);
        $this->artisan('vatican:sync-units')->assertSuccessful();
        Unit::withVatican()->where('in_system', false)->where('vatican_id', self::HATAL)->delete();
        Unit::query()->whereKey(1)->update(['vatican_id' => self::HATAL, 'vatican_name' => 'חט"ל 99']); // two candidates by name: linked by hand

        $this->artisan('vatican:sync-users --dry-run')->expectsOutputToContain('חט"ל 99')->assertSuccessful();

        config(['services.vatican.hatal_unit_name' => 'חט"ל']);
        $this->artisan('vatican:sync-users --dry-run')->assertFailed(); // the name without its number is not Vatican's
    }

    public function test_the_ids_and_names_are_read_in_either_spelling(): void
    {
        $this->fakeVatican(['data' => [['id' => 7, 'label' => 'בסיס'], ['value' => '8'], ['name' => 'בלי מזהה']]]);

        $this->artisan('vatican:sync-units')->assertSuccessful();

        $this->assertSame(['7' => 'בסיס'], Unit::withVatican()->where('in_system', false)->pluck('vatican_name', 'vatican_id')->all(), 'an item without both is skipped');
    }

    public function test_a_failed_or_empty_unit_list_changes_nothing(): void
    {
        $this->vaticanUnit('כנף צפון', '9002');

        $this->fakeVatican([]);
        $this->artisan('vatican:sync-units')->assertFailed();

        Http::fake(fn () => throw new ConnectionException('Vatican is down'));
        $this->artisan('vatican:sync-units')->assertFailed();

        $this->assertTrue(Unit::withVatican()->where('vatican_id', '9002')->value('is_active'));
    }

    private function booking(int $serial, int $userId, int $statusId, ?int $handlerId = null): Booking
    {
        return Booking::create([
            'serial_number' => $serial, 'unit_id' => 1, 'booking_type_id' => 11, 'user_id' => $userId, 'handler_user_id' => $handlerId,
            'status_id' => $statusId, 'ext_status_id' => $statusId, 'status_source' => 'external', 'status_changed_at' => now(), 'version' => 1,
            'is_status_exported' => true,
        ]);
    }

    public function test_the_people_of_hatal_are_updated_created_and_everyone_who_left_is_marked_inactive_but_the_super_admins(): void
    {
        $this->fakeVatican($this->units(), [
            [
                // Already here: name and phone come from Vatican.
                $this->person(self::PLAIN_USER, 'דנה', 'כהן', '123456782', '054-1234567'),
                // New.
                $this->person('7700001', 'יוסי', 'לוי', '000000018', '0521111111'),
            ],
            [
                // An inactive person who came back: no role left from the day they left.
                $this->person('7700002', 'רון', 'בר'),
                // Not a personal number: skipped.
                $this->person('12', 'א', 'ב'),
            ],
        ]);
        User::factory()->create(['personal_number' => '7700002', 'unit_id' => 1, 'is_deleted' => true]);
        // Everybody was sent to the application before, but the person without a role: the application never had them.
        User::query()->where('personal_number', '!=', self::NO_ROLE)->update(['in_app' => true]);
        $goneId = (int) User::where('personal_number', self::OTHER_PLAIN_USER)->value('id');
        $this->tokenFor(self::OTHER_PLAIN_USER);
        $received = $this->booking(990001, $goneId, StatusBookingEnum::RECEIVED->value);
        $approved = $this->booking(990003, $goneId, StatusBookingEnum::APPROVED->value);
        $completed = $this->booking(990004, $goneId, StatusBookingEnum::COMPLETED->value);
        // A booking of somebody who stays, handled by the person who left: it stays open, its handler emptied.
        $handled = $this->booking(990002, (int) User::where('personal_number', self::PLAIN_USER)->value('id'), StatusBookingEnum::RECEIVED->value, $goneId);

        $this->artisan('vatican:sync-units')->assertSuccessful();
        $this->artisan('vatican:sync-users')->assertSuccessful();

        $known = User::where('personal_number', self::PLAIN_USER)->first();
        $this->assertSame('דנה כהן', $known->full_name);
        $this->assertSame('0541234567', $known->phone);
        $this->assertFalse($known->is_deleted);

        $new = User::where('personal_number', '7700001')->first();
        $this->assertSame(1, (int) $new->unit_id);
        $this->assertSame('000000018', $new->personal_id);
        $this->assertTrue($new->hasRole(RoleEnum::USER->toSpatieRoleName()), 'a plain user');

        $back = User::where('personal_number', '7700002')->first();
        $this->assertFalse($back->is_deleted, 'back from Vatican');
        $this->assertTrue($back->hasRole(RoleEnum::USER->toSpatieRoleName()), 'back as a plain user');
        $this->assertFalse($back->is_exported_role, 'the application hears they are back');
        $this->assertNull(User::where('personal_number', '12')->first());

        // Not in Vatican: everybody of unit 1, the super admin too, is marked inactive - kept in the database - with every role and permission taken ...
        foreach ([self::OTHER_PLAIN_USER, self::NO_ROLE, self::SUPER_ADMIN, self::ADMIN, self::APPROVER, self::VICE_APPROVER] as $left) {
            $user = User::where('personal_number', $left)->first();
            $this->assertNotNull($user, "{$left} stays in the database");
            $this->assertTrue($user->is_deleted, "{$left} is inactive");
            $this->assertSame($left === self::NO_ROLE, $user->is_exported_role, $left === self::NO_ROLE ? 'the application never had them: nothing to send' : "{$left} waits for the users file");
            $this->assertSame([], $user->getRoleNames()->all(), "{$left} has no role");
            $this->assertSame([], $user->getAllPermissions()->pluck('name')->all(), "{$left} has no permission");
        }
        $this->assertDatabaseMissing('oauth_access_tokens', ['user_id' => $goneId]);

        // ... their open bookings canceled by user, with a comment that says why, and sent to the application; a closed one stays as it was ...
        foreach ([$received, $approved] as $open) {
            $this->assertDatabaseHas('bookings', ['id' => $open->id, 'status_id' => StatusBookingEnum::CANCELED_BY_USER->value, 'is_status_exported' => false]);
            $this->assertDatabaseHas('comments', ['booking_id' => $open->id, 'user_id' => $goneId, 'comment' => OpenBookingCancellationService::RETIRED_BOOKING_COMMENT]);
            $this->assertDatabaseHas('application_logs', ['booking_id' => $open->id, 'status_id' => StatusBookingEnum::CANCELED_BY_USER->value, 'source' => 'system', 'user_id' => $goneId]);
        }
        // The booking status file carries the comment, so the managers read it in the application too.
        [$statusRows] = app(BookingStatusExportService::class)->waitingRows();
        foreach ([$received, $approved] as $open) {
            $this->assertSame(['status_id' => StatusBookingEnum::CANCELED_BY_USER->value, 'comment' => 'בקשה בוטלה באופן אוטומטי עקב משתמש שאינו פעיל במערכת'], Arr::only($statusRows[$open->serial_number], ['status_id', 'comment']));
        }
        $this->assertDatabaseHas('bookings', ['id' => $completed->id, 'status_id' => StatusBookingEnum::COMPLETED->value, 'is_status_exported' => true]);
        $this->assertSame(0, Booking::query()->whereIn('user_id', User::where('is_deleted', true)->pluck('id'))->whereNotIn('status_id', StatusBookingEnum::terminalIds())->count(), 'no open booking of an inactive person');

        // ... and a booking they handle goes back to nobody.
        $this->assertDatabaseHas('bookings', ['id' => $handled->id, 'handler_user_id' => null, 'status_id' => StatusBookingEnum::RECEIVED->value]);

        $counts = VaticanSyncRun::query()->where('kind', 'users')->latest('id')->first()->counts;
        $this->assertSame(6, $counts['deleted']);
        $this->assertArrayNotHasKey('kept_super_admin', $counts);
        $this->assertGreaterThanOrEqual(2, $counts['canceled_bookings']);
    }

    public function test_someone_vatican_lists_in_hatal_moves_into_it_as_a_plain_user_without_their_old_department(): void
    {
        $department = Department::query()->create(['unit_id' => 2, 'name' => 'מחשוב', 'is_active' => true]);
        $other = User::factory()->create(['personal_number' => '7700003', 'unit_id' => 2, 'department_id' => $department->id]);
        $other->assignRole(RoleEnum::USER->value);
        $approver = $this->createPerson('7700004', RoleEnum::APPROVER, ['unit_id' => 2, 'department_id' => $department->id]);
        $super = $this->createPerson('7700005', RoleEnum::SUPER_ADMIN, ['unit_id' => 2]);
        User::query()->whereIn('id', [$other->id, $approver->id, $super->id])->update(['is_exported_role' => true]);
        $this->fakeVatican($this->units(), [[
            $this->person(self::PLAIN_USER, 'דנה', 'כהן'), $this->person('7700003', 'גל', 'אור'), $this->person('7700004', 'רז', 'טל'), $this->person('7700005', 'נועה', 'בר'),
        ]]);

        $this->artisan('vatican:sync-units')->assertSuccessful();
        $this->artisan('vatican:sync-users')->assertSuccessful();

        $other->refresh();
        $this->assertSame(1, (int) $other->unit_id);
        $this->assertNull($other->department_id, 'the department belonged to the old unit');
        $this->assertSame('גל אור', $other->full_name);
        $this->assertFalse($other->is_exported_role, 'the application hears of the move');

        // A role holder moved by Vatican keeps no role of the old unit: a plain user, requesting the types of the new one.
        $approver->refresh();
        $this->assertSame(1, (int) $approver->unit_id);
        $this->assertNull($approver->department_id);
        $this->assertFalse($approver->is_deleted);
        $this->assertSame([RoleEnum::USER->toSpatieRoleName()], $approver->getRoleNames()->all());
        $permissions = $approver->getAllPermissions()->pluck('name');
        $this->assertNotEmpty($permissions);
        $this->assertTrue($permissions->every(fn (string $name): bool => str_starts_with($name, 'user_')), 'requester permissions only: ' . $permissions->implode(', '));
        $this->assertFalse($approver->is_exported_role);
        $this->assertSame(1, AuditLog::query()->where('action', 'user.move')->where('entity_id', $approver->actorId())->count());

        // A super admin covers every unit: moved, still a super admin.
        $super->refresh();
        $this->assertSame(1, (int) $super->unit_id);
        $this->assertTrue($super->isSuperAdmin());

        $this->assertSame(3, VaticanSyncRun::query()->where('kind', 'users')->latest('id')->first()->counts['moved']);
    }

    /** Vatican's people per Vatican unit id, read on every call so a test can change them between two syncs. */
    private array $vaticanPeople = [];

    private function fakePeople(): void
    {
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return match (true) {
                $path === '/api/systems/login' => Http::response(['access_token' => 'vatican-token']),
                $path === '/api/users' => Http::response((int) ($query['page'] ?? 1) === 1 ? ($this->vaticanPeople[$query['unitId'] ?? ''] ?? []) : []),
                default => Http::response(['message' => 'not found'], 404),
            };
        });
    }

    public function test_a_role_holder_vatican_moved_ends_a_plain_user_in_the_new_unit_whichever_unit_is_synced_first(): void
    {
        Unit::withVatican()->whereKey(1)->update(['vatican_id' => self::HATAL, 'vatican_name' => 'חט"ל 99', 'in_system' => true, 'is_active' => true, 'is_deleted' => false, 'is_exported' => true]);
        Unit::withVatican()->whereKey(2)->update(['vatican_id' => '9002', 'vatican_name' => 'כנף צפון 12', 'in_system' => true, 'is_active' => true, 'is_deleted' => false, 'is_exported' => true]);
        $this->fakePeople();
        $sync = app(VaticanSyncService::class);
        $this->vaticanPeople[self::HATAL] = [$this->person(self::PLAIN_USER, 'דנה', 'כהן')];

        // חט"ל first: Vatican moved the approver, so he is not in its list and becomes inactive; then his new unit brings him back there.
        $hatalFirst = $this->createPerson('7700006', RoleEnum::APPROVER);
        $this->vaticanPeople['9002'] = [$this->person('7700006', 'אבי', 'כץ')];
        $sync->syncUsers(Unit::find(1));
        $this->assertTrue($hatalFirst->fresh()->is_deleted);
        $sync->syncUsers(Unit::find(2));

        // The new unit first: the barber is moved there; then חט"ל no longer counts him as its own.
        $newUnitFirst = $this->createPerson('7700007', RoleEnum::BARBER);
        $this->vaticanPeople['9002'][] = $this->person('7700007', 'רון', 'גל');
        $sync->syncUsers(Unit::find(2));
        $sync->syncUsers(Unit::find(1));

        foreach ([$hatalFirst, $newUnitFirst] as $person) {
            $person->refresh();
            $this->assertFalse($person->is_deleted, "{$person->personal_number} is active");
            $this->assertSame(2, (int) $person->unit_id, "{$person->personal_number} is in the new unit");
            $this->assertSame([RoleEnum::USER->toSpatieRoleName()], $person->getRoleNames()->all(), "{$person->personal_number} is a plain user");
            $this->assertSame([], $person->getAllPermissions()->pluck('name')->reject(fn (string $name): bool => str_starts_with($name, 'user_'))->values()->all(), "{$person->personal_number} manages nothing");
        }
    }

    public function test_the_nightly_run_goes_through_the_queue_and_is_not_started_twice(): void
    {
        $this->fakeVatican($this->units(), [[$this->person(self::PLAIN_USER, 'דנה', 'כהן')]]);
        $this->artisan('vatican:sync-units')->assertSuccessful();
        Queue::fake();

        $this->artisan('vatican:sync-users')->expectsOutputToContain('Queued as run')->assertSuccessful();

        Queue::assertPushed(RunVaticanSyncJob::class, fn (RunVaticanSyncJob $job): bool => $job->step === 0);
        $this->assertSame(VaticanSyncRun::QUEUED, VaticanSyncRun::query()->where('kind', 'users')->value('status'));

        $this->artisan('vatican:sync-users')->expectsOutputToContain('already running')->assertFailed();
        Queue::assertPushed(RunVaticanSyncJob::class, 1);
    }

    public function test_the_people_go_300_at_a_time_and_the_people_who_left_in_parts_too(): void
    {
        $sync = app(VaticanSyncService::class);
        $this->assertSame([300, 300, 50], array_map('count', $sync->slices('users', array_fill(0, 650, ['personal_number' => '7700001', 'personal_id' => null]))));

        $listed = [['personal_number' => self::PLAIN_USER, 'personal_id' => null]];
        $gone = User::query()->where('unit_id', 1)->where('is_deleted', false)->where('personal_number', '!=', self::PLAIN_USER)
            ->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $this->assertContains((int) User::where('personal_number', self::SUPER_ADMIN)->value('id'), $gone, 'a super admin goes like anybody else');
        $this->assertGreaterThan(2, count($gone));

        $first = $sync->goneIds(Unit::find(1), $listed, 0, 2);
        $this->assertSame(array_slice($gone, 0, 2), $first);
        $this->assertSame(array_slice($gone, 2), $sync->goneIds(Unit::find(1), $listed, max($first)));
    }

    public function test_a_failed_page_or_an_empty_unit_deletes_nobody(): void
    {
        $people = User::query()->count();
        $this->artisan('vatican:sync-users')->assertFailed(); // no units synced yet: nothing to go by

        $this->fakeVatican($this->units(), []);
        $this->artisan('vatican:sync-units')->assertSuccessful();
        $this->artisan('vatican:sync-users')->assertFailed();

        Http::fake([
            'vatican.test/api/systems/login' => Http::response(['access_token' => 'vatican-token']),
            'vatican.test/api/users*' => Http::response(['message' => 'boom'], 500),
        ]);
        $this->artisan('vatican:sync-users')->assertFailed();

        $this->assertSame($people, User::query()->count());
    }

    public function test_the_users_sync_needs_our_unit_linked_to_hatal(): void
    {
        $this->fakeVatican($this->units(), [[$this->person(self::PLAIN_USER, 'דנה', 'כהן')]]);
        $this->artisan('vatican:sync-units')->assertSuccessful();
        Unit::query()->whereKey(1)->update(['vatican_id' => null]);
        $people = User::query()->count();

        $this->artisan('vatican:sync-users')->assertFailed();
        $this->assertSame($people, User::query()->count());
    }

    public function test_a_dry_run_asks_vatican_shows_the_counts_and_saves_nothing(): void
    {
        $this->fakeVatican($this->units(), [[$this->person(self::PLAIN_USER, 'דנה', 'כהן'), $this->person('7700001', 'יוסי', 'לוי')]]);

        $this->artisan('vatican:sync-units --dry-run')
            ->expectsOutputToContain('DRY RUN')
            ->expectsOutputToContain('nothing was saved')
            ->assertSuccessful();

        $this->assertSame(0, Unit::withVatican()->where('in_system', false)->count());
        $this->assertNull(Unit::find(1)->vatican_id);

        // For real, so the users sync has חט"ל; then the users as a dry run.
        $this->artisan('vatican:sync-units')->assertSuccessful();
        $people = User::query()->count();
        $this->artisan('vatican:sync-users --dry-run')->expectsOutputToContain('nothing was saved')->assertSuccessful();

        $this->assertNull(User::where('personal_number', '7700001')->first(), 'not created');
        $this->assertSame($people, User::query()->count(), 'nobody deleted');
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'unitId=' . self::HATAL));
    }

    public function test_a_dry_run_can_write_an_excel_report_of_who_changes(): void
    {
        $this->fakeVatican($this->units(), [[$this->person(self::PLAIN_USER, 'דנה', 'כהן'), $this->person('7700001', 'יוסי', 'לוי')]]);
        $this->artisan('vatican:sync-units')->assertSuccessful();

        $path = tempnam(sys_get_temp_dir(), 'vat') . '.xlsx';
        $this->artisan('vatican:sync-users', ['--dry-run' => true, '--report' => $path])->assertSuccessful();

        $this->assertFileExists($path);
        $this->assertGreaterThan(0, filesize($path));
        $this->assertNull(User::where('personal_number', '7700001')->first(), 'still a dry run');
        @unlink($path);
    }

    public function test_vatican_only_units_stay_out_of_the_system_until_one_is_created_from_the_list(): void
    {
        $before = Unit::query()->count();
        $this->fakeVatican($this->units());
        $this->artisan('vatican:sync-units')->assertSuccessful();

        // One table, but the system sees its own units only.
        $this->assertSame($before, Unit::query()->count());
        $wing = Unit::withVatican()->where('vatican_id', '9002')->first();
        $this->assertFalse($wing->in_system);
        $this->assertSame((int) $wing->id, (int) $wing->application_id, 'never sent to the application, yet it answers to its own id - never null (2026-12-14)');
        $this->actingAsPersonalNumber(self::SUPER_ADMIN)->getJson('/api/bookings-super-admin-management/org')->assertJsonMissing(['vatican_id' => '9002']);

        // Created from the list: that very row joins the system.
        $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson('/api/bookings-super-admin-management/org/units', ['code' => 'W', 'vatican_id' => '9002'])->assertSuccessful();

        $wing->refresh();
        $this->assertTrue($wing->in_system);
        $this->assertSame('W', $wing->name);
        $this->assertSame((int) $wing->id, (int) $wing->application_id, 'joins the system with the number it had on the list: its own id');
        $this->assertFalse($wing->is_exported, 'waits for the next org file');
        $this->assertSame(1, Unit::withVatican()->where('vatican_id', '9002')->count());
        $this->assertSame($before + 1, Unit::query()->count());
    }

    /** Saves the unit as the organization screen's edit dialog does, with this vatican_id. */
    private function saveUnit(int $id, string $name, ?string $vaticanId)
    {
        return $this->actingAsPersonalNumber(self::SUPER_ADMIN)
            ->putJson(self::SUPER . "/org/units/{$id}", ['code' => Unit::find($id)->name, 'name' => $name, 'vatican_id' => $vaticanId]);
    }

    public function test_a_unit_the_units_sync_could_not_link_is_linked_on_the_organization_screen(): void
    {
        // Two numbered חט"ל: the units sync does not guess between them, so the users sync has no unit to fill.
        $this->fakeVatican([['value' => self::HATAL, 'name' => 'חט"ל 99'], ['value' => '9005', 'name' => 'חט"ל 12']], [[$this->person(self::PLAIN_USER, 'דנה', 'כהן')]]);
        $this->artisan('vatican:sync-units')->assertSuccessful();
        $this->assertNull(Unit::find(1)->vatican_id);
        $this->artisan('vatican:sync-users --dry-run')->assertFailed();

        $before = Unit::find(1);
        $listed = Unit::withVatican()->where('vatican_id', self::HATAL)->firstOrFail();

        $this->saveUnit(1, $before->displayName(), self::HATAL)
            ->assertOk()
            ->assertJsonPath('data.vatican_id', self::HATAL)
            ->assertJsonPath('data.vatican_name', 'חט"ל 99');

        // Our unit 1 took the link and the row of the list gave way; its letter, name and application id stayed.
        $unit = Unit::find(1);
        $this->assertSame(self::HATAL, $unit->vatican_id);
        $this->assertSame('חט"ל 99', $unit->vatican_name);
        $this->assertTrue($unit->is_active);
        $this->assertSame([$before->name, $before->displayName(), $before->applicationId()], [$unit->name, $unit->displayName(), $unit->applicationId()]);
        $this->assertNull(Unit::withVatican()->find($listed->id));
        $this->assertSame(1, Unit::withVatican()->where('vatican_id', self::HATAL)->count());
        $this->assertDatabaseHas('units', ['vatican_id' => '9005', 'in_system' => false]);
        $this->assertDatabaseHas('audit_log', ['action' => 'org.unit.update', 'entity_id' => 1]);

        // The screen shows the link, the list says it is taken, and the users sync now has its unit.
        $units = $this->actingAsPersonalNumber(self::SUPER_ADMIN)->getJson(self::SUPER . '/org')->assertOk()->json('data');
        $this->assertSame('חט"ל 99', collect($units)->firstWhere('id', 1)['vatican_name']);
        $listing = $this->actingAsPersonalNumber(self::SUPER_ADMIN)->getJson(self::SUPER . '/org/vatican-units')->assertOk()->json('data');
        $this->assertTrue(collect($listing)->firstWhere('vatican_id', self::HATAL)['used']);
        $this->artisan('vatican:sync-users --dry-run')->expectsOutputToContain('חט"ל 99')->assertSuccessful();

        // The next units sync keeps the link and adds no second חט"ל 99.
        $this->artisan('vatican:sync-units')->assertSuccessful();
        $this->assertSame(self::HATAL, Unit::find(1)->vatican_id);
        $this->assertSame(1, Unit::withVatican()->where('vatican_id', self::HATAL)->count());
    }

    public function test_a_link_is_never_changed_nor_taken_from_another_unit(): void
    {
        $this->fakeVatican($this->units());
        $this->artisan('vatican:sync-units')->assertSuccessful();
        $this->assertSame(self::HATAL, Unit::find(1)->vatican_id, 'linked by its name');
        $closed = $this->vaticanUnit('יחידה שנסגרה', '9003', active: false);
        $hatal = Unit::find(1)->displayName();

        // A linked unit keeps its link: another one is refused; its own again, or none, is no change.
        $this->saveUnit(1, $hatal, '9002')->assertStatus(422)->assertJsonPath('message', 'אי אפשר לשנות את היחידה ב-Vatican של יחידה קיימת');
        $this->saveUnit(1, $hatal, self::HATAL)->assertOk()->assertJsonPath('data.vatican_id', self::HATAL);
        $this->saveUnit(1, $hatal, null)->assertOk()->assertJsonPath('data.vatican_id', self::HATAL);

        // A unit not linked yet takes no unit of the system, nothing off the list, and nothing Vatican no longer has.
        $this->saveUnit(2, 'נשר', self::HATAL)->assertStatus(422)->assertJsonPath('message', 'היחידה הזו מ-Vatican כבר קיימת במערכת');
        $this->saveUnit(2, 'נשר', 'no-such-unit')->assertStatus(422)->assertJsonPath('message', 'יש לבחור יחידה מתוך רשימת Vatican');
        $this->saveUnit(2, 'נשר', $closed)->assertStatus(422)->assertJsonPath('message', 'יש לבחור יחידה מתוך רשימת Vatican');
        $this->assertNull(Unit::find(2)->vatican_id);
        $this->assertSame(1, Unit::withVatican()->where('vatican_id', '9002')->where('in_system', false)->count(), 'still on the list');

        // Sent empty it is no link at all: the unit is saved as before.
        $this->saveUnit(2, 'נשר', '')->assertOk()->assertJsonPath('data.vatican_id', null)->assertJsonPath('data.name', 'נשר');
    }

    public function test_both_run_every_night_the_units_first(): void
    {
        $cron = collect(app(Schedule::class)->events())
            ->mapWithKeys(fn ($event): array => [trim(str_replace(["'", '"'], '', explode('artisan', (string) $event->command)[1] ?? '')) => $event->expression]);

        $this->assertSame('0 0 * * *', $cron['vatican:sync-units'] ?? null);
        $this->assertSame('15 0 * * *', $cron['vatican:sync-users'] ?? null);
    }
}
