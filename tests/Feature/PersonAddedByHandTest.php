<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Department;
use App\Models\Unit;
use App\Models\UnitHasBookingType;
use App\Models\User;
use App\Services\UsersExportService;
use App\Services\VaticanSyncService;
use App\Support\IdNumber;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * 2026-12-30: a person Vatican does not know is added by hand, ID number included, so that the application gets them too.
 * Vatican's nightly check leaves such a person alone until Vatican knows them, and somebody who became inactive can be added
 * again. An ID number is typed once: what is there already, from Vatican or by hand, is not changed here.
 * Their unit was typed too, so the super admin can correct it, and the right to open requests follows the unit.
 */
class PersonAddedByHandTest extends ManagementTestCase
{
    private const HATAL = '9001';

    private const NORTH = '9002';

    private const NUMBER = '7700070';

    private const ID_NUMBER = '039337423';

    private const OTHER_ID_NUMBER = '123456782';

    /** Vatican's people per Vatican unit id, and one by one per personal number: a test changes them between two nights. */
    private array $unitPeople = [];

    private array $people = [];

    private bool $vaticanIsDown = false;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.vatican.url' => 'http://vatican.test', 'services.vatican.token' => 'vatican-secret']);
        Log::spy();

        $this->readyUnits(1, 2);
        Unit::withVatican()->whereKey(1)->update(['vatican_id' => self::HATAL, 'vatican_name' => 'חט"ל 99', 'in_system' => true, 'is_active' => true, 'is_deleted' => false, 'is_exported' => true]);
        Unit::withVatican()->whereKey(2)->update(['vatican_id' => self::NORTH, 'vatican_name' => 'כנף צפון 12', 'in_system' => true, 'is_active' => true, 'is_deleted' => false, 'is_exported' => true]);
        $this->unitPeople = [self::HATAL => [$this->row(self::SUPER_ADMIN, 'שיר', 'לב'), $this->row(self::PLAIN_USER, 'דנה', 'כהן')], self::NORTH => [$this->row('7700099', 'רון', 'גל')]];

        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return match (true) {
                $this->vaticanIsDown => Http::response('down', 500),
                $path === '/api/systems/login' => Http::response(['access_token' => 'vatican-token']),
                $path === '/api/users' => Http::response((int) ($query['page'] ?? 1) === 1 ? ($this->unitPeople[$query['unitId'] ?? ''] ?? []) : []),
                isset($this->people[basename($path)]) => Http::response([$this->people[basename($path)]]),
                default => Http::response(['message' => 'not found'], 404),
            };
        });
    }

    private function row(string $personalNumber, string $first, string $last, array $more = []): array
    {
        return ['personalNumber' => $personalNumber, 'firstName' => $first, 'surname' => $last] + $more;
    }

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function add(array $typed = []): TestResponse
    {
        return $this->as(self::SUPER_ADMIN)->postJson('/api/users', $typed + [
            'personal_number' => self::NUMBER, 'personal_id' => self::ID_NUMBER, 'full_name' => 'נועה לוי', 'phone' => '0509999999', 'unit_id' => 1, 'department_id' => null,
        ]);
    }

    private function person(string $personalNumber = self::NUMBER): User
    {
        return User::query()->where('personal_number', $personalNumber)->sole();
    }

    private function inUsersFile(string $personalId): ?array
    {
        return collect(app(UsersExportService::class)->payload())->firstWhere('personal_id', $personalId);
    }

    private function night(?Unit $only = null): array
    {
        return app(VaticanSyncService::class)->syncUsers($only)['counts'];
    }

    //----------------------------- The ID number ---------------------------------------------------//

    public function test_a_person_vatican_does_not_know_goes_out_to_the_application_with_the_typed_id_number(): void
    {
        $this->add()->assertCreated()
            ->assertJsonPath('data.personal_id', self::ID_NUMBER)
            ->assertJsonPath('data.is_added_by_hand', true)
            ->assertJsonMissingPath('message');

        $row = $this->inUsersFile(self::ID_NUMBER);
        $this->assertSame(['0509999999', RoleEnum::USER->value], [$row['phone'], $row['booking_type_roles'][0]['role_id']]);
    }

    public function test_the_id_number_may_be_left_out_and_the_person_stays_on_the_website_only(): void
    {
        foreach ([null, '', '  '] as $index => $nothing) {
            $number = (string) (7700080 + $index);
            $this->add(['personal_number' => $number, 'personal_id' => $nothing])->assertCreated()->assertJsonPath('data.personal_id', null);
            $this->assertNotContains($number, collect(app(UsersExportService::class)->payload())->pluck('personal_id')->all());
        }

        $this->assertNull($this->inUsersFile(''));
    }

    public function test_a_typed_id_number_is_checked(): void
    {
        $refused = fn (mixed $idNumber, string $reason) => $this->assertSame([$reason], $this->add(['personal_id' => $idNumber])->assertUnprocessable()->json('errors.personal_id'));

        $refused('39337423', IdNumber::NINE_DIGITS); // the zero at the start is missing
        $refused('0393374230', IdNumber::NINE_DIGITS);
        $refused('03933742x', IdNumber::NINE_DIGITS);
        $refused('039337424', IdNumber::WRONG_DIGIT);
        $refused('000000000', IdNumber::WRONG_DIGIT);

        User::query()->where('personal_number', self::PLAIN_USER)->update(['personal_id' => self::ID_NUMBER]);
        $refused(self::ID_NUMBER, 'משתמש עם אותה תעודת זהות כבר קיים במערכת, במספר אישי ' . self::PLAIN_USER);

        $this->assertDatabaseMissing('users', ['personal_number' => self::NUMBER]);
    }

    public function test_what_vatican_gives_is_kept_and_only_a_missing_id_number_is_taken_from_the_window(): void
    {
        $this->people = [
            '7700071' => $this->row('7700071', 'דנה', 'כהן', ['personalId' => self::OTHER_ID_NUMBER]),
            '7700072' => $this->row('7700072', 'דנה', 'כהן'),
        ];

        // The field is locked in the window; whatever is sent in it does not count and stops nothing.
        $this->add(['personal_number' => '7700071', 'personal_id' => 'x'])->assertCreated()
            ->assertJsonPath('data.personal_id', self::OTHER_ID_NUMBER)->assertJsonPath('data.is_added_by_hand', false);

        $this->add(['personal_number' => '7700072'])->assertCreated()
            ->assertJsonPath('data.name', 'דנה כהן')->assertJsonPath('data.personal_id', self::ID_NUMBER)->assertJsonPath('data.is_added_by_hand', false);
    }

    public function test_a_row_known_by_its_id_number_only_becomes_the_person(): void
    {
        $bare = User::query()->create(['personal_id' => self::ID_NUMBER, 'unit_id' => 1, 'phone' => '0532223334', 'is_deleted' => false]);
        $request = Booking::query()->create(['serial_number' => 8800012, 'unit_id' => 1, 'booking_type_id' => 2, 'user_id' => $bare->id, 'status_id' => 1, 'ext_status_id' => 1, 'status_source' => 'external', 'status_changed_at' => now(), 'version' => 1]);

        $this->add(['phone' => null])->assertCreated()->assertJsonPath('data.uuid', $bare->uuid)->assertJsonPath('data.phone', '0532223334');
        $this->assertSame($bare->id, $request->fresh()->user_id);
        $this->assertSame(1, User::query()->where('personal_id', self::ID_NUMBER)->count());
    }

    public function test_a_missing_id_number_is_filled_once_in_the_details(): void
    {
        $this->add(['personal_id' => null])->assertCreated();
        $person = $this->person();
        $save = fn (string $actor, mixed $idNumber) => $this->as($actor)->putJson("/api/bookings-admin-management/users/{$person->uuid}/details", ['personal_id' => $idNumber]);

        $save(self::ADMIN, self::ID_NUMBER)->assertForbidden();
        $save(self::SUPER_ADMIN, '039337424')->assertUnprocessable()->assertJsonPath('errors.personal_id', [IdNumber::WRONG_DIGIT]);
        $save(self::SUPER_ADMIN, 39337423)->assertUnprocessable()->assertJsonPath('errors.personal_id', [IdNumber::NINE_DIGITS]);
        User::query()->create(['personal_id' => self::OTHER_ID_NUMBER, 'unit_id' => 1, 'is_deleted' => false]);
        $save(self::SUPER_ADMIN, self::OTHER_ID_NUMBER)->assertUnprocessable()->assertJsonPath('errors.personal_id', ['תעודת הזהות כבר שמורה במערכת אצל משתמש אחר']);
        $this->assertNull($person->fresh()->personal_id);

        $save(self::SUPER_ADMIN, self::ID_NUMBER)->assertOk()->assertJsonPath('data.personal_id', self::ID_NUMBER);
        $this->assertNotNull($this->inUsersFile(self::ID_NUMBER), 'the next users file takes the person');
        $change = AuditLog::query()->where(['action' => 'user.details.change', 'result' => 'success'])->sole();
        $this->assertSame([null, self::ID_NUMBER], [$change->before['personal_id'], $change->after['personal_id']]);

        // From here on it stays: the same number again is no change, another one or none is refused.
        $save(self::SUPER_ADMIN, self::ID_NUMBER)->assertOk();
        foreach ([self::OTHER_ID_NUMBER, null] as $another) {
            $save(self::SUPER_ADMIN, $another)->assertUnprocessable()->assertJsonPath('message', 'תעודת הזהות כבר קיימת ואינה ניתנת לעריכה; ניתן להזין אותה רק כשהשדה ריק');
        }
        $this->assertSame(self::ID_NUMBER, $person->fresh()->personal_id);
        $this->assertSame(2, AuditLog::query()->where(['result' => 'denied', 'reason' => 'id_number_already_set'])->count());

        // The phone and the rank are saved as before, and say nothing about the ID number.
        $this->putJson("/api/bookings-admin-management/users/{$person->uuid}/details", ['rank_id' => null])->assertOk();
    }

    //----------------------------- The unit --------------------------------------------------------//

    /** The domains of a unit: in these its people may open requests. */
    private function domains(int $unitId, int ...$bookingTypeIds): void
    {
        UnitHasBookingType::query()->where('unit_id', $unitId)->delete();

        foreach ($bookingTypeIds as $bookingTypeId) {
            UnitHasBookingType::query()->create(['unit_id' => $unitId, 'booking_type_id' => $bookingTypeId]);
        }
    }

    private function putIn(int $unitId, ?int $departmentId = null, string $actor = self::SUPER_ADMIN): TestResponse
    {
        return $this->as($actor)->putJson("/api/bookings-super-admin-management/users/{$this->person()->uuid}/unit", ['unit_id' => $unitId, 'department_id' => $departmentId]);
    }

    private function opensRequestsIn(): array
    {
        return $this->person()->getAllPermissions()->pluck('name')->filter(fn (string $name): bool => str_starts_with($name, 'user_'))
            ->map(fn (string $name): int => (int) substr($name, 5))->sort()->values()->all();
    }

    public function test_a_wrong_unit_of_a_person_added_by_hand_is_corrected(): void
    {
        $this->domains(1, 1, 2, 10);
        $this->domains(2, 2, 11);
        $department = (int) Department::query()->where('unit_id', 2)->where('is_active', true)->value('id');
        $this->add()->assertCreated()->assertJsonPath('data.is_unit_from_vatican', false);
        $request = Booking::query()->create(['serial_number' => 8800013, 'unit_id' => 1, 'booking_type_id' => 2, 'user_id' => $this->person()->id, 'status_id' => 1, 'ext_status_id' => 1, 'status_source' => 'external', 'status_changed_at' => now(), 'version' => 1]);

        $this->putIn(2, $department, self::ADMIN)->assertForbidden();
        $this->assertSame([1, [1, 2, 10]], [(int) $this->person()->unit_id, $this->opensRequestsIn()]);

        $this->putIn(2, $department)->assertOk()->assertJsonPath('data.unit_id', 2)->assertJsonPath('data.department_id', $department)->assertJsonPath('data.canceled_bookings', 1);
        $this->assertSame([2, $department, [2, 11], 6], [(int) $this->person()->unit_id, (int) $this->person()->department_id, $this->opensRequestsIn(), (int) $request->fresh()->status_id]);

        $row = $this->inUsersFile(self::ID_NUMBER);
        $this->assertSame([Unit::query()->find(2)->applicationId(), [['role_id' => RoleEnum::USER->value, 'booking_type_ids' => [2, 11]]]], [$row['unit_id'], $row['booking_type_roles']]);

        $change = AuditLog::query()->where(['action' => 'user.unit.change', 'result' => 'success'])->sole();
        $this->assertSame([1, ['user_1', 'user_10', 'user_2']], [$change->before['unit_id'], $change->before['permissions']]);
        $this->assertSame([2, ['user_11', 'user_2'], [8800013]], [$change->after['unit_id'], $change->after['permissions'], $change->after['canceled_bookings']]);

        $this->night();
        $this->assertSame([2, true, false], [(int) $this->person()->unit_id, $this->person()->is_added_by_hand, $this->person()->is_deleted]);
    }

    public function test_from_a_unit_without_domains_the_right_unit_brings_the_person_to_the_application(): void
    {
        $this->domains(1, 1, 2, 10);
        $this->domains(2);
        $this->add(['unit_id' => 2])->assertCreated();
        $this->assertSame([[], null], [$this->opensRequestsIn(), $this->inUsersFile(self::ID_NUMBER)]);

        $this->putIn(1)->assertOk();
        $this->assertSame([1, 2, 10], $this->opensRequestsIn());
        $this->assertSame([1, 2, 10], $this->inUsersFile(self::ID_NUMBER)['booking_type_roles'][0]['booking_type_ids']);

        // And back: nothing is left of the first unit, and the application hears of it.
        User::query()->whereKey($this->person()->id)->toBase()->update(['in_app' => true, 'is_exported_role' => true]);
        $this->putIn(2)->assertOk();
        $this->assertSame([[], [9999]], [$this->opensRequestsIn(), $this->inUsersFile(self::ID_NUMBER)['booking_type_roles'][0]['booking_type_ids']]);
    }

    public function test_roles_stay_and_so_does_what_the_unit_does_not_decide(): void
    {
        $this->domains(1, 1, 2, 10, 20);
        $this->domains(2, 2, 11);
        $this->add()->assertCreated();
        $this->person()->assignRole(RoleEnum::APPROVER->value)->givePermissionTo('approver_10', 'user_21');
        $this->person()->revokePermissionTo('user_2');

        $this->putIn(2)->assertOk();

        // 2 is in both units and was taken away in the permissions window; 20 and 21 are of the ICT desk, which everybody gets at the login.
        $this->assertSame([11, 20, 21], $this->opensRequestsIn());
        $this->assertTrue($this->person()->hasDirectPermission('approver_10'));
        $this->assertSame(['approver', 'user'], $this->person()->getRoleNames()->sort()->values()->all());
    }

    public function test_another_department_in_the_same_unit_changes_no_permission(): void
    {
        $this->add()->assertCreated();
        $before = $this->opensRequestsIn();

        $this->putIn(1, (int) Department::query()->where('unit_id', 1)->where('is_active', true)->value('id'))->assertOk()->assertJsonPath('data.canceled_bookings', 0);

        $this->assertSame($before, $this->opensRequestsIn());
        $this->assertArrayNotHasKey('permissions', AuditLog::query()->where(['action' => 'user.unit.change', 'result' => 'success'])->sole()->after);
    }

    public function test_the_unit_is_locked_once_vatican_knows_the_person(): void
    {
        $this->add()->assertCreated();
        $this->unitPeople[self::HATAL][] = $this->row(self::NUMBER, 'נועה', 'לוי');
        $this->night();

        $this->as(self::SUPER_ADMIN)->getJson('/api/users/' . self::NUMBER)->assertOk()->assertJsonPath('data.0.is_unit_from_vatican', true);
        $this->putIn(2)->assertUnprocessable()->assertJsonPath('message', 'היחידה מגיעה מ־Vatican ואינה ניתנת לעריכה');
        $this->assertSame(1, (int) $this->person()->unit_id);
    }

    //----------------------------- The nightly check ----------------------------------------------//

    public function test_a_person_added_by_hand_stays_at_night_and_who_left_vatican_does_not(): void
    {
        $this->add()->assertCreated();
        $this->add(['personal_number' => '7700073', 'personal_id' => null, 'unit_id' => 2])->assertCreated();
        $left = $this->createPerson('7700074', RoleEnum::USER);

        $preview = app(VaticanSyncService::class)->previewUsers();
        $counts = $this->night();
        $this->assertSame($preview['counts']['deleted'], $counts['deleted'], 'the preview says what the night does');

        foreach ([self::NUMBER, '7700073'] as $number) {
            $this->assertSame([false, ['user'], true], [$this->person($number)->is_deleted, $this->person($number)->getRoleNames()->all(), $this->person($number)->is_added_by_hand], $number);
        }

        $this->assertTrue($left->fresh()->is_deleted);
    }

    public function test_once_vatican_knows_the_person_the_usual_rules_count(): void
    {
        $inHatal = fn () => $this->person();
        $inNorth = fn () => $this->person('7700073');
        $this->add()->assertCreated();
        $this->add(['personal_number' => '7700073', 'personal_id' => self::OTHER_ID_NUMBER, 'unit_id' => 2])->assertCreated();

        // Both appear in Vatican, each in the unit they were put in.
        $this->unitPeople[self::HATAL][] = $this->row(self::NUMBER, 'נועה', 'לוי־כהן', ['phoneNumber' => '0541112223']);
        $this->unitPeople[self::NORTH][] = $this->people['7700073'] = $this->row('7700073', 'גיל', 'בר', ['unit' => ['value' => self::NORTH, 'name' => 'כנף צפון 12']]);
        $this->night();
        $this->assertSame([false, false, 'נועה לוי־כהן', self::ID_NUMBER], [$inHatal()->is_added_by_hand, $inHatal()->is_deleted, $inHatal()->full_name, $inHatal()->personal_id]);
        $this->assertSame([false, false, 2], [$inNorth()->is_added_by_hand, $inNorth()->is_deleted, (int) $inNorth()->unit_id]);
        Log::shouldNotHaveReceived('warning', [\Mockery::on(fn (string $message): bool => str_contains($message, '7700073'))]);

        // And then they leave it, as anybody does.
        array_pop($this->unitPeople[self::HATAL]);
        array_pop($this->unitPeople[self::NORTH]);
        unset($this->people['7700073']);
        $this->night();
        $this->assertSame([true, true], [$inHatal()->is_deleted, $inNorth()->is_deleted]);
    }

    public function test_a_person_vatican_places_in_another_unit_moves_there(): void
    {
        $this->add()->assertCreated();
        $this->people[self::NUMBER] = $this->row(self::NUMBER, 'נועה', 'לוי', ['unit' => ['value' => self::NORTH, 'name' => 'כנף צפון 12']]);

        $this->night(Unit::query()->find(1));

        $this->assertSame([2, false, false], [(int) $this->person()->unit_id, $this->person()->is_added_by_hand, $this->person()->is_deleted]);
    }

    public function test_nothing_is_decided_while_vatican_does_not_answer(): void
    {
        $this->add()->assertCreated();
        $counts = ['skipped' => 0];
        $this->vaticanIsDown = true;
        $sync = app(VaticanSyncService::class);

        $sync->retireSlice([$this->person()->id], $counts, Unit::query()->find(1));

        $this->assertSame([true, false], [$this->person()->is_added_by_hand, $this->person()->is_deleted]);
    }

    //----------------------------- Added again ------------------------------------------------------//

    public function test_an_inactive_person_vatican_does_not_know_can_be_added_again_as_a_plain_user(): void
    {
        $officer = $this->createPerson('7700075', RoleEnum::APPROVER, ['personal_id' => self::ID_NUMBER, 'phone' => '0501231231', 'full_name' => 'אבי כץ']);
        $this->night();
        $this->assertTrue($officer->refresh()->is_deleted);
        User::query()->whereKey($officer->id)->toBase()->update(['is_exported_role' => true, 'in_app' => true]);

        // Another ID number is not put over the one that is saved.
        $this->add(['personal_number' => '7700075', 'personal_id' => self::OTHER_ID_NUMBER])->assertUnprocessable()
            ->assertJsonPath('errors.personal_id', ['למספר האישי הזה כבר שמורה תעודת זהות אחרת. כדי להשאיר אותה יש להשאיר את השדה ריק']);

        $this->add(['personal_number' => '7700075', 'personal_id' => null, 'full_name' => 'אבי כהן', 'phone' => '0504564564', 'unit_id' => 2])->assertCreated()
            ->assertJsonPath('message', 'המשתמש חזר לפעילות כמשתמש רגיל')
            ->assertJsonPath('data.uuid', $officer->uuid)->assertJsonPath('data.is_deleted', false)
            ->assertJsonPath('data.name', 'אבי כהן')->assertJsonPath('data.personal_id', self::ID_NUMBER)->assertJsonPath('data.phone', '0504564564');

        $officer->refresh();
        $this->assertSame([2, true, ['user']], [(int) $officer->unit_id, $officer->is_added_by_hand, $officer->getRoleNames()->all()]);
        $this->assertSame([], $officer->getAllPermissions()->pluck('name')->reject(fn (string $name): bool => str_starts_with($name, 'user_'))->values()->all(), 'the old rights do not come back');
        $this->assertNotSame(9999, $this->inUsersFile(self::ID_NUMBER)['unit_id'], 'the application gets the person as an active one');

        $return = AuditLog::query()->where(['action' => 'user.return', 'entity_id' => '7700075', 'actor_id' => self::SUPER_ADMIN])->sole();
        $this->assertSame(['אבי כץ', 1, '0501231231', true], [$return->before['full_name'], $return->before['unit_id'], $return->before['phone'], $return->before['is_deleted']]);
        $this->assertSame(['אבי כהן', 2, '0504564564', false], [$return->after['full_name'], $return->after['unit_id'], $return->after['phone'], $return->after['is_deleted']]);

        $this->night();
        $this->assertFalse($officer->fresh()->is_deleted);
    }

    public function test_a_person_added_again_keeps_exactly_the_phone_of_the_form(): void
    {
        $person = $this->createPerson('7700075', RoleEnum::USER, ['personal_id' => self::ID_NUMBER, 'phone' => '0501231231', 'full_name' => 'אבי כץ']);
        $person->forceFill(['is_deleted' => true])->save();

        $this->add(['personal_number' => '7700075', 'personal_id' => null, 'phone' => null])->assertCreated()->assertJsonPath('data.phone', null)->assertJsonPath('data.personal_id', self::ID_NUMBER);
    }

    public function test_an_active_person_or_one_vatican_knows_is_not_added_twice(): void
    {
        $exists = fn (string $number) => $this->assertSame(['משתמש עם מספר אישי זה כבר קיים'], $this->add(['personal_number' => $number, 'personal_id' => null])->assertUnprocessable()->json('errors.personal_number'));

        $exists(self::OTHER_PLAIN_USER);

        // Inactive here and known there: the pull of their unit brings them back, with what Vatican says.
        $inactive = $this->createPerson('7700076', RoleEnum::USER);
        $inactive->forceFill(['is_deleted' => true])->save();
        $this->people['7700076'] = $this->row('7700076', 'דנה', 'כהן');
        $exists('7700076');
        $this->assertTrue($inactive->fresh()->is_deleted);
    }

    //----------------------------- The people who are here already -----------------------------------//

    public function test_the_migration_marks_who_was_typed_before_there_was_a_place_for_the_id_number(): void
    {
        $typed = $this->createPerson('7700077', RoleEnum::USER, ['personal_id' => null]);
        $known = $this->createPerson('7700078', RoleEnum::USER, ['personal_id' => self::ID_NUMBER]);
        $inactive = $this->createPerson('7700079', RoleEnum::USER, ['personal_id' => null, 'is_deleted' => true]);
        $versions = fn () => User::query()->orderBy('id')->pluck('updated_at', 'id')->map(fn ($at) => (string) $at)->all();
        $before = $versions();
        $migration = require database_path('migrations/2026_12_30_150000_add_is_added_by_hand_to_users.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('users', 'is_added_by_hand'));
        $migration->up();
        $migration->up();

        $this->assertSame([true, false, false], [$typed->fresh()->is_added_by_hand, $known->fresh()->is_added_by_hand, $inactive->fresh()->is_added_by_hand]);
        $this->assertSame($before, $versions(), 'nobody waits for the users file because of it');
    }
}
