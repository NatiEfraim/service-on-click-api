<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Enums\StatusBookingEnum;
use App\Models\Booking;
use App\Models\BookingType;
use App\Models\Department;
use App\Models\User;
use Spatie\Permission\PermissionRegistrar;

/**
 * The service-areas screen per unit AND per department (2026-12-13):
 *   - the catalog names the booking types the super admin linked to every unit and every department, so the screen
 *     shows a card for exactly those;
 *   - a department's card (settings/{unit}/{type}?department_id=) shows that department's control officers beside the
 *     unit-wide roles, and that department's open bookings - a booking belongs to the department it names (types 8 and
 *     10: the רמ"ד תו"ב chosen in it), else to its person's;
 *   - the bookings list filters by the same rule (?departments=), so a card's count and its list agree.
 */
class OrgDomainsByDepartmentTest extends ManagementTestCase
{
    private const SUPER = '/api/bookings-super-admin-management';

    private const MANAGEMENT = '/api/bookings-approver-management';

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    /** A רמ"ד תו"ב of transportation (type 8) in a department of unit H. */
    private function controlOfficer(string $personalNumber, int $departmentId): User
    {
        $officer = User::factory()->create(['personal_number' => $personalNumber, 'unit_id' => 1, 'department_id' => $departmentId]);
        $officer->assignRole(RoleEnum::TRANSPORTATION_CONTROL_OFFICER->value);
        $officer->givePermissionTo('transportation_control_officer_8');

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $officer;
    }

    private function person(string $personalNumber, int $departmentId): User
    {
        return User::factory()->create(['personal_number' => $personalNumber, 'unit_id' => 1, 'department_id' => $departmentId]);
    }

    private function booking(int $serial, int $bookingTypeId, ?int $departmentId, User $person, int $statusId = 1): Booking
    {
        return Booking::create([
            'serial_number' => $serial,
            'unit_id' => 1,
            'booking_type_id' => $bookingTypeId,
            'department_id' => $departmentId,
            'user_id' => $person->id,
            'status_id' => $statusId,
            'ext_status_id' => $statusId,
            'status_source' => 'external',
            'status_changed_at' => now(),
            'version' => 1,
        ]);
    }

    /** What a department's card must count, worked out here booking by booking - not with the query under test. */
    private function openOfDepartment(int $bookingTypeId, int $departmentId): int
    {
        return Booking::query()
            ->with('user')
            ->where('unit_id', 1)
            ->where('booking_type_id', $bookingTypeId)
            ->whereNotIn('status_id', StatusBookingEnum::terminalIds())
            ->get()
            ->filter(fn (Booking $booking): bool => $booking->department_id !== null
                ? (int) $booking->department_id === $departmentId
                : (int) $booking->user?->department_id === $departmentId)
            ->count();
    }

    private function settings(int $bookingTypeId, ?int $departmentId = null): array
    {
        return $this->as(self::SUPER_ADMIN)
            ->getJson(self::MANAGEMENT . "/settings/1/{$bookingTypeId}" . ($departmentId === null ? '' : "?department_id={$departmentId}"))
            ->assertOk()
            ->json('data');
    }

    /** @return array<int, string> the personal numbers of the card's people who hold the role */
    private function holders(array $settings, string $role): array
    {
        return collect($settings['managers'])
            ->filter(fn (array $manager): bool => in_array($role, $manager['roles'], true))
            ->pluck('personal_number')
            ->sort()
            ->values()
            ->all();
    }

    public function test_the_catalog_names_the_booking_types_of_every_unit_and_department(): void
    {
        $all = BookingType::query()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $departmentsOfM = Department::query()->where('unit_id', 3)->where('is_active', true)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $catalog = fn (string $person): array => $this->as($person)->getJson(self::MANAGEMENT . '/catalog')->assertOk()->json('data');

        $data = $catalog(self::SUPER_ADMIN);
        $units = collect($data['units'])->keyBy('id');
        $departments = collect($data['departments'])->keyBy('id');

        $this->assertSame($all, $units[1]['booking_type_ids'], 'חט"ל offers every booking type (the seeded wiring)');
        $this->assertSame([], $units[3]['booking_type_ids'], 'nobody linked a type to M yet');
        $this->assertSame($all, $departments[2]['booking_type_ids']);
        $this->assertSame([], $departments[$departmentsOfM[0]]['booking_type_ids']);

        // Taken away from one department: that department alone. Given to M: M and each of its departments.
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/departments/2/booking-types', ['booking_type_ids' => array_values(array_diff($all, [5]))])->assertOk();
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . '/org/units/3/booking-types', ['booking_type_ids' => [1, 20]])->assertOk();

        $data = $catalog(self::SUPER_ADMIN);
        $units = collect($data['units'])->keyBy('id');
        $departments = collect($data['departments'])->keyBy('id');

        $this->assertNotContains(5, $departments[2]['booking_type_ids']);
        $this->assertContains(5, $departments[1]['booking_type_ids'], 'its siblings keep it');
        $this->assertContains(5, $units[1]['booking_type_ids'], 'and so does the unit');
        $this->assertSame([1, 20], $units[3]['booking_type_ids']);

        foreach ($departmentsOfM as $id) {
            $this->assertSame([1, 20], $departments[$id]['booking_type_ids'], "department {$id} of M");
        }

        // An admin sees their own unit and its departments, with the same lists.
        $admin = $catalog(self::ADMIN);

