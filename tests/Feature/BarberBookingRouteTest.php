<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\ApplicationLog;
use App\Models\BarberBooking;
use App\Models\Booking;
use App\Models\Comment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The barber route: the barber (barber_5) approves (11) or rejects (12) an appointment, and may still cancel it later (12). The people above -
 * the vice approver, the approver, the camp commander - cancel it (7) before or after that, and then nobody approves it any more; the approver
 * and the commander may approve too. What stays behind (the slot, the handler, the comment), the roles of the type and what its dashboard lists.
 */
class BarberBookingRouteTest extends ManagementTestCase
{
    private const SERIAL = 800000005;
    private const BARBER_TYPE = 5;
    private const BARBER = '1000030';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPerson(self::BARBER, RoleEnum::BARBER);
    }

    private function statusUrl(int $serial): string
    {
        return '/api/bookings-approver-management/bookings/' . $serial . '/status';
    }

    private function bookingUrl(int $serial): string
    {
        return '/api/bookings-approver-management/bookings/' . $serial;
    }

    /** A booking (a barber booking by default, with its slot taken) in the given status. */
    private function barberBooking(int $statusId = 1, int $serial = self::SERIAL, int $bookingTypeId = self::BARBER_TYPE): Booking
    {
        $booking = Booking::create([
            'serial_number' => $serial,
            'unit_id' => 1,
            'booking_type_id' => $bookingTypeId,
            'user_id' => User::where('personal_number', self::PLAIN_USER)->value('id'),
            'status_id' => $statusId,
            'ext_status_id' => $statusId,
            'status_source' => 'external',
            'status_changed_at' => now(),
            'version' => 1,
        ]);

        if ($bookingTypeId === self::BARBER_TYPE) {
            BarberBooking::create([
                'booking_id' => $booking->id,
                'user_id' => $booking->user_id,
                'date' => '2027-01-03',
                'start_time' => '09:00:00',
                'end_time' => '09:45:00',
                'is_deleted' => false,
            ]);
        }

        return $booking;
    }

    private function slotIsFree(Booking $booking): bool
    {
        return (bool) BarberBooking::where('booking_id', $booking->id)->value('is_deleted');
    }

    /** Send the next request as another person (the test client keeps the guard of the one before). */
    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    /** @return array<int, array{0: int, 1: string, 2: bool}> the status, the label and whether a comment is a must, of every button */
    private function buttons(string $personalNumber, int $serial = self::SERIAL): array
    {
        return array_map(
            fn (array $action): array => [$action['status_id'], $action['label'], $action['comment_required']],
            $this->as($personalNumber)->getJson($this->bookingUrl($serial))->assertOk()->json('data.actions'),
        );
    }

    private function answer(string $personalNumber, int $statusId, int $version = 1, ?string $comment = 'בדיקה'): \Illuminate\Testing\TestResponse
    {
        return $this->as($personalNumber)->postJson($this->statusUrl(self::SERIAL), ['status_id' => $statusId, 'version' => $version] + ($comment === null ? [] : ['comment' => $comment]));
    }

    public function test_a_received_barber_booking_waits_for_the_barber_and_the_people_above_may_cancel_it(): void
    {
        $this->barberBooking();
        $approve = [11, 'אישור התור', false];
        $cancel = [7, 'ביטול התור', true];

        $this->as(self::BARBER)->getJson($this->bookingUrl(self::SERIAL))->assertOk()
            ->assertJsonPath('data.stage', 'barber')
            ->assertJsonPath('data.stage_label', 'ממתין לספר');

        $this->assertSame([$approve, [12, 'דחיית התור', true]], $this->buttons(self::BARBER));
        $this->assertSame([$cancel], $this->buttons(self::VICE_APPROVER), 'the vice approver cancels and does not approve');

        // The super admin acts as the commander of every type.
        foreach ([self::APPROVER, self::ADMIN, self::SUPER_ADMIN] as $person) {
            $this->assertSame([$approve, $cancel], $this->buttons($person), $person);
        }
    }

    public function test_nothing_of_the_approver_chain_is_accepted_on_a_barber_booking(): void
    {
        $booking = $this->barberBooking();

        // The answers of the other types, the closing one, the barber's own, the system's 13 and the requester's 6: none is a move of the commander.
        foreach ([15, 16, 3, 4, 5, 12, 13, 6] as $status) {
            $this->answer(self::ADMIN, $status)->assertForbidden();
        }

        foreach ([15, 16, 3, 4, 5, 7, 13, 6] as $status) {
            $this->answer(self::BARBER, $status)->assertForbidden();
        }

        $this->assertSame(1, (int) $booking->fresh()->status_id);
        $this->assertFalse($this->slotIsFree($booking));
    }

    public function test_the_people_above_cancel_before_and_after_the_approval_and_nobody_approves_it_any_more(): void
    {
        foreach ([1, 11] as $status) {
            foreach ([self::VICE_APPROVER, self::APPROVER, self::ADMIN, self::SUPER_ADMIN] as $person) {
                Booking::query()->where('serial_number', self::SERIAL)->delete();
                $booking = $this->barberBooking($status);
                $case = "{$person} at {$status}";

                $this->answer($person, 7, comment: null)->assertUnprocessable()->assertJsonPath('message', 'יש לצרף הערה לביצוע פעולה זו');
                $this->assertSame($status, (int) $booking->fresh()->status_id, $case);

                $this->answer($person, 7, comment: 'המספרה סגורה')->assertOk()->assertJsonPath('data.status_id', 7);

                $booking = $booking->fresh();
                $this->assertSame([7, 'internal', false], [(int) $booking->status_id, $booking->status_source, $booking->is_status_exported], $case);
                $this->assertTrue($this->slotIsFree($booking), "{$case}: the time can be booked again");
                $this->assertSame('המספרה סגורה', Comment::where('booking_id', $booking->id)->value('comment'), $case);
                $this->assertSame([7], ApplicationLog::where('booking_id', $booking->id)->pluck('status_id')->map(fn ($id): int => (int) $id)->all(), $case);

                foreach ([self::BARBER, self::VICE_APPROVER, self::APPROVER, self::ADMIN, self::SUPER_ADMIN] as $other) {
                    $this->assertSame([], $this->buttons($other), "{$case}: {$other} has no button left");
                    $this->answer($other, 11, 2)->assertForbidden();
                    $this->answer($other, 12, 2)->assertForbidden();
                }

                $this->assertTrue($this->slotIsFree($booking), $case);
            }
        }
    }

    public function test_an_approval_that_comes_a_moment_after_the_cancellation_is_refused(): void
    {
        $booking = $this->barberBooking();
        $this->answer(self::VICE_APPROVER, 7)->assertOk();

        // The barber's screen still shows the appointment as it was.
        $this->answer(self::BARBER, 11)->assertConflict();

        $this->assertSame(7, (int) $booking->fresh()->status_id);
    }

    public function test_the_barber_approves_and_the_appointment_keeps_its_slot(): void
    {
        $booking = $this->barberBooking();

        $this->as(self::BARBER)
            ->postJson($this->statusUrl(self::SERIAL), ['status_id' => 11, 'version' => 1])
            ->assertOk()
            ->assertJsonPath('data.status_id', 11)
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.sync_state', 'pending');

        $booking = $booking->fresh();
        $this->assertSame(11, (int) $booking->status_id);
        $this->assertFalse($booking->is_status_exported, 'the decision is waiting to be sent to the mobile app');
        $this->assertFalse($this->slotIsFree($booking), 'an approved appointment is still ahead: it keeps its slot');
        $this->assertDatabaseHas('vice_approver_has_bookings', ['booking_id' => $booking->id, 'approved_by_vice_approver' => true]);
        $this->assertSame([11], ApplicationLog::where('booking_id', $booking->id)->pluck('status_id')->map(fn ($id): int => (int) $id)->all());

        // Everybody who works on the type still sees it, and may only cancel it: the barber as the barber, the others from above.
        $this->as(self::BARBER)->getJson($this->bookingUrl(self::SERIAL))->assertOk()->assertJsonPath('data.stage', 'closed');
        $this->assertSame([[12, 'ביטול התור', true]], $this->buttons(self::BARBER));

        foreach ([self::VICE_APPROVER, self::APPROVER, self::ADMIN, self::SUPER_ADMIN] as $person) {
            $this->assertSame([[7, 'ביטול התור', true]], $this->buttons($person), $person);
        }
    }

    public function test_the_barber_cancels_an_appointment_they_approved(): void
    {
        $booking = $this->barberBooking(11);

        $this->answer(self::BARBER, 12, comment: null)->assertUnprocessable();
        $this->answer(self::BARBER, 12, comment: 'הספר חולה')->assertOk();

        $this->assertSame(12, (int) $booking->fresh()->status_id);
        $this->assertTrue($this->slotIsFree($booking));
        $this->assertSame([], $this->buttons(self::ADMIN));
    }

    public function test_whoever_is_the_barber_too_acts_as_the_barber(): void
    {
        $approver = User::where('personal_number', self::APPROVER)->firstOrFail();
        $approver->assignRole(RoleEnum::BARBER->value);
        $approver->givePermissionTo('barber_5');
        $this->barberBooking();

        $this->assertSame([[11, 'אישור התור', false], [12, 'דחיית התור', true]], $this->buttons(self::APPROVER));
        $this->answer(self::APPROVER, 7)->assertForbidden();
        $this->answer(self::APPROVER, 12)->assertOk();
    }

    public function test_the_barber_rejects_with_a_comment_and_the_slot_is_free_again(): void
    {
        $booking = $this->barberBooking();

        // A rejection needs a comment here as everywhere, and a refusal changes nothing.
        $this->as(self::BARBER)
            ->postJson($this->statusUrl(self::SERIAL), ['status_id' => 12, 'version' => 1])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'יש לצרף הערה לביצוע פעולה זו');
        $this->assertSame(1, (int) $booking->fresh()->status_id);
        $this->assertFalse($this->slotIsFree($booking));

        $this->as(self::BARBER)
            ->postJson($this->statusUrl(self::SERIAL), ['status_id' => 12, 'version' => 1, 'comment' => 'אין זמינות'])
            ->assertOk()
            ->assertJsonPath('data.status_id', 12);

        $booking = $booking->fresh();
        $this->assertSame(12, (int) $booking->status_id);
        $this->assertTrue($this->slotIsFree($booking), 'rejected: the time can be booked again');
        $this->assertDatabaseHas('vice_approver_has_bookings', ['booking_id' => $booking->id, 'approved_by_vice_approver' => false]);
        $this->assertSame('אין זמינות', Comment::where('booking_id', $booking->id)->value('comment'));
    }

    public function test_the_approver_the_admin_and_the_super_admin_may_approve_too(): void
    {
        foreach ([self::APPROVER, self::ADMIN, self::SUPER_ADMIN] as $person) {
            $booking = $this->barberBooking(1, 800000000 + (int) $person);

            $this->as($person)->postJson($this->statusUrl((int) $booking->serial_number), ['status_id' => 11, 'version' => 1])->assertOk();

            $this->assertSame(11, (int) $booking->fresh()->status_id);
        }
    }

    public function test_the_barber_type_has_the_roles_of_the_camp_types_and_the_barber(): void
    {
        $this->assertSame([2, 3, 4, 5, 8], DB::table('booking_type_has_roles')->where('booking_type_id', self::BARBER_TYPE)->orderBy('role_id')->pluck('role_id')->map(fn ($id): int => (int) $id)->all());

        $type = DB::table('booking_types')->where('id', self::BARBER_TYPE)->value('display_name');
        $this->assertDatabaseHas('roles', ['id' => 8, 'name' => 'barber', 'display_name' => 'ספר']);
        $this->assertDatabaseHas('permissions', ['name' => 'barber_5', 'display_name' => "ספר {$type}"]);
        $this->assertDatabaseHas('permissions', ['name' => 'vice_approver_5', 'display_name' => "מש\"ק תחום {$type}"]);
    }

    public function test_the_vice_approver_sees_the_booking_and_does_not_answer_it(): void
    {
        $this->barberBooking();

        $this->as(self::VICE_APPROVER)->getJson($this->bookingUrl(self::SERIAL))->assertOk()->assertJsonPath('data.stage', 'barber');

        foreach ([11, 12, 15] as $status) {
            $this->as(self::VICE_APPROVER)->postJson($this->statusUrl(self::SERIAL), ['status_id' => $status, 'version' => 1, 'comment' => 'בדיקה'])->assertForbidden();
        }

        $this->assertSame(1, (int) Booking::where('serial_number', self::SERIAL)->value('status_id'));
    }

    public function test_the_roles_screen_offers_the_barber_for_the_barber_type_alone(): void
    {
        $person = User::where('personal_number', self::OTHER_PLAIN_USER)->firstOrFail();

        $permissions = collect(
            $this->as(self::ADMIN)->getJson('/api/bookings-admin-management/get-approver-permissions/' . $person->uuid)->assertOk()->json('data.permissions')
        );

        $barber = $permissions->firstWhere('booking_type_id', self::BARBER_TYPE);
        $car = $permissions->firstWhere('booking_type_id', 1);

        foreach (['is_approver', 'is_vice_approver'] as $flag) {
            $this->assertArrayHasKey($flag, $barber);
            $this->assertArrayHasKey($flag, $car);
        }

        $this->assertFalse($barber['is_barber']);
        $this->assertArrayNotHasKey('is_barber', $car, 'no other type has a barber');
    }

    public function test_an_admin_makes_a_person_the_barber_or_the_vice_approver_of_the_barber_type(): void
    {
        // People already in the commander's unit: a new one is the super admin's to make (2026-12-22).
        User::factory()->create(['personal_number' => '2000006', 'unit_id' => 1]);
        User::factory()->create(['personal_number' => '2000007', 'unit_id' => 1]);

        foreach (['2000006' => 'barber', '2000007' => 'vice_approver'] as $personalNumber => $role) {
            $flags = ['is_approver' => false, 'is_vice_approver' => false, 'is_barber' => false];

            $this->as(self::ADMIN)
                ->postJson('/api/bookings-admin-management/assign-approver-role', [
                    'personal_number' => (string) $personalNumber,
                    'full_name' => 'בעל תפקיד במספרה',
                    'role_assignments' => [['booking_type_id' => self::BARBER_TYPE, ...$flags, "is_{$role}" => true]],
                ])
                ->assertOk();

            $person = User::where('personal_number', $personalNumber)->firstOrFail();
            $this->assertTrue($person->hasRole($role));
            $this->assertSame(["{$role}_5"], $person->getDirectPermissions()->pluck('name')->all());
        }

        // The new barber answers a barber booking.
        $barber = User::where('personal_number', '2000006')->firstOrFail();
        $this->barberBooking();
        $this->app['auth']->forgetGuards();
        $this->withToken($barber->createToken(self::TOKEN_NAME)->accessToken)
            ->postJson($this->statusUrl(self::SERIAL), ['status_id' => 11, 'version' => 1])
            ->assertOk();
    }

    public function test_the_vice_approver_flag_is_required_for_the_types_that_have_the_role(): void
    {
        foreach ([1, self::BARBER_TYPE] as $bookingTypeId) {
            $this->as(self::ADMIN)
                ->postJson('/api/bookings-admin-management/assign-approver-role', [
                    'personal_number' => '2000008',
                    'full_name' => 'גורם חדש',
                    'role_assignments' => [['booking_type_id' => $bookingTypeId, 'is_approver' => true]],
                ])
                ->assertUnprocessable();
        }

        $this->assertDatabaseMissing('users', ['personal_number' => '2000008']);
    }

    public function test_the_handlers_of_the_barber_type_are_its_barbers_and_approvers(): void
    {
        $barber = User::where('personal_number', self::BARBER)->value('uuid');
        $approver = User::where('personal_number', self::APPROVER)->value('uuid');
        $vice = User::where('personal_number', self::VICE_APPROVER)->value('uuid');

        // The filter "by handler" of the dashboards: on a barber booking, those who answer it; on the other types, the vice approver.
        $barberHandlers = array_column($this->as(self::ADMIN)->getJson('/api/bookings-approver-management/get-vice-approvers/' . self::BARBER_TYPE)->assertOk()->json('data'), 'uuid');
        $carHandlers = array_column($this->as(self::ADMIN)->getJson('/api/bookings-approver-management/get-vice-approvers/1')->assertOk()->json('data'), 'uuid');

        $this->assertContains($barber, $barberHandlers);
        $this->assertContains($approver, $barberHandlers);
        $this->assertNotContains($vice, $barberHandlers);
        $this->assertContains($vice, $carHandlers);
        $this->assertNotContains($barber, $carHandlers);
    }

    public function test_a_barber_booking_that_is_closed_has_no_buttons(): void
    {
        foreach ([7 => 800000021, 12 => 800000022, 13 => 800000023, 6 => 800000024] as $status => $serial) {
            $this->barberBooking($status, $serial);

            $this->as(self::ADMIN)
                ->getJson($this->bookingUrl($serial))
                ->assertOk()
                ->assertJsonPath('data.status_id', $status)
                ->assertJsonPath('data.stage', 'closed')
                ->assertJsonCount(0, 'data.actions');
        }
    }

    public function test_a_barber_booking_left_in_a_status_of_the_old_route_waits_for_the_barber_too(): void
    {
        $booking = $this->barberBooking(15);

        $this->as(self::BARBER)
            ->getJson($this->bookingUrl(self::SERIAL))
            ->assertOk()
            ->assertJsonPath('data.stage', 'barber')
            ->assertJsonPath('data.actions.0.status_id', 11);

        $this->as(self::BARBER)->postJson($this->statusUrl(self::SERIAL), ['status_id' => 11, 'version' => 1])->assertOk();
        $this->assertSame(11, (int) $booking->fresh()->status_id);
    }

    public function test_the_other_booking_types_keep_their_route_and_do_not_get_the_barbers_statuses(): void
    {
        $this->barberBooking(1, 800000031, 1);

        $this->as(self::VICE_APPROVER)
            ->getJson($this->bookingUrl(800000031))
            ->assertOk()
            ->assertJsonPath('data.stage', 'vice_approver')
            ->assertJsonPath('data.actions.0.status_id', 15)
            ->assertJsonPath('data.actions.1.status_id', 16);

        foreach ([11, 12] as $barberStatus) {
            $this->as(self::ADMIN)
                ->postJson($this->statusUrl(800000031), ['status_id' => $barberStatus, 'version' => 1, 'comment' => 'בדיקה'])
                ->assertForbidden();
        }
    }

    public function test_the_barber_dashboard_lists_only_the_barber_statuses(): void
    {
        $dashboard = $this->as(self::ADMIN)
            ->getJson('/api/bookings-approver-management/dashboard/barber-booking')
            ->assertOk()
            ->assertJsonMissingPath('data.auth_user_permission')
            ->assertJsonPath('data.booking_type.id', self::BARBER_TYPE)
            ->json('data.dashboard');

        $rows = array_values(array_filter($dashboard, 'is_array'));

        $this->assertEqualsCanonicalizing([1, 6, 7, 11, 12, 13], array_column($rows, 'status_id'));
        // A row is the status, its label and its count: the icon is the website's own.
        $this->assertSame(['status_id', 'status_display_name', 'count'], array_keys($rows[0]));
        $this->assertSame(array_sum(array_column($rows, 'count')), $dashboard['total_bookings']);

        // Another type keeps its own set.
        $car = $this->as(self::ADMIN)->getJson('/api/bookings-approver-management/dashboard/car-booking')->assertOk()->json('data.dashboard');
        $carStatuses = array_column(array_values(array_filter($car, 'is_array')), 'status_id');
        sort($carStatuses);

        $this->assertSame([1, 3, 4, 5, 6, 7, 15, 16], $carStatuses);
    }

    /** Its own test: the controller keeps the first request's user inside one test. */
    public function test_the_barber_opens_the_barber_dashboard(): void
    {
        $dashboard = $this->as(self::BARBER)
            ->getJson('/api/bookings-approver-management/dashboard/barber-booking')
            ->assertOk()
            ->json('data.dashboard');

        $this->assertEqualsCanonicalizing([1, 6, 7, 11, 12, 13], array_column(array_values(array_filter($dashboard, 'is_array')), 'status_id'));
    }
}
