<?php

namespace Tests\Feature;

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\BarberBooking;
use App\Models\Booking;
use App\Models\BookingRestrictionDate;
use App\Models\SystemReference;
use App\Models\User;
use App\Services\UsersExportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;

/**
 * Who works on the barber bookings: the barber (role 8, barber_5) answers the appointments and manages the schedule; the vice approver
 * (vice_approver_5), the approver and the camp commander above see every appointment and the schedule too. What each may do with an
 * appointment is in BarberBookingRouteTest.
 */
class BarberRoleTest extends ManagementTestCase
{
    private const BASE = '/api/bookings-approver-management';

    private const H = 1;
    private const N = 2;
    private const TYPE = 5;

    private const BARBER = '1000030';
    private const VICE = '1000031';

    private int $serial = 800005000;

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function person(string $personalNumber, string ...$permissions): User
    {
        $user = User::factory()->create(['personal_number' => $personalNumber, 'unit_id' => self::H, 'personal_id' => '30' . $personalNumber, 'phone' => '0501234567']);
        $user->assignRole(RoleEnum::USER->value);

        foreach ($permissions as $name) {
            $user->assignRole(PermissionEnum::parsePermissionName($name)['permission']->toRoleEnum()->value);
            $user->givePermissionTo($name);
        }

        return $user;
    }

    private function booking(int $statusId = 1, int $unitId = self::H, int $bookingTypeId = self::TYPE): Booking
    {
        $booking = Booking::create([
            'serial_number' => ++$this->serial,
            'unit_id' => $unitId,
            'booking_type_id' => $bookingTypeId,
            'user_id' => User::where('personal_number', self::PLAIN_USER)->value('id'),
            'status_id' => $statusId,
            'ext_status_id' => $statusId,
            'status_source' => 'external',
            'status_changed_at' => now(),
            'version' => 1,
        ]);

        if ($bookingTypeId === self::TYPE) {
            BarberBooking::create(['booking_id' => $booking->id, 'user_id' => $booking->user_id, 'date' => $this->day(), 'start_time' => '10:00', 'end_time' => '10:45', 'is_deleted' => in_array($statusId, [6, 7, 12, 13], true)]);
        }

        return $booking;
    }

    /** A day the barber works on. */
    private function day(): string
    {
        return now()->next('Monday')->toDateString();
    }

    /** @return array<int, array<string, mixed>> the rows of these bookings the person's list holds, by serial number */
    private function listed(string $personalNumber, array $bookings): array
    {
        $serials = implode(',', array_map(fn (Booking $booking): int => (int) $booking->serial_number, $bookings));

        return collect($this->as($personalNumber)->getJson(self::BASE . "/bookings?ids={$serials}")->assertOk()->json('data'))->keyBy('serial_number')->all();
    }

    private function settingId(string $name): int
    {
        return (int) SystemReference::query()->where('unit_id', self::H)->where('name', $name)->valueOrFail('id');
    }

    private function saveSetting(string $personalNumber, string $name, array $value, int $bookingTypeId = self::TYPE): TestResponse
    {
        return $this->as($personalNumber)->putJson(self::BASE . '/system-references', ['unit_id' => self::H, 'booking_type_id' => $bookingTypeId, 'details_values' => [$this->settingId($name) => $value]]);
    }

    //----------------------------- What each of them sees ----------------------------//

    public function test_all_who_work_on_the_barber_type_see_every_appointment_of_the_unit_and_who_asked_for_it(): void
    {
        $this->person(self::BARBER, 'barber_5');
        $this->person(self::VICE, 'vice_approver_5');
        $bookings = array_map(fn (int $status): Booking => $this->booking($status), [1, 6, 7, 11, 12, 13]);
        $owner = User::where('personal_number', self::PLAIN_USER)->firstOrFail();

        foreach ([self::BARBER, self::VICE, self::APPROVER, self::ADMIN] as $person) {
            $rows = $this->listed($person, [...$bookings, $this->booking(1, self::N)]);

            $this->assertSame([1, 6, 7, 11, 12, 13], collect($rows)->pluck('status_id')->sort()->values()->all(), "{$person}: all of them, and nothing of another unit");
            $this->assertSame([$owner->full_name], collect($rows)->pluck('owner_name')->unique()->values()->all(), $person);
        }

        $this->assertSame([], $this->listed(self::BARBER, [$this->booking(1, self::H, 1)]), 'nor of another type');
    }