        $this->assertSame([1], array_column($admin['units'], 'id'));
        $this->assertSame(array_values(array_diff($all, [5])), collect($admin['departments'])->firstWhere('id', 2)['booking_type_ids']);
    }

    public function test_a_departments_card_shows_its_own_control_officers_and_its_own_open_bookings(): void
    {
        $this->controlOfficer('1000031', 1);
        $this->controlOfficer('1000032', 2);
        $ofTwo = $this->person('1000033', 2);
        $ofOne = $this->person('1000034', 1);

        // Type 8 belongs to the department of the רמ"ד תו"ב chosen in it, whoever asked; type 1 names no department and
        // belongs to its person's.
        $this->booking(900000001, 8, 1, $ofTwo);
        $this->booking(900000002, 8, 2, $ofOne);
        $this->booking(900000003, 8, 2, $ofOne, StatusBookingEnum::terminalIds()[0]);
        $this->booking(900000004, 1, null, $ofTwo);
        $this->booking(900000005, 1, null, $ofOne);

        // The unit's card, as before: every control officer of the unit, every open booking of the type.
        $unit = $this->settings(8);

        $this->assertNull($unit['department_id']);
        $this->assertSame(['1000031', '1000032'], $this->holders($unit, 'transportation_control_officer'));
        $this->assertSame(
            Booking::query()->where('unit_id', 1)->where('booking_type_id', 8)->whereNotIn('status_id', StatusBookingEnum::terminalIds())->count(),
            $unit['open_count'],
        );

        // Department 2's card: its own רמ"ד תו"ב only, the unit-wide roles all the same, its own open bookings.
        $two = $this->settings(8, 2);

        $this->assertSame(2, $two['department_id']);
        $this->assertSame(['1000032'], $this->holders($two, 'transportation_control_officer'));
        $this->assertSame([self::ADMIN], $this->holders($two, 'admin'), 'a unit-wide role serves every department');
        $this->assertSame($this->holders($unit, 'approver'), $this->holders($two, 'approver'));
        $this->assertSame($this->holders($unit, 'vice_approver'), $this->holders($two, 'vice_approver'));
        $this->assertSame($this->openOfDepartment(8, 2), $two['open_count']);
        $this->assertGreaterThanOrEqual(1, $two['open_count']);
        $this->assertLessThan($unit['open_count'], $two['open_count']);

        $one = $this->settings(8, 1);

        $this->assertSame(['1000031'], $this->holders($one, 'transportation_control_officer'));
        $this->assertSame($this->openOfDepartment(8, 1), $one['open_count']);

        // A type whose bookings name no department: they count for their person's department.
        $carOfTwo = $this->settings(1, 2);

        $this->assertSame($this->openOfDepartment(1, 2), $carOfTwo['open_count']);
        $this->assertGreaterThanOrEqual(1, $carOfTwo['open_count']);
        $this->assertSame([], $this->holders($carOfTwo, 'transportation_control_officer'));

        // A department nobody works in: the unit-wide roles alone, and only what belongs to it.
        $three = $this->settings(8, 3);

        $this->assertSame([], $this->holders($three, 'transportation_control_officer'));
        $this->assertSame([self::ADMIN], $this->holders($three, 'admin'));
        $this->assertSame($this->openOfDepartment(8, 3), $three['open_count']);

        // Everything else on the card stays the unit's.
        $this->assertSame(array_column($unit['form_fields'], 'id'), array_column($two['form_fields'], 'id'));
    }

    public function test_the_bookings_list_filters_by_department_with_the_rule_the_cards_count_with(): void
    {
        $ofTwo = $this->person('1000033', 2);
        $ofOne = $this->person('1000034', 1);

        $this->booking(900000001, 8, 2, $ofOne);
        $this->booking(900000002, 1, null, $ofTwo);
        $this->booking(900000003, 8, 1, $ofTwo);

        $serials = fn (string $query): array => collect(
            $this->as(self::SUPER_ADMIN)->getJson(self::MANAGEMENT . "/bookings?per_page=100&ids=900000001,900000002,900000003&{$query}")->assertOk()->json('data')
        )->pluck('serial_number')->map(fn ($serial): int => (int) $serial)->all();

        $this->assertEqualsCanonicalizing([900000001, 900000002], $serials('departments=2'));
        $this->assertEqualsCanonicalizing([900000003], $serials('departments=1'));
        $this->assertEqualsCanonicalizing([900000001, 900000002, 900000003], $serials('departments=1,2'));
        $this->assertEqualsCanonicalizing([900000001, 900000002, 900000003], $serials('departments='), 'empty = no filter');

        // The card's number and the list behind its link agree.
        $listed = $this->as(self::SUPER_ADMIN)
            ->getJson(self::MANAGEMENT . '/bookings?departments=2&types=8&units=1&open_only=1&per_page=1')
            ->assertOk()
            ->json('meta.total');

        $this->assertSame($this->settings(8, 2)['open_count'], $listed);
    }

    public function test_a_department_outside_the_unit_or_not_a_number_is_refused(): void
    {
        $ofM = (int) Department::query()->where('unit_id', 3)->value('id');

        foreach (["{$ofM}", 'abc', '0', '-1', '1.5', '99999'] as $wrong) {
            $this->as(self::SUPER_ADMIN)->getJson(self::MANAGEMENT . "/settings/1/8?department_id={$wrong}")->assertUnprocessable();
        }

        $this->as(self::SUPER_ADMIN)->getJson(self::MANAGEMENT . '/settings/1/8?department_id[]=2')->assertUnprocessable();

        // Empty is no department at all; and an admin of the unit may open a department's card too.
        $this->as(self::SUPER_ADMIN)->getJson(self::MANAGEMENT . '/settings/1/8?department_id=')->assertOk()->assertJsonPath('data.department_id', null);
        $this->as(self::ADMIN)->getJson(self::MANAGEMENT . '/settings/1/8?department_id=2')->assertOk()->assertJsonPath('data.department_id', 2);
    }
}
