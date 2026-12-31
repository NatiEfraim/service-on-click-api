<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Enums\StatusBookingEnum;
use App\Models\Booking;
use App\Models\User;
use App\Services\BookingQueryService;
use App\Support\AccessScope;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;

/** The way of a booking type from the opening until the closing: its stations, who acts there and where each action leads - and how many bookings stand at each. */
class WorkflowMapTest extends ManagementTestCase
{
    private const BASE = '/api/bookings-approver-management';

    private const OFFICER = ['transportation_control_officer'];
    private const DECIDERS = ['admin', 'approver', 'vice_approver'];

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function workflows(string $personalNumber = self::SUPER_ADMIN): array
    {
        return $this->as($personalNumber)->getJson(self::BASE . '/catalog')->assertOk()->json('data.workflows');
    }

    private function booking(int $serial, int $bookingTypeId, int $statusId, ?int $parked = null, array $attributes = []): Booking
    {
        return Booking::create($attributes + [
            'serial_number' => $serial,
            'unit_id' => 1,
            'booking_type_id' => $bookingTypeId,
            'user_id' => User::where('personal_number', self::PLAIN_USER)->value('id'),
            'status_id' => $statusId,
            'parked_status_id' => $parked,
            'status_changed_at' => now(),
            'version' => 1,
        ]);
    }

    /** @return array<string, array{0: int, 1: array<int, string>}> */
    public static function stationsOfTypes(): array
    {
        $short = ['approver', 'realization', 'closed'];
        $long = ['control_officer', 'approver', 'realization', 'closed'];
        $desk = ['service_desk_queue', 'service_desk_handling', 'closed'];

        return [
            'רכב שיתופי' => [1, $short],
            'תיאום שינוע רכב' => [2, $short],
            'ציוד גברים' => [3, $short],
            'ציוד נשים' => [4, $short],
            'מספרה' => [5, ['barber', 'closed']],
            'הובלות' => [8, $long],
            'מזון מחוץ ליחידה' => [10, $long],
            'מזון בתוך היחידה' => [11, $short],
            'בינוי' => [13, $short],
            'הכשר ביטחוני' => [14, ['interview_assignment', 'interview_scheduled', 'interviewed', 'awaiting_clearance', 'closed']],
            'מדיה נתיקה' => [15, $short],
            'מוקד תקשוב' => [20, $desk],
            'מוקד תקשוב עם אישור ביטחון מידע' => [24, ['infosec_approval', ...$desk]],
        ];
    }

    /** @param array<int, string> $stations */
    #[DataProvider('stationsOfTypes')]
    public function test_the_stations_of_a_booking_type_by_their_order(int $bookingTypeId, array $stations): void
    {
        $this->assertSame($stations, array_column($this->workflows()[$bookingTypeId]['stations'], 'id'));
    }

    public function test_the_transport_way_says_who_acts_at_each_station_and_where_it_leads(): void
    {
        [$officer, $decision, $realization, $closed] = $this->workflows()[8]['stations'];

        $moves = fn (array $station): array => array_map(fn (array $move): array => [$move['status_id'], $move['to'], $move['roles']], $station['moves']);
        $sorted = fn (array $roles): array => collect($roles)->sort()->values()->all();
        $everybody = $sorted([...self::DECIDERS, ...self::OFFICER]);

        $byStatus = collect($officer['moves'])->keyBy('status_id');
        $this->assertSame(['approver', $sorted(['admin', ...self::OFFICER])], [$byStatus[17]['to'], $sorted($byStatus[17]['roles'])]);
        $this->assertSame('approver', $byStatus[18]['to']);
        // The final answer may be given before the officer's.
        $this->assertSame(['realization', self::DECIDERS], [$byStatus[3]['to'], $sorted($byStatus[3]['roles'])]);
        $this->assertSame(['closed', self::DECIDERS], [$byStatus[4]['to'], $sorted($byStatus[4]['roles'])]);

        // A wait stays at its station, whoever starts it.
        foreach ([19, 8, 9, 10] as $wait) {
            $this->assertSame(['control_officer', $everybody], [$byStatus[$wait]['to'], $sorted($byStatus[$wait]['roles'])], "wait {$wait}");
        }

        $this->assertEqualsCanonicalizing([8, 9, 10, 19], $officer['wait_status_ids']);
        $this->assertSame([1], $officer['status_ids']);

        // The officer's answers, and the promotions the vice approver gives in the application.
        $this->assertSame([17, 18, 15, 16], $decision['status_ids']);
        $this->assertEqualsCanonicalizing([3, 4, 8, 9, 10, 19], array_column($decision['moves'], 'status_id'));
        $this->assertSame(['approver'], collect($decision['moves'])->whereIn('status_id', [8, 9, 10, 19])->pluck('to')->unique()->all());

        $this->assertSame([[5, 'closed', ['admin', 'approver', 'vice_approver']], [7, 'closed', ['admin', 'approver', 'vice_approver']]], $moves($realization));
        $this->assertSame([[], [5, 4, 6, 7]], [$closed['moves'], $closed['status_ids']]);
    }