    public function test_what_the_site_is_told_about_the_barber_and_the_vice_approver(): void
    {
        $this->person(self::BARBER, 'barber_5');
        $this->person(self::VICE, 'vice_approver_5');

        $barber = $this->as(self::BARBER)->getJson(self::BASE . '/me')->assertOk()->json('data');
        $this->assertSame([[self::TYPE], [self::TYPE], true, true, false], [$barber['managed_booking_types'], $barber['dashboard_booking_types'], $barber['is_handler_only'], $barber['capabilities']['dashboard.view'], $barber['capabilities']['users.manage']]);
        $this->assertContains('barber', $barber['roles']);

        $vice = $this->as(self::VICE)->getJson(self::BASE . '/me')->assertOk()->json('data');
        $this->assertSame([[self::TYPE], [self::TYPE], false], [$vice['managed_booking_types'], $vice['dashboard_booking_types'], $vice['is_handler_only']], 'no request waits for them');
    }

    public function test_an_appointment_is_counted_for_whoever_may_approve_it_and_an_approved_one_for_nobody(): void
    {
        $this->person(self::BARBER, 'barber_5');
        $this->person(self::VICE, 'vice_approver_5');
        Booking::query()->delete();
        [$waiting, $approved] = [$this->booking(1), $this->booking(11)];
        $approved->forceFill(['status_changed_at' => now()->subDays(20), 'created_at' => now()->subDays(21)])->save();

        foreach ([self::BARBER => [$waiting->serial_number], self::APPROVER => [$waiting->serial_number], self::ADMIN => [$waiting->serial_number], self::VICE => []] as $person => $mine) {
            $this->assertSame(count($mine), $this->as((string) $person)->getJson(self::BASE . '/overview')->assertOk()->json('data.awaiting_me.count'), (string) $person);
            $this->assertSame($mine, array_column($this->getJson(self::BASE . '/bookings?mine=1')->assertOk()->json('data'), 'serial_number'), (string) $person);
        }

        $dashboard = $this->as(self::BARBER)->getJson(self::BASE . '/domain-dashboard?types=5')->assertOk()->json('data');
        $this->assertSame([$waiting->serial_number], array_column($dashboard['oldest'], 'serial_number'));
        $this->assertSame(1, $dashboard['by_stage']['barber']);
        $this->assertSame([2, 0], [$dashboard['totals']['open'], $dashboard['totals']['stale']]);
    }

    public function test_the_days_of_the_barber(): void
    {
        $this->person(self::BARBER, 'barber_5');
        BarberBooking::query()->delete();
        $bookings = [$this->booking(1), $this->booking(11), $this->booking(12), $this->booking(7), $this->booking(1, self::N)];

        $this->as(self::BARBER);
        $this->assertSame(2, $this->getJson(self::BASE . '/barber-bookings/dates?date=' . $this->day())->assertOk()->json('data.0.taken'));
        $this->assertSame(
            [$bookings[0]->serial_number, $bookings[1]->serial_number],
            array_map(fn (array $row): int => (int) $row['booking']['serial_number'], $this->getJson(self::BASE . '/barber-bookings/order-bookings?date=' . $this->day())->assertOk()->json('data')),
        );
    }

    //----------------------------- The schedule -------------------------------------//

