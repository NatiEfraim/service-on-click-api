<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Rank;
use App\Models\User;
use App\Services\UsersExportService;
use App\Services\VaticanSyncService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * vatican:sync-users brings each person's rank (users.rank_id, one of `ranks`), and a סגן or a סרן gets role USER with
 * user_1 - car booking, in the web portal and in the mobile application. Nobody else gets car booking from the sync.
 */
class VaticanSyncUsersRankTest extends ManagementTestCase
{
    private const SEGEN = [13, 'סגן'];
    private const SEREN = [14, 'סרן'];
    private const RASAN = [15, 'רס"ן'];
    private const PRIVATE = [1, 'טוראי'];

    /** @var array<int, array<string, mixed>> the people Vatican lists for חט"ל */
    private array $people = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.vatican.url' => 'http://vatican.test', 'services.vatican.token' => 'vatican-secret']);
        Log::spy();

        // ONE url-aware fake (Http::fake() stacks, first match wins): each test changes $people instead.
        Http::fake(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/api/systems/login' => Http::response(['access_token' => 'vatican-token']),
                '/api/units' => Http::response([['value' => '9001', 'name' => 'חט"ל 99']]),
                '/api/ranks' => Http::response(array_map(
                    fn (array $rank): array => ['id' => $rank[0], 'name' => $rank[1], 'sap_id' => null, 'deleted_at' => null],
                    [self::PRIVATE, self::SEGEN, self::SEREN, self::RASAN],
                )),
                '/api/users' => Http::response((int) ($query['page'] ?? 1) === 1 ? $this->people : []),
                default => Http::response(['message' => 'not found'], 404),
            };
        });

        $this->artisan('vatican:sync-units')->assertSuccessful();
        $this->artisan('vatican:sync-ranks')->assertSuccessful();
    }

    /**
     * A person as Vatican lists them: rank an object, or null when it has none.
     * @param ?array{0: int, 1: string} $rank
     */
    private function person(string $personalNumber, ?array $rank, string $personalId, string $firstName = 'דנה'): array
    {
        return [
            'personalNumber' => $personalNumber, 'firstName' => $firstName, 'surname' => 'לוי', 'personalId' => $personalId,
            'phoneNumber' => '052-' . $personalNumber, 'rank' => $rank === null ? null : ['id' => $rank[0], 'name' => $rank[1]],
        ];
    }

    /** @return array<string, int> */
    private function sync(): array
    {
        $result = app(VaticanSyncService::class)->syncUsers();
        $this->assertTrue($result['ok'], $result['message']);

        return $result['counts'];
    }

    /** Logs the previous person out first: the guard keeps the first one otherwise. */
    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function user(string $personalNumber): User
    {
        return User::query()->where('personal_number', $personalNumber)->firstOrFail();
    }

    private function rankOf(string $personalNumber): ?string
    {
        return $this->user($personalNumber)->rank?->name;
    }

    private function mayBookACar(string $personalNumber): bool
    {
        return $this->user($personalNumber)->hasDirectPermission('user_1');
    }

    public function test_each_person_gets_the_rank_vatican_gives_and_keeps_it_when_vatican_gives_none(): void
    {
        $this->people = [
            $this->person('7700001', self::SEREN, '300000007'),
            $this->person('7700002', self::PRIVATE, '300000015'),
            $this->person('7700003', null, '300000023'),
            $this->person('7700004', [99, 'דרגה חדשה'], '300000031'), // Vatican has it, our ranks do not (yet)
        ];
        $counts = $this->sync();

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/api/users?')
            && in_array('rank', explode(',', (string) ($request->data()['columns'] ?? '')), true));
        $this->assertSame('סרן', $this->rankOf('7700001'));
        $this->assertSame('טוראי', $this->rankOf('7700002'));
        $this->assertNull($this->user('7700003')->rank_id);
        $this->assertNull($this->user('7700004')->rank_id);
        $this->assertSame(1, $counts['unknown_rank']);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, '99 דרגה חדשה') && str_contains($message, 'run vatican:sync-ranks'));

        // Promoted, and one whose rank Vatican now leaves out: the first changes, the other keeps what it had.
        $this->people = [$this->person('7700001', self::RASAN, '300000007'), $this->person('7700002', null, '300000015'), ...array_slice($this->people, 2)];
        $this->sync();

        $this->assertSame('רס"ן', $this->rankOf('7700001'));
        $this->assertSame('טוראי', $this->rankOf('7700002'));
        // One rank, many people.
        $this->assertSame(['7700001'], Rank::query()->where('vatican_id', '15')->firstOrFail()->users()->pluck('personal_number')->all());
    }

    public function test_a_segen_and_a_seren_can_book_a_car_in_both_applications_and_nobody_else_can(): void
    {
        $this->people = [
            $this->person('7700001', self::SEGEN, '300000007'),
            $this->person('7700002', self::SEREN, '300000015'),
            $this->person('7700003', self::PRIVATE, '300000023'),
            $this->person('7700004', self::RASAN, '300000031'),
            $this->person('7700005', null, '300000049'),
        ];
        $this->assertSame(2, $this->sync()['car_booking_granted']);

        foreach (['7700001', '7700002', '7700003', '7700004', '7700005'] as $personalNumber) {
            $user = $this->user($personalNumber);
            $this->assertTrue($user->hasRole(RoleEnum::USER->toSpatieRoleName()), $personalNumber);
            // The other requester permissions of the unit, as before (car maintenance, for one).
            $this->assertTrue($user->hasDirectPermission('user_2'), $personalNumber);
            $this->assertSame(in_array($personalNumber, ['7700001', '7700002'], true), $this->mayBookACar($personalNumber), $personalNumber);
        }

        // The web portal: the form of a car booking opens for the סרן, and is refused to the private.
        $this->as('7700002')->getJson('/api/requester/form/1')->assertOk();
        $this->as('7700003')->getJson('/api/requester/form/1')->assertForbidden();
        $this->as('7700003')->getJson('/api/requester/form/2')->assertOk();

        // The mobile application: the users file gives the סרן role USER on car booking (type 1), and not the private.
        $rows = collect(app(UsersExportService::class)->payload())->keyBy('personal_id');
        $requesterTypes = fn (string $personalId): array => collect($rows[$personalId]['booking_type_roles'])
            ->firstWhere('role_id', RoleEnum::USER->value)['booking_type_ids'] ?? [];
        $this->assertContains(1, $requesterTypes('300000015'));
        $this->assertContains(1, $requesterTypes('300000007'));
        $this->assertNotContains(1, $requesterTypes('300000023'));
        $this->assertNotContains(1, $requesterTypes('300000031'));
    }

    public function test_car_booking_is_given_back_and_sits_beside_a_managing_role_but_never_goes_to_a_super_admin(): void
    {
        $this->createPerson('7700011', RoleEnum::APPROVER, ['personal_id' => '300000007']);
        $this->createPerson('7700012', RoleEnum::SUPER_ADMIN, ['personal_id' => '300000015']);
        $this->people = [
            $this->person('7700011', self::SEGEN, '300000007'),
            $this->person('7700012', self::SEREN, '300000015'),
            $this->person('7700013', self::SEREN, '300000023'),
            $this->person(self::NO_ROLE, self::PRIVATE, '300000031'),
        ];
        $this->assertSame(2, $this->sync()['car_booking_granted']);

        $this->assertEqualsCanonicalizing(['approver', 'user'], $this->user('7700011')->getRoleNames()->all());
        $this->assertTrue($this->mayBookACar('7700011'));
        $this->assertSame(['super_admin'], $this->user('7700012')->getRoleNames()->all());
        $this->assertFalse($this->mayBookACar('7700012'));
        // Someone who had no role at all becomes a plain requester - of everything but car booking.
        $this->assertTrue($this->user(self::NO_ROLE)->hasRole('user'));
        $this->assertTrue($this->user(self::NO_ROLE)->hasDirectPermission('user_2'));
        $this->assertFalse($this->mayBookACar(self::NO_ROLE));

        // Taken away by something (by hand, say): the next sync gives it back, and the person goes out to the application again.
        $this->user('7700013')->revokePermissionTo('user_1');
        User::query()->toBase()->update(['is_exported_role' => true]);
        $counts = $this->sync();

        $this->assertTrue($this->mayBookACar('7700013'));
        $this->assertFalse((bool) $this->user('7700013')->is_exported_role);
        $this->assertTrue((bool) $this->user('7700011')->is_exported_role, 'nothing changed for the others');
        $this->assertSame([1, 1, 3], [$counts['car_booking_granted'], $counts['updated'], $counts['unchanged']]);
    }

    public function test_a_promoted_seren_keeps_car_booking(): void
    {
        $this->people = [$this->person('7700001', self::SEREN, '300000007')];
        $this->sync();
        $this->people = [$this->person('7700001', self::RASAN, '300000007')];

        $this->assertSame(0, $this->sync()['car_booking_granted']);
        $this->assertSame('רס"ן', $this->rankOf('7700001'));
        $this->assertTrue($this->mayBookACar('7700001'), 'the sync only gives; the car booking Excel decides about the rest');
    }
}