    public function test_only_the_two_types_with_an_officer_have_the_stage_of_the_officer_and_no_type_gives_the_old_answers(): void
    {
        $workflows = $this->workflows();

        foreach ([1, 2, 3, 4, 11, 13] as $bookingTypeId) {
            $given = array_merge(...array_map(fn (array $station): array => array_column($station['moves'], 'status_id'), $workflows[$bookingTypeId]['stations']));

            $this->assertSame([], array_intersect($given, [2, 14, 15, 16, 17, 18]), "type {$bookingTypeId}");
        }

        // 15 and 16 are not old any more (2026-12-31): the vice approver promotes with them in the application, and the decision is made here.
        $this->assertSame([15, 16], array_values(array_intersect($workflows[1]['stations'][0]['status_ids'], [2, 14, 15, 16])));
        $this->assertSame([], $workflows[1]['stations'][0]['old_status_ids']);
        // On the types only the website has nobody promotes: there they stay known, apart, for the bookings that still hold them.
        $this->assertSame([15, 16], array_values(array_intersect($workflows[15]['stations'][0]['old_status_ids'], [15, 16])));
        $this->assertSame([], array_intersect($workflows[15]['stations'][0]['status_ids'], [2, 14, 15, 16]));
    }

    public function test_who_may_cancel_from_the_side_of_the_requester(): void
    {
        $workflows = $this->workflows();

        $this->assertSame(['free', 'free', 'approval', 'approval'], [$workflows[1]['requester_cancel'], $workflows[8]['requester_cancel'], $workflows[10]['requester_cancel'], $workflows[11]['requester_cancel']]);
        $this->assertNull($workflows[14]['requester_cancel']);
        // The request to cancel is answered at the station of the final answer.
        $this->assertContains(20, $workflows[11]['stations'][0]['status_ids']);
    }

