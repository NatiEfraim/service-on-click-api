<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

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

    public function test_the_people_of_hatal_are_updated_created_and_the_gone_plain_users_are_deleted(): void
    {
        $this->fakeVatican($this->units(), [
            [
                // Already here: name and phone come from Vatican.
                $this->person(self::PLAIN_USER, 'דנה', 'כהן', '123456782', '054-1234567'),
                // New.
                $this->person('7700001', 'יוסי', 'לוי', '000000018', '0521111111'),
            ],
            [
                // A deleted person who came back.
                $this->person('7700002', 'רון', 'בר'),
                // Not a personal number: skipped.
                $this->person('12', 'א', 'ב'),
            ],
        ]);
        User::factory()->create(['personal_number' => '7700002', 'unit_id' => 1, 'is_deleted' => true])->assignRole(RoleEnum::USER->value);
        // A plain user Vatican no longer lists, with a booking and a comment: all of it goes.
        $goneId = (int) User::where('personal_number', self::OTHER_PLAIN_USER)->value('id');
        $booking = \App\Models\Booking::create([
            'serial_number' => 990001, 'unit_id' => 1, 'booking_type_id' => 11, 'user_id' => $goneId,
            'status_id' => 1, 'ext_status_id' => 1, 'status_source' => 'external', 'status_changed_at' => now(), 'version' => 1,
        ]);
        // A booking of somebody who stays, handled by the gone person: it stays, its handler emptied.
        $handled = \App\Models\Booking::create([
            'serial_number' => 990002, 'unit_id' => 1, 'booking_type_id' => 11, 'user_id' => (int) User::where('personal_number', self::APPROVER)->value('id'),
            'handler_user_id' => $goneId, 'status_id' => 1, 'ext_status_id' => 1, 'status_source' => 'external', 'status_changed_at' => now(), 'version' => 1,
        ]);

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

        $this->assertFalse(User::where('personal_number', '7700002')->first()->is_deleted, 'back from Vatican');
        $this->assertNull(User::where('personal_number', '12')->first());

        // Not in Vatican: the plain users of unit 1 are deleted for good, with their bookings ...
        $this->assertNull(User::where('personal_number', self::OTHER_PLAIN_USER)->first());
        $this->assertNull(User::where('personal_number', self::NO_ROLE)->first());
        $this->assertDatabaseMissing('bookings', ['id' => $booking->id]);
        $this->assertDatabaseMissing('model_has_roles', ['model_id' => $goneId, 'model_type' => User::class]);
        $this->assertDatabaseHas('bookings', ['id' => $handled->id, 'handler_user_id' => null]);

        // ... and nobody with a managing role is.
        foreach ([self::SUPER_ADMIN, self::ADMIN, self::APPROVER, self::VICE_APPROVER] as $manager) {
            $this->assertNotNull(User::where('personal_number', $manager)->first(), "manager {$manager} kept");
        }
    }

    public function test_someone_of_another_unit_stays_in_it(): void
    {
        $other = User::factory()->create(['personal_number' => '7700003', 'unit_id' => 2]);
        $other->assignRole(RoleEnum::USER->value);
        $this->fakeVatican($this->units(), [[$this->person(self::PLAIN_USER, 'דנה', 'כהן'), $this->person('7700003', 'גל', 'אור')]]);

        $this->artisan('vatican:sync-units')->assertSuccessful();
        $this->artisan('vatican:sync-users')->assertSuccessful();

        $this->assertSame(2, (int) $other->fresh()->unit_id);
        $this->assertSame('גל אור', $other->fresh()->full_name);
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