    public function test_the_barber_and_the_people_above_manage_the_whole_schedule(): void
    {
        $this->person(self::BARBER, 'barber_5');
        $this->person(self::VICE, 'vice_approver_5');

        foreach ([self::BARBER, self::VICE, self::APPROVER, self::ADMIN, self::SUPER_ADMIN] as $index => $person) {
            $settings = $this->as($person)->getJson(self::BASE . '/settings/1/5')->assertOk()->json('data');
            $this->assertTrue($settings['can_edit_references'], $person);

            $blocked = now()->addDays(20 + 7 * $index)->next('Monday')->toDateString();
            $values = [
                'service_hours_barber_booking' => ['start_time' => "0{$index}:30", 'end_time' => '19:00'],
                'break_service_hours_barber_booking' => ['start_time' => '13:00', 'end_time' => "13:3{$index}"],
                'hair_cut_restrictions_barber_booking' => ['haircut_time' => 20 + $index],
                'clean_hair_cut_time_restrictions_barber_booking' => ['clean_time' => 5 + $index],
                'advance_time_restrictions_barber_booking' => ['bookings_limit_time' => 12 + $index],
                'contact_phone_barber_booking' => ['contact_phone' => "050111111{$index}"],
                'restriction_dates_barber_booking' => ['dates' => [$blocked]],
            ];

            $names = SystemReference::query()->where('unit_id', self::H)->where('booking_type_id', self::TYPE)->pluck('name')->all();
            $this->assertEqualsCanonicalizing($names, array_keys($values), 'every setting of the type is tried here');

            foreach ($values as $name => $value) {
                $this->saveSetting($person, $name, $value)->assertOk();

                if ($name !== 'restriction_dates_barber_booking') {
                    $this->assertSame($value, SystemReference::query()->find($this->settingId($name))->decodedValue(), "{$person}: {$name}");
                }
            }

            $this->assertSame([$blocked], BookingRestrictionDate::query()->where('booking_type_id', self::TYPE)->pluck('date')->map(fn ($date): string => \Carbon\Carbon::parse($date)->toDateString())->all(), $person);
            $this->as($person)->postJson(self::BASE . '/settings/references/' . $this->settingId('restriction_dates_barber_booking') . '/impact', ['dates' => [$blocked]])->assertOk();
        }
    }

    public function test_the_barber_changes_the_schedule_of_the_barber_alone(): void
    {
        $this->person(self::BARBER, 'barber_5');

        $this->saveSetting(self::BARBER, 'contact_phone_car_booking', ['contact_phone' => '0501111111'], 1)->assertForbidden();
        $this->as(self::BARBER)->getJson(self::BASE . '/settings/1/1')->assertForbidden();
        $this->getJson(self::BASE . '/settings/2/5')->assertForbidden();
    }

    //----------------------------- The people around them ---------------------------//

    public function test_the_barber_is_named_among_the_people_of_the_type(): void
    {
        $barber = $this->person(self::BARBER, 'barber_5');

        $managers = collect($this->as(self::ADMIN)->getJson(self::BASE . '/settings/1/5')->assertOk()->json('data.managers'));
        $this->assertSame(['barber'], $managers->firstWhere('full_name', $barber->full_name)['roles']);

        $row = collect($this->as(self::ADMIN)->getJson('/api/bookings-admin-management/get-approvers?identifier=' . self::BARBER)->assertOk()->json('data'))->firstWhere('uuid', $barber->uuid);
        $this->assertSame([['barber', self::TYPE]], array_map(fn (array $held): array => [$held['role'], $held['booking_type_id']], $row['permissions']));
    }

    public function test_the_answering_pool_names_the_approver_where_there_is_no_barber(): void
    {
        $this->booking(1);
        $role = fn (): string => $this->as(self::SUPER_ADMIN)->getJson(self::BASE . '/bottlenecks?types=5')->assertOk()->json('data.pools.0.role');

        $this->assertSame(RoleEnum::APPROVER->getPermissionDisplayName(), $role());

        $this->person(self::BARBER, 'barber_5');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertSame(RoleEnum::BARBER->getPermissionDisplayName(), $role());
    }