    public function test_everybody_gets_the_ways_of_their_own_types_only(): void
    {
        $approver = User::factory()->create(['personal_number' => '1000050', 'unit_id' => 1]);
        $approver->assignRole(RoleEnum::APPROVER->value);
        $approver->givePermissionTo(['approver_8', 'approver_13']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertSame([8, 13], array_keys($this->workflows('1000050')));
        $this->assertSame([1, 2, 3, 4, 5, 8, 10, 11, 13], array_keys($this->workflows(self::ADMIN)));
    }

    /** @return array<string, array{0: int, 1: array<int, int>, 2: ?int, 3: ?array<int, string>}> type, the statuses it had, where the last wait or cancel request stood, the stations it passed */
    public static function stoppedBookings(): array
    {
        return [
            'canceled before anybody answered' => [10, [1, 20, 6], 1, []],
            'canceled after the officer' => [10, [1, 17, 20, 6], 17, ['control_officer']],
            'canceled after the approval' => [10, [1, 17, 3, 20, 6], 3, ['control_officer', 'approver']],
            'canceled by its owner after an old answer' => [8, [1, 17, 15, 6], null, ['control_officer']],
            'canceled by the approver after the approval' => [8, [1, 3, 7], null, ['control_officer', 'approver']],
            'a wait tells nothing' => [8, [1, 9, 6], null, []],
            'refused, the officer never answered' => [8, [1, 4], null, ['control_officer', 'approver']],
            'refused' => [13, [1, 19, 4], null, ['approver']],
            'canceled, no officer on this type' => [1, [1, 6], null, []],
            'closed well' => [8, [1, 17, 3, 5], null, null],
            'still open' => [8, [1, 17], null, null],
            'a type with a route of its own' => [20, [1, 151, 7], null, null],
        ];
    }

    /**
     * @param array<int, int> $statusIds
     * @param array<int, string>|null $passed
     */
    #[DataProvider('stoppedBookings')]
    public function test_a_stopped_booking_says_which_stations_it_passed_to_the_managers_and_to_its_owner(int $bookingTypeId, array $statusIds, ?int $parked, ?array $passed): void
    {
        $booking = $this->booking(800000500, $bookingTypeId, end($statusIds), $parked);

        foreach ($statusIds as $index => $statusId) {
            $booking->applicationLog()->create(['user_id' => $booking->user_id, 'status_id' => $statusId, 'action_type_id' => 1, 'created_at' => now()->subHours(20 - $index)]);
        }

        $managers = $this->as(self::SUPER_ADMIN)->getJson(self::BASE . '/bookings/800000500')->assertOk()->json('data');
        $owner = $this->as(self::PLAIN_USER)->getJson("/api/bookings/{$booking->uuid}")->assertOk()->json('data');

        $this->assertSame([$passed, $passed], [$managers['passed_stations'], $owner['passed_stations'] ?? null]);
    }

    /** @return array<int, array<string, array<int, int>>> type => station => status => how many, from the rows themselves */
    private function countedFromRows(string $personalNumber, int $days): array
    {
        $scope = new AccessScope(User::where('personal_number', $personalNumber)->firstOrFail());
        $bookings = $scope->applyToBookings(Booking::query())->get();
        $counts = [];

        foreach (app(BookingQueryService::class)->rows($bookings, $scope) as $index => $row) {
            $isClosed = in_array($row['status_id'], StatusBookingEnum::terminalIds(), true);

            if ($isClosed && $bookings[$index]->statusSince()->lt(now()->subDays($days))) {
                continue;
            }

            $counts[$row['booking_type_id']][$row['stage']][$row['status_id']] = ($counts[$row['booking_type_id']][$row['stage']][$row['status_id']] ?? 0) + 1;
        }

        return $counts;
    }

    public function test_the_two_screens_count_the_bookings_at_every_station(): void
    {
        foreach ([
            [1, 1, null, 1], [1, 15, null, 2], [1, 3, null, 3], [1, 5, null, 5], [1, 4, null, 80], [8, 1, null, 1], [8, 19, 1, 1], [8, 19, 17, 4], [8, 9, 18, 4], [8, 17, null, 2],
            [10, 20, 3, 6], [11, 20, null, 6], [13, 19, 1, 9], [13, 7, null, 90],
        ] as $index => [$typeId, $statusId, $parked, $daysOld]) {
            $this->booking(800000300 + $index, $typeId, $statusId, $parked)->forceFill(['created_at' => now()->subDays($daysOld), 'status_changed_at' => now()->subDays($daysOld)])->save();
        }

        foreach ([self::ADMIN, self::APPROVER, self::VICE_APPROVER, self::SUPER_ADMIN] as $person) {
            $workflow = $this->as($person)->getJson(self::BASE . '/overview')->assertOk()->json('data.workflow');
            $counted = $this->countedFromRows($person, 30);

            $this->assertSame(30, $workflow['window_days']);

            foreach ($workflow['booking_types'] as $type) {
                $this->assertEquals($counted[$type['booking_type_id']] ?? [], $type['stations'], "type {$type['booking_type_id']} of {$person}");
            }
        }

        // The page of one domain, with the days chosen there: the booking closed 80 days ago is back.
        $transport = $this->as(self::ADMIN)->getJson(self::BASE . '/domain-dashboard?types=8&days=30')->assertOk()->json('data.workflow');
        $this->assertSame([8], array_column($transport['booking_types'], 'booking_type_id'));
        // A wait is counted at the station it waits at.
        $this->assertSame([1, 1], [$transport['booking_types'][0]['stations']['control_officer'][19], $transport['booking_types'][0]['stations']['approver'][19]]);

        $cars = fn (int $days): array => $this->as(self::ADMIN)->getJson(self::BASE . "/domain-dashboard?types=1&days={$days}")->assertOk()->json('data.workflow.booking_types.0');
        $this->assertSame(($cars(30)['stations']['closed'][4] ?? 0) + 1, $cars(90)['stations']['closed'][4]);
        $this->assertSame($cars(30)['opened'] + 1, $cars(90)['opened']);
    }
}
