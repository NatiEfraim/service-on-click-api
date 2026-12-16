<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** The super admin's on-demand Vatican syncs: POST /bookings-super-admin-management/vatican/sync-{units,ranks,users}. */
class VaticanSyncEndpointsTest extends ManagementTestCase
{
    private const HATAL = '9001';

    private const OTHER = '9002';

    private const BASE = '/api/bookings-super-admin-management/vatican';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.vatican.url' => 'http://vatican.test', 'services.vatican.token' => 'vatican-secret']);
        Log::spy();
    }

    /** Vatican with these units and ranks, and these people per Vatican unit id. */
    private function fakeVatican(array $units, array $peopleByUnit = [], array $ranks = []): void
    {
        Http::fake(function (Request $request) use ($units, $peopleByUnit, $ranks) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $people = $peopleByUnit[$query['unitId'] ?? ''] ?? [];

            return match (true) {
                $path === '/api/systems/login' => Http::response(['access_token' => 'vatican-token']),
                $path === '/api/units' => Http::response($units),
                $path === '/api/ranks' => Http::response($ranks),
                $path === '/api/users' => Http::response((int) ($query['page'] ?? 1) === 1 ? $people : []),
                default => Http::response(['message' => 'not found'], 404),
            };
        });
    }

    private function person(string $personalNumber, string $first, string $last): array
    {
        return ['personalNumber' => $personalNumber, 'firstName' => $first, 'surname' => $last, 'personalId' => null, 'phoneNumber' => null];
    }

    private function units(): array
    {
        return [['value' => self::HATAL, 'name' => 'חט״ל 99'], ['value' => self::OTHER, 'name' => 'כנף צפון 12']];
    }

    /** Units 1 (חט"ל) and 2 as units of the system, each linked to its Vatican unit. */
    private function linkTwoUnits(): void
    {
        Unit::withVatican()->whereKey(1)->update(['vatican_id' => self::HATAL, 'vatican_name' => 'חט"ל 99', 'in_system' => true, 'is_active' => true, 'is_deleted' => false]);
        Unit::withVatican()->whereKey(2)->update(['vatican_id' => self::OTHER, 'vatican_name' => 'כנף צפון 12', 'in_system' => true, 'is_active' => true, 'is_deleted' => false]);
    }

    private function plainUser(string $personalNumber, int $unitId): User
    {
        $user = User::factory()->create(['personal_number' => $personalNumber, 'unit_id' => $unitId]);
        $user->assignRole(RoleEnum::USER->value);

        return $user;
    }

    private function gone(string $personalNumber): bool
    {
        $user = User::where('personal_number', $personalNumber)->first();

        return $user === null || (bool) $user->is_deleted;
    }

    public function test_only_a_super_admin_may_run_them(): void
    {
        $actions = ['sync-units', 'sync-ranks', 'sync-users'];

        // Guests first: once a request is made as somebody, the test client keeps their token.
        foreach ($actions as $action) {
            $this->postJson(self::BASE . "/{$action}")->assertUnauthorized();
        }

        foreach ($actions as $action) {
            $this->actingAsPersonalNumber(self::ADMIN)->postJson(self::BASE . "/{$action}")->assertForbidden();
        }
    }

    public function test_a_super_admin_runs_each_sync(): void
    {
        $this->fakeVatican(
            $this->units(),
            [self::HATAL => [$this->person(self::PLAIN_USER, 'דנה', 'כהן')]],
            [['id' => 31, 'name' => 'סגן', 'sap_id' => null]],
        );

        $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::BASE . '/sync-units')
            ->assertOk()->assertJson(['ok' => true])->assertJsonStructure(['message', 'counts' => ['created', 'linked']]);
        $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::BASE . '/sync-ranks')
            ->assertOk()->assertJson(['ok' => true])->assertJsonStructure(['message', 'counts']);

        // Without unit_id: the nightly behaviour, חט"ל's people.
        $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::BASE . '/sync-users')
            ->assertOk()->assertJson(['ok' => true])->assertJsonStructure(['message', 'counts' => ['updated', 'deleted']]);
        $this->assertSame('דנה כהן', User::where('personal_number', self::PLAIN_USER)->value('full_name'));
    }

    public function test_a_failed_vatican_answer_is_a_bad_gateway(): void
    {
        $this->fakeVatican([]);

        $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::BASE . '/sync-units')
            ->assertStatus(502)->assertJson(['ok' => false]);
    }

    public function test_a_sync_already_running_is_refused(): void
    {
        $lock = Cache::lock('vatican-sync:users', 900);
        $this->assertTrue($lock->get());

        try {
            $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::BASE . '/sync-users', ['unit_id' => 2])
                ->assertStatus(409)->assertJson(['ok' => false, 'message' => 'סנכרון זה כבר רץ כעת. נסו שוב בעוד מספר דקות.']);
        } finally {
            $lock->release();
        }
    }

    public function test_one_unit_is_synced_and_no_other_unit_is_touched(): void
    {
        $this->linkTwoUnits();
        $this->plainUser('7700010', 2);
        $this->plainUser('7700011', 2);
        $this->fakeVatican($this->units(), [self::OTHER => [$this->person('7700010', 'גל', 'אור')]]);

        $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::BASE . '/sync-users', ['unit_id' => 2])
            ->assertOk()->assertJson(['ok' => true]);

        $this->assertSame('גל אור', User::where('personal_number', '7700010')->value('full_name'));
        $this->assertTrue($this->gone('7700011'), 'a plain user of unit 2 Vatican no longer lists');
        // Unit 1's plain users are not in unit 2's Vatican list, and stay.
        $this->assertFalse($this->gone(self::PLAIN_USER));
        $this->assertFalse($this->gone(self::OTHER_PLAIN_USER));
    }

    public function test_a_unit_that_is_not_of_the_system_cannot_be_synced(): void
    {
        $this->linkTwoUnits();
        Unit::withVatican()->whereKey(2)->update(['in_system' => false]);
        $this->fakeVatican($this->units());

        $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::BASE . '/sync-users', ['unit_id' => 2])
            ->assertStatus(422)->assertJson(['ok' => false]);
    }

    public function test_an_unknown_unit_is_refused(): void
    {
        $this->actingAsPersonalNumber(self::SUPER_ADMIN)->postJson(self::BASE . '/sync-users', ['unit_id' => 99999])
            ->assertStatus(422)->assertJsonValidationErrors('unit_id');
    }
}