    public function test_the_users_file_carries_the_barber_and_the_vice_approver_of_the_barber_type(): void
    {
        $barber = $this->person(self::BARBER, 'barber_5');
        $vice = $this->person(self::VICE, 'vice_approver_5', 'vice_approver_1');

        $roles = collect(app(UsersExportService::class)->payload())->keyBy('personal_id')->map(fn (array $row): array => $row['booking_type_roles']);

        $this->assertSame([['role_id' => 8, 'booking_type_ids' => [self::TYPE]]], $roles[$barber->personal_id]);
        $this->assertSame([['role_id' => 4, 'booking_type_ids' => [1, self::TYPE]]], $roles[$vice->personal_id]);
    }

    //----------------------------- A server that is already running -----------------//

    /** The barber's rows as they are stored, so that two states can be compared. */
    private function stored(): array
    {
        return [
            DB::table('roles')->orderBy('id')->get(['id', 'name', 'display_name', 'guard_name'])->map(fn (object $row): array => (array) $row)->all(),
            DB::table('booking_type_has_roles')->where('booking_type_id', self::TYPE)->orderBy('role_id')->pluck('role_id')->map(fn ($id): int => (int) $id)->all(),
            DB::table('permissions')->orderBy('name')->get(['name', 'display_name', 'guard_name'])->map(fn (object $row): array => (array) $row)->all(),
        ];
    }

    public function test_the_migration_adds_what_the_seeders_add_and_takes_it_back(): void
    {
        $migration = require database_path('migrations/2026_12_27_180000_add_the_barber_role.php');
        $seeded = $this->stored();
        $barber = $this->person(self::BARBER, 'barber_5', 'vice_approver_1');
        $vice = $this->person(self::VICE, 'vice_approver_5', 'approver_5');

        $migration->down();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertSame([2, 3, 5, 9], $this->stored()[1]);
        $this->assertSame([], DB::table('permissions')->whereIn('name', ['barber_5', 'vice_approver_5'])->pluck('name')->all());
        $this->assertDatabaseMissing('roles', ['name' => 'barber']);
        $this->assertSame(['vice_approver_1'], $barber->fresh()->getDirectPermissions()->pluck('name')->all(), 'the other roles stay');
        $this->assertSame(['approver_5'], $vice->fresh()->getDirectPermissions()->pluck('name')->all());

        $migration->up();
        $this->assertSame($seeded, $this->stored());

        $migration->up();
        $this->assertSame($seeded, $this->stored(), 'a second run changes nothing');
    }

    public function test_the_migration_waits_for_the_seeders_on_an_empty_database(): void
    {
        DB::table('booking_type_has_roles')->delete();
        DB::table('permissions')->delete();
        DB::table('roles')->delete();

        (require database_path('migrations/2026_12_27_180000_add_the_barber_role.php'))->up();

        $this->assertSame([0, 0, 0], [DB::table('roles')->count(), DB::table('permissions')->count(), DB::table('booking_type_has_roles')->count()]);
    }

    public function test_the_migration_of_the_cancellation_adds_the_link_of_the_seeder(): void
    {
        $migration = require database_path('migrations/2026_12_28_120000_let_the_barber_booking_be_canceled_from_above.php');
        $links = fn (): array => DB::table('booking_type_has_statuses')->orderBy('booking_type_id')->orderBy('status_id')->get(['booking_type_id', 'status_id'])->map(fn (object $row): array => array_map('intval', (array) $row))->all();
        $seeded = $links();

        $migration->up();
        $this->assertSame($seeded, $links(), 'a seeded database has it');

        $migration->down();
        $this->assertSame([['booking_type_id' => self::TYPE, 'status_id' => 7]], array_values(array_udiff($seeded, $links(), fn (array $a, array $b): int => $a <=> $b)));

        $migration->up();
        $this->assertSame($seeded, $links());

        DB::table('booking_type_has_statuses')->delete();
        DB::table('statuses')->delete();
        $migration->up();
        $this->assertSame([], $links(), 'an empty database waits for the seeders');
    }
}
