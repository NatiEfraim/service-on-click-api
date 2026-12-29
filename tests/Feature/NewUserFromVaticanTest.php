<?php

namespace Tests\Feature;

use App\Domain\Org\OrgRules;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Department;
use App\Models\Rank;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

/**
 * 2026-12-28: a new person is saved with what Vatican says about them - name, phone, ID number, rank - and what was typed
 * counts only for a detail Vatican did not give. And nobody is put in a unit before it is ready: created here with its name
 * in the application, with at least one active department, and sent to the application.
 */
class NewUserFromVaticanTest extends ManagementTestCase
{
    private const SUPER = '/api/bookings-super-admin-management';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.vatican.url' => 'http://vatican.test', 'services.vatican.token' => 'vatican-secret']);

        // What Vatican fails or does not know is logged; keep it out of the real log file.
        Log::spy();

        $this->readyUnits(1);
    }

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    /** Vatican's answer for each personal number; everybody else is unknown there. */
    private function vaticanKnows(array $people): void
    {
        Http::fake(function (Request $request) use ($people) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                $path === '/api/systems/login' => Http::response(['access_token' => 'vatican-token']),
                isset($people[basename($path)]) => Http::response([['personalNumber' => basename($path)] + $people[basename($path)]]),
                default => Http::response(['message' => 'not found'], 404),
            };
        });
    }

    private function add(array $typed): TestResponse
    {
        return $this->as(self::SUPER_ADMIN)->postJson('/api/users', $typed + ['full_name' => 'שם שהוקלד', 'phone' => '0509999999', 'unit_id' => 1, 'department_id' => null]);
    }

    private function saved(string $personalNumber): User
    {
        return User::query()->where('personal_number', $personalNumber)->sole();
    }

    //----------------------------- What Vatican gave wins -----------------------------------------//

    public function test_what_vatican_gives_is_saved_and_not_what_was_typed(): void
    {
        $rank = Rank::query()->create(['vatican_id' => '71', 'name' => 'רב סמל', 'is_active' => true]);
        Rank::query()->create(['vatican_id' => '72', 'name' => 'סמל', 'is_active' => true]);
        $this->vaticanKnows(['7700030' => ['firstName' => 'דנה', 'surname' => 'כהן', 'personalId' => '12345678', 'phoneNumber' => '054-3524993', 'rank' => ['value' => '71', 'name' => 'סמל']]]);

        $this->add(['personal_number' => '7700030'])->assertCreated()
            ->assertJsonPath('data.name', 'דנה כהן')
            ->assertJsonPath('data.phone', '0543524993')
            ->assertJsonPath('data.personal_id', '012345678')
            ->assertJsonPath('data.rank_name', 'רב סמל')
            ->assertJsonPath('data.is_rank_from_vatican', true);

        $user = $this->saved('7700030');
        $this->assertSame(['דנה כהן', '0543524993', '012345678', (int) $rank->id, true], [$user->full_name, $user->phone, $user->personal_id, (int) $user->rank_id, $user->is_rank_from_vatican]);
        $this->assertFalse((bool) $user->is_exported_role, 'the person waits for the users file');
        $this->assertSame((int) $rank->id, (int) AuditLog::query()->where(['action' => 'user.create', 'entity_id' => '7700030'])->sole()->after['rank_id']);

        // The rank is Vatican's from the first minute: nobody changes it by hand.
        $this->putJson("/api/bookings-admin-management/users/{$user->uuid}/details", ['rank_id' => null])->assertUnprocessable();
    }

    public function test_what_vatican_did_not_give_is_taken_from_what_was_typed(): void
    {
        $this->vaticanKnows([
            '7700031' => ['firstName' => 'דנה', 'surname' => 'כהן', 'phoneNumber' => 'לא ידוע'],
            // Half a name: the window sends both parts, the one Vatican gave and the typed one.
            '7700032' => ['firstName' => 'נועה', 'personalId' => '12345679'],
        ]);

        $this->add(['personal_number' => '7700031', 'phone' => '0501112223'])->assertCreated()
            ->assertJsonPath('data.name', 'דנה כהן')->assertJsonPath('data.phone', '0501112223')->assertJsonPath('data.personal_id', null)
            ->assertJsonPath('data.rank_id', null)->assertJsonPath('data.is_rank_from_vatican', false);

        $this->add(['personal_number' => '7700032', 'full_name' => 'נועה לוי'])->assertCreated()
            ->assertJsonPath('data.name', 'נועה לוי')->assertJsonPath('data.personal_id', '012345679');

        // A rank Vatican did not give is chosen by hand afterwards, as before.
        $rank = Rank::query()->create(['vatican_id' => '71', 'name' => 'רב סמל', 'is_active' => true]);
        $this->putJson("/api/bookings-admin-management/users/{$this->saved('7700031')->uuid}/details", ['rank_id' => $rank->id])->assertOk()->assertJsonPath('data.rank_name', 'רב סמל');
    }

    public function test_the_typing_rules_are_for_typed_details_only(): void
    {
        $long = 'אביגיל שרה־רחל'; // a Hebrew hyphen, which nobody may type
        $this->vaticanKnows(['7700033' => ['firstName' => $long, 'surname' => 'בן ישראל הלוי מרמורשטיין', 'phoneNumber' => '0501112223'], '7700034' => ['firstName' => 'דנה', 'surname' => 'כהן']]);

        // The fields are locked in the window, so a name or a phone Vatican gave can never stand in the way.
        $this->add(['personal_number' => '7700033', 'full_name' => $long . ' בן ישראל הלוי מרמורשטיין', 'phone' => 'x'])->assertCreated()
            ->assertJsonPath('data.name', $long . ' בן ישראל הלוי מרמורשטיין')->assertJsonPath('data.phone', '0501112223');

        $this->add(['personal_number' => '7700034', 'phone' => '0612345678'])->assertUnprocessable()->assertJsonValidationErrors(['phone']);
        $this->add(['personal_number' => '7700035', 'full_name' => 'Dana 7'])->assertUnprocessable()->assertJsonValidationErrors(['full_name']);
    }

    public function test_a_person_vatican_does_not_know_is_saved_as_typed(): void
    {
        $this->vaticanKnows([]);
        $this->add(['personal_number' => '7700036'])->assertCreated()->assertJsonPath('data.name', 'שם שהוקלד')->assertJsonPath('data.phone', '0509999999');

        // No Vatican at all: nothing is asked, and nothing stops.
        config(['services.vatican.url' => null]);
        Http::fake();
        $this->add(['personal_number' => '7700037'])->assertCreated()->assertJsonPath('data.name', 'שם שהוקלד');
        Http::assertNothingSent();
    }

    /** Without its answer the person would be saved with no ID number and no rank, and nobody would know. */
    public function test_nobody_is_saved_while_vatican_does_not_answer(): void
    {
        Http::fake(fn (Request $request) => str_ends_with($request->url(), '/api/systems/login') ? Http::response(['access_token' => 'vatican-token']) : Http::response('down', 500));

        $this->add(['personal_number' => '7700042'])->assertUnprocessable()
            ->assertJsonPath('errors.personal_number', ['לא ניתן לגשת ל-Vatican כרגע, נסו שוב בעוד כמה דקות']);
        Http::assertSentCount(2); // the login, and the person once
        $this->assertDatabaseMissing('users', ['personal_number' => '7700042']);
    }

    public function test_vatican_is_asked_once_and_only_for_the_super_admin_and_a_whole_number(): void
    {
        $this->vaticanKnows(['7700038' => ['firstName' => 'דנה', 'surname' => 'כהן']]);

        $this->as(self::ADMIN)->postJson('/api/users', ['personal_number' => '7700038', 'full_name' => 'דנה כהן', 'unit_id' => 1])->assertForbidden();
        $this->add(['personal_number' => '77'])->assertUnprocessable()->assertJsonValidationErrors(['personal_number']);
        Http::assertNothingSent();

        $this->add(['personal_number' => '7700038'])->assertCreated();
        Http::assertSentCount(2); // the login, and the person once
    }

    public function test_a_rank_that_is_not_in_the_table_leaves_the_person_without_one(): void
    {
        $this->vaticanKnows(['7700039' => ['firstName' => 'דנה', 'surname' => 'כהן', 'rank' => ['value' => '999', 'name' => 'דרגה חדשה']]]);

        $this->add(['personal_number' => '7700039'])->assertCreated()->assertJsonPath('data.rank_id', null)->assertJsonPath('data.is_rank_from_vatican', false);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'דרגה חדשה'));
    }

    //----------------------------- One person, one row ---------------------------------------------//

    public function test_a_row_that_has_only_the_id_number_becomes_the_person_with_the_requests_it_has(): void
    {
        // As the application's requests make it: an ID number, and nothing else known.
        $bare = User::query()->create(['personal_id' => '012345678', 'unit_id' => 1, 'phone' => '0532223334', 'is_deleted' => false]);
        $request = Booking::query()->create(['serial_number' => 8800011, 'unit_id' => 1, 'booking_type_id' => 2, 'user_id' => $bare->id, 'status_id' => 1, 'ext_status_id' => 1, 'status_source' => 'external', 'status_changed_at' => now(), 'version' => 1]);
        $people = User::query()->count();
        $this->vaticanKnows(['7700040' => ['firstName' => 'דנה', 'surname' => 'כהן', 'personalId' => '012345678']]);

        $this->add(['personal_number' => '7700040', 'phone' => null])->assertCreated()->assertJsonPath('data.uuid', $bare->uuid);

        $this->assertSame($people, User::query()->count(), 'the same person is not made twice');
        $this->assertSame(['7700040', 'דנה כהן', '0532223334'], [$bare->refresh()->personal_number, $bare->full_name, $bare->phone]);
        $this->assertSame(['user'], $bare->getRoleNames()->all());
        $this->assertSame($bare->id, $request->fresh()->user_id);
        $this->assertSame(1, (int) $request->fresh()->status_id, 'the request stays open');
    }

    public function test_an_id_number_somebody_else_has_is_refused_naming_them(): void
    {
        User::query()->where('personal_number', self::PLAIN_USER)->update(['personal_id' => '012345678']);
        $this->vaticanKnows(['7700041' => ['firstName' => 'דנה', 'surname' => 'כהן', 'personalId' => '012345678']]);

        $this->add(['personal_number' => '7700041'])->assertUnprocessable()
            ->assertJsonPath('errors.personal_number.0', 'משתמש עם אותה תעודת זהות כבר קיים במערכת, במספר אישי ' . self::PLAIN_USER);
        $this->assertDatabaseMissing('users', ['personal_number' => '7700041']);

        // The same person again, under the same number: one reason, the old one.
        $this->vaticanKnows([self::PLAIN_USER => ['firstName' => 'דנה', 'surname' => 'כהן', 'personalId' => '012345678']]);
        $this->assertSame(['משתמש עם מספר אישי זה כבר קיים'], $this->add(['personal_number' => self::PLAIN_USER])->assertUnprocessable()->json('errors.personal_number'));
    }

    //----------------------------- The unit has to be ready ----------------------------------------//

    /** The steps of a new unit, in order, and what is said to who tries too early. */
    public function test_nobody_is_added_to_a_unit_before_it_is_created_has_a_department_and_was_sent(): void
    {
        $this->vaticanKnows([]);
        $vaticanId = $this->vaticanUnit('כנף צפון 12');
        $unitId = (int) Unit::withVatican()->where('vatican_id', $vaticanId)->value('id');
        $refused = fn (string $reason) => $this->assertSame([$reason], $this->add(['personal_number' => '7700050', 'unit_id' => $unitId])->assertUnprocessable()->json('errors.unit_id'));

        $refused(OrgRules::UNIT_NOT_CREATED);

        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/org/units', ['code' => 'K', 'vatican_id' => $vaticanId])->assertCreated()->assertJsonPath('data.id', $unitId);
        $refused(OrgRules::UNIT_WITHOUT_DEPARTMENTS);

        $departmentId = (int) $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . "/org/units/{$unitId}/departments", ['name' => 'לוגיסטיקה', 'application_name' => 'לוגיסטיקה'])->assertCreated()->json('data.id');
        $refused(OrgRules::UNIT_NOT_SENT);

        // The org file went out.
        Unit::query()->whereKey($unitId)->toBase()->update(['is_exported' => true]);
        $this->add(['personal_number' => '7700050', 'unit_id' => $unitId, 'department_id' => $departmentId])->assertCreated()->assertJsonPath('data.unit_id', $unitId);

        // Ready can end again: a new letter waits for the next file, and so does a unit whose only department was switched off.
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/org/units/{$unitId}", ['code' => 'KN', 'name' => 'כנף צפון 12'])->assertOk();
        $this->assertSame(OrgRules::UNIT_NOT_SENT, $this->add(['personal_number' => '7700051', 'unit_id' => $unitId])->assertUnprocessable()->json('errors.unit_id.0'));
        Department::query()->whereKey($departmentId)->update(['is_active' => false]);
        $this->assertSame(OrgRules::UNIT_WITHOUT_DEPARTMENTS, $this->add(['personal_number' => '7700051', 'unit_id' => $unitId])->assertUnprocessable()->json('errors.unit_id.0'));

        // A deleted unit is as good as none.
        Unit::query()->whereKey($unitId)->toBase()->update(['is_deleted' => true, 'is_exported' => true]);
        $this->assertSame(OrgRules::UNIT_NOT_CREATED, $this->add(['personal_number' => '7700051', 'unit_id' => $unitId])->assertUnprocessable()->json('errors.unit_id.0'));
    }

    public function test_a_person_is_moved_only_into_a_unit_that_is_ready_and_stays_where_they_are_in_any_case(): void
    {
        $user = User::factory()->create(['personal_number' => '7700060', 'unit_id' => 2]);
        $move = fn (int $unitId, ?int $departmentId = null) => $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/users/{$user->uuid}/unit", ['unit_id' => $unitId, 'department_id' => $departmentId]);

        // Unit 3 (מקטנא"ר) has its departments and was not sent; unit 4 has none.
        $move(3)->assertUnprocessable()->assertJsonPath('message', OrgRules::UNIT_NOT_SENT);
        $move(4)->assertUnprocessable()->assertJsonPath('message', OrgRules::UNIT_WITHOUT_DEPARTMENTS);
        $this->assertSame(2, (int) $user->fresh()->unit_id);
        $this->assertSame(2, AuditLog::query()->where(['action' => 'user.unit.change', 'result' => 'denied', 'reason' => 'unit_not_ready', 'entity_id' => '7700060'])->count());

        // Their own unit is no move: ready or not, a department of it can be saved.
        $department = Department::query()->create(['unit_id' => 2, 'name' => 'מחשוב', 'application_name' => 'מחשוב', 'is_active' => true]);
        $this->assertFalse((bool) Unit::query()->find(2)->is_exported);
        $move(2, (int) $department->id)->assertOk()->assertJsonPath('data.department_name', 'מחשוב');

        $this->readyUnits(3);
        $move(3)->assertOk()->assertJsonPath('data.unit_id', 3);
    }
}
