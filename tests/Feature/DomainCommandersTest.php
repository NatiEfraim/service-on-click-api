<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Enums\StatusBookingEnum as Status;
use App\Enums\UnitEnum;
use App\Models\Booking;
use App\Models\User;
use Spatie\Permission\PermissionRegistrar;

/**
 * The three system commanders: מפקד מחנה (admin), מפקד תקשוב (admin_ict) and מפקד ביטחון מידע (admin_infosec).
 *
 * Each holds over the booking types of their own system what the super admin holds over all of them - every step of
 * every route, the settings, and the roles beneath them - and nothing at all outside it. The powers that cross the
 * systems (the mobile sync, the audit trail, appointing a commander) stay with the super admin alone.
 */
class DomainCommandersTest extends ManagementTestCase
{
    private const BASE = '/api/bookings-approver-management';
    private const ADMIN_BASE = '/api/bookings-admin-management';
    private const SUPER = '/api/bookings-super-admin-management';

    private const ICT_COMMANDER = '1000040';
    private const INFOSEC_COMMANDER = '1000041';

    /** ICT: 20 software install (plain), 24 user open (behind the ביטחון מידע gate). Infosec: 14 clearance grant, 15 removable media. */
    private const SOFTWARE_INSTALL = 20;
    private const USER_OPEN = 24;
    private const CLEARANCE_GRANT = 14;
    private const REMOVABLE_MEDIA = 15;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createDomainPeople();
        $this->createPerson(self::ICT_COMMANDER, RoleEnum::ADMIN_ICT);
        $this->createPerson(self::INFOSEC_COMMANDER, RoleEnum::ADMIN_INFOSEC);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    /** A request of the plain user, standing where the test needs it. */
    private function request(int $bookingTypeId, Status $status, bool $needsInfosecApproval = false): Booking
    {
        static $serial = 800000900;

        return Booking::create([
            'serial_number' => ++$serial,
            'unit_id' => UnitEnum::H->value,
            'booking_type_id' => $bookingTypeId,
            'user_id' => User::where('personal_number', self::PLAIN_USER)->value('id'),
            'status_id' => $status->value,
            'status_source' => 'web',
            'status_changed_at' => now(),
            'version' => 1,
            'is_status_exported' => true,
            'needs_infosec_approval' => $needsInfosecApproval,
        ]);
    }

    private function move(string $actor, Booking $booking, Status $target, string $comment = ''): \Illuminate\Testing\TestResponse
    {
        return $this->as($actor)->postJson(self::BASE . '/bookings/' . $booking->uuid . '/status', array_filter([
            'status_id' => $target->value,
            'version' => (int) $booking->fresh()->version,
            'comment' => $comment,
        ]));
    }

    /** The status ids the person is offered on the booking's card. */
    private function actionsOn(string $actor, Booking $booking): array
    {
        $actions = $this->as($actor)->getJson(self::BASE . '/bookings/' . $booking->uuid)->assertOk()->json('data.actions');

        return collect($actions)->pluck('status_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
    }

    private function uuidOf(string $personalNumber): string
    {
        return User::where('personal_number', $personalNumber)->firstOrFail()->uuid;
    }

    //----------------------------- The role itself ------------------------------------//

    public function test_the_infosec_commander_is_seeded_on_its_own_id_with_a_permission_per_infosec_type(): void
    {
        $commander = User::where('personal_number', self::INFOSEC_COMMANDER)->firstOrFail();

        $this->assertSame(102, RoleEnum::ADMIN_INFOSEC->value, 'the role lives in the ביטחון מידע block 101-149');
        $this->assertTrue($commander->hasRole('admin_infosec'));

        $permissions = $commander->validPermissionNames();

        foreach ([self::CLEARANCE_GRANT, self::REMOVABLE_MEDIA, 16] as $bookingTypeId) {
            $this->assertContains("admin_infosec_{$bookingTypeId}", $permissions);
        }

        // And on nothing else: the תקשוב and camp types are not theirs.
        foreach ([1, self::SOFTWARE_INSTALL, self::USER_OPEN] as $bookingTypeId) {
            $this->assertNotContains("admin_infosec_{$bookingTypeId}", $permissions);
        }
    }

    public function test_admin_infosec_14_is_not_read_as_admin_of_a_type(): void
    {
        $parsed = \App\Enums\PermissionEnum::parsePermissionName('admin_infosec_14');

        $this->assertSame(\App\Enums\PermissionEnum::ADMIN_INFOSEC, $parsed['permission']);
        $this->assertSame(14, $parsed['booking_type_id']);
    }

    //----------------------------- Every step of their own route ------------------------------------//

    public function test_the_ict_commander_closes_a_request_the_desk_never_touched(): void
    {
        $booking = $this->request(self::SOFTWARE_INSTALL, Status::RECEIVED);

        $this->assertContains(Status::COMPLETED->value, $this->actionsOn(self::ICT_COMMANDER, $booking));

        $this->move(self::ICT_COMMANDER, $booking, Status::COMPLETED)->assertOk();
        $this->assertSame(Status::COMPLETED->value, (int) $booking->fresh()->status_id);
    }

    public function test_the_ict_commander_answers_the_infosec_gate_of_their_own_type(): void
    {
        // A 24 that InfosecGate held back: only the ביטחון מידע officer could move it before.
        $booking = $this->request(self::USER_OPEN, Status::AWAITING_INFOSEC_APPROVAL, needsInfosecApproval: true);

        $this->assertContains(Status::RECEIVED->value, $this->actionsOn(self::ICT_COMMANDER, $booking));

        $this->move(self::ICT_COMMANDER, $booking, Status::RECEIVED)->assertOk();
        $this->assertSame(Status::RECEIVED->value, (int) $booking->fresh()->status_id);
    }

    public function test_the_ict_commander_reopens_a_closed_request(): void
    {
        $booking = $this->request(self::SOFTWARE_INSTALL, Status::COMPLETED);

        $this->move(self::ICT_COMMANDER, $booking, Status::IN_SERVICE_DESK, 'נפתח מחדש לבקשת המשתמש')->assertOk();
        $this->assertSame(Status::IN_SERVICE_DESK->value, (int) $booking->fresh()->status_id);
    }

    public function test_the_infosec_commander_walks_the_clearance_grant_route_without_being_its_officer(): void
    {
        $booking = $this->request(self::CLEARANCE_GRANT, Status::AWAITING_CLEARANCE);

        $this->assertContains(Status::CLEARANCE_GRANTED->value, $this->actionsOn(self::INFOSEC_COMMANDER, $booking));

        $this->move(self::INFOSEC_COMMANDER, $booking, Status::CLEARANCE_GRANTED)->assertOk();
        $this->assertSame(Status::CLEARANCE_GRANTED->value, (int) $booking->fresh()->status_id);
    }

    public function test_the_infosec_commander_approves_and_rejects_a_type_without_a_route(): void
    {
        $approved = $this->request(self::REMOVABLE_MEDIA, Status::RECEIVED);
        $this->move(self::INFOSEC_COMMANDER, $approved, Status::APPROVED)->assertOk();
        $this->assertSame(Status::APPROVED->value, (int) $approved->fresh()->status_id);

        $rejected = $this->request(self::REMOVABLE_MEDIA, Status::RECEIVED);
        $this->move(self::INFOSEC_COMMANDER, $rejected, Status::REJECTED, 'אין הצדקה לבקשה')->assertOk();
        $this->assertSame(Status::REJECTED->value, (int) $rejected->fresh()->status_id);
    }

    public function test_the_infosec_commander_closes_an_approved_request(): void
    {
        $booking = $this->request(self::REMOVABLE_MEDIA, Status::APPROVED);

        $this->move(self::INFOSEC_COMMANDER, $booking, Status::COMPLETED)->assertOk();
        $this->assertSame(Status::COMPLETED->value, (int) $booking->fresh()->status_id);
    }

    //----------------------------- And nothing outside it ------------------------------------//

    public function test_neither_commander_reaches_the_other_system(): void
    {
        $ict = $this->request(self::SOFTWARE_INSTALL, Status::RECEIVED);
        $infosec = $this->request(self::REMOVABLE_MEDIA, Status::RECEIVED);
        $camp = $this->request(1, Status::RECEIVED);

        foreach ([[self::ICT_COMMANDER, $infosec], [self::INFOSEC_COMMANDER, $ict], [self::ICT_COMMANDER, $camp], [self::INFOSEC_COMMANDER, $camp]] as [$actor, $booking]) {
            $this->as($actor)->getJson(self::BASE . '/bookings/' . $booking->uuid)->assertNotFound();
        }
    }

    public function test_the_cross_system_screens_stay_with_the_super_admin(): void
    {
        foreach ([self::ICT_COMMANDER, self::INFOSEC_COMMANDER, self::ADMIN] as $commander) {
            $this->as($commander)->getJson(self::SUPER . '/sync')->assertForbidden();
            $this->as($commander)->getJson(self::SUPER . '/audit')->assertForbidden();
            $this->as($commander)->getJson(self::SUPER . '/get-admins')->assertForbidden();
            $this->as($commander)->getJson(self::SUPER . '/org')->assertForbidden();
        }

        $capabilities = $this->as(self::INFOSEC_COMMANDER)->getJson(self::BASE . '/me')->assertOk()->json('data.capabilities');

        $this->assertFalse($capabilities['sync.view']);
        $this->assertFalse($capabilities['audit.view']);
        $this->assertTrue($capabilities['users.manage']);
    }

    //----------------------------- The roles beneath them ------------------------------------//

    public function test_the_infosec_commander_appoints_the_officer_of_their_own_types(): void
    {
        $officer = $this->uuidOf(self::INTERVIEW_COORDINATOR);

        $this->as(self::INFOSEC_COMMANDER)->postJson(self::ADMIN_BASE . '/assign-approver-role', [
            'uuid' => $officer,
            'role_assignments' => [['booking_type_id' => self::REMOVABLE_MEDIA, 'is_infosec_officer' => true]],
        ])->assertOk();

        $this->assertTrue(User::where('uuid', $officer)->firstOrFail()->fresh()->hasPermissionTo('infosec_officer_15'));
    }

    public function test_a_commander_may_not_hand_out_a_role_of_another_system(): void
    {
        $target = $this->uuidOf(self::NO_ROLE);

        // The ביטחון מידע commander on a תקשוב type, and the camp commander on a ביטחון מידע type.
        $this->as(self::INFOSEC_COMMANDER)->postJson(self::ADMIN_BASE . '/assign-approver-role', [
            'uuid' => $target,
            'role_assignments' => [['booking_type_id' => self::SOFTWARE_INSTALL, 'is_vice_approver' => true]],
        ])->assertForbidden();

        $this->as(self::ADMIN)->postJson(self::ADMIN_BASE . '/assign-approver-role', [
            'uuid' => $target,
            'role_assignments' => [['booking_type_id' => self::REMOVABLE_MEDIA, 'is_infosec_officer' => true]],
        ])->assertForbidden();
    }

    public function test_the_roles_screen_of_a_commander_offers_only_their_own_types(): void
    {
        $typesOf = fn (string $actor, string $uuid): array => collect(
            $this->as($actor)->getJson(self::ADMIN_BASE . '/get-approver-permissions/' . $uuid)->assertOk()->json('data.permissions')
        )->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();

        $this->assertSame([14, 15, 16], $typesOf(self::INFOSEC_COMMANDER, $this->uuidOf(self::NO_ROLE)));
        $this->assertSame([20, 21, 22, 23, 24, 25, 26], $typesOf(self::ICT_COMMANDER, $this->uuidOf(self::NO_ROLE)));
    }

    public function test_the_commanders_are_invisible_to_each_other_and_appointed_only_by_the_super_admin(): void
    {
        $listed = fn (string $actor): array => collect($this->as($actor)->getJson('/api/users')->assertOk()->json('data'))
            ->pluck('personal_number')->all();

        foreach ([self::ADMIN, self::ICT_COMMANDER, self::INFOSEC_COMMANDER] as $actor) {
            $peers = array_diff([self::ADMIN, self::ICT_COMMANDER, self::INFOSEC_COMMANDER], [$actor]);

            foreach ($peers as $peer) {
                $this->assertNotContains($peer, $listed($actor), "{$actor} saw {$peer}");
            }
        }

        // Only the ביטחון מידע commander manages the officer of their system.
        $this->assertContains(self::INFOSEC_OFFICER, $listed(self::INFOSEC_COMMANDER));
        $this->assertNotContains(self::INFOSEC_OFFICER, $listed(self::ADMIN));
        $this->assertNotContains(self::INFOSEC_OFFICER, $listed(self::ICT_COMMANDER));

        // The super admin sees all three and is the only one who appoints one.
        $this->assertSame([], array_diff([self::ADMIN, self::ICT_COMMANDER, self::INFOSEC_COMMANDER], $listed(self::SUPER_ADMIN)));
    }

    public function test_the_super_admin_appoints_an_infosec_commander_and_the_screen_shows_the_flag(): void
    {
        $uuid = $this->uuidOf(self::NO_ROLE);

        $this->as(self::SUPER_ADMIN)->postJson(self::SUPER . '/assign-admin-role', [
            'uuid' => $uuid,
            'role_assignments' => [['booking_type_id' => self::REMOVABLE_MEDIA, 'is_admin_infosec' => true]],
        ])->assertOk();

        $appointed = User::where('uuid', $uuid)->firstOrFail()->fresh();

        $this->assertTrue($appointed->hasRole('admin_infosec'));
        $this->assertTrue($appointed->hasPermissionTo('admin_infosec_15'));

        $payload = $this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/get-admin-permissions/' . $uuid)->assertOk()->json('data');

        $this->assertSame(102, $payload['role_options']['admin_infosec']);

        $rows = collect($payload['permissions'])->keyBy('booking_type_id');

        $this->assertTrue($rows[self::REMOVABLE_MEDIA]['is_admin_infosec']);
        // A type of another system answers null, so the screen shows a dash and not an empty checkbox.
        $this->assertNull($rows[self::SOFTWARE_INSTALL]['is_admin_infosec']);
        $this->assertNull($rows[self::REMOVABLE_MEDIA]['is_admin']);
    }

    public function test_a_commander_may_not_appoint_a_commander(): void
    {
        $body = ['uuid' => $this->uuidOf(self::NO_ROLE), 'role_assignments' => [['booking_type_id' => self::REMOVABLE_MEDIA, 'is_admin_infosec' => true]]];

        foreach ([self::ADMIN, self::ICT_COMMANDER, self::INFOSEC_COMMANDER] as $commander) {
            $this->as($commander)->postJson(self::SUPER . '/assign-admin-role', $body)->assertForbidden();
        }
    }

    //----------------------------- What the frontend reads ------------------------------------//

    public function test_me_names_which_commander_the_person_is_and_what_they_command(): void
    {
        $me = fn (string $actor): array => $this->as($actor)->getJson(self::BASE . '/me')->assertOk()->json('data');

        // is_admin keeps its old, narrow meaning - מפקד מחנה - so the screens that already read it do not change
        // under them. Which commander a person is comes from is_ict_admin / is_infosec_admin, and what they lead
        // from commanded_booking_types.
        $infosec = $me(self::INFOSEC_COMMANDER);
        $this->assertFalse($infosec['is_admin']);
        $this->assertTrue($infosec['is_infosec_admin']);
        $this->assertFalse($infosec['is_ict_admin']);
        $this->assertSame([14, 15, 16], collect($infosec['commanded_booking_types'])->sort()->values()->all());

        $ict = $me(self::ICT_COMMANDER);
        $this->assertFalse($ict['is_admin']);
        $this->assertTrue($ict['is_ict_admin']);
        $this->assertFalse($ict['is_infosec_admin']);
        $this->assertSame([20, 21, 22, 23, 24, 25, 26], collect($ict['commanded_booking_types'])->sort()->values()->all());

        $camp = $me(self::ADMIN);
        $this->assertTrue($camp['is_admin']);
        $this->assertFalse($camp['is_ict_admin']);
        $this->assertFalse($camp['is_infosec_admin']);

        // But each of the three still gets the commander's screens, scoped to what they lead.
        foreach ([$infosec, $ict, $camp] as $commander) {
            $this->assertTrue($commander['capabilities']['users.manage']);
            $this->assertTrue($commander['capabilities']['reports.view']);
            $this->assertNotSame([], $commander['commanded_booking_types']);
        }
    }

    //----------------------------- The role-holder lists carry the unit ------------------------------------//

    public function test_the_role_holder_lists_carry_the_unit_and_the_department(): void
    {
        $row = collect($this->as(self::SUPER_ADMIN)->getJson(self::ADMIN_BASE . '/get-approvers')->assertOk()->json('data'))
            ->firstWhere('personal_number', self::APPROVER);

        $this->assertSame(UnitEnum::H->value, $row['unit_id']);
        $this->assertSame(User::where('personal_number', self::APPROVER)->firstOrFail()->unit->displayName(), $row['unit_name']);
        $this->assertArrayHasKey('department_id', $row);
        $this->assertArrayHasKey('department_name', $row);

        $admin = collect($this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/get-admins')->assertOk()->json('data'))
            ->firstWhere('personal_number', self::ADMIN);

        $this->assertSame(UnitEnum::H->value, $admin['unit_id']);
        $this->assertNotNull($admin['unit_name']);
        $this->assertArrayHasKey('department_id', $admin);
        $this->assertArrayHasKey('department_name', $admin);
    }

    //----------------------------- ענף takes digits ------------------------------------//

    public function test_the_branch_field_takes_digits_and_stays_open_after_the_registry_filled_it(): void
    {
        foreach ([self::CLEARANCE_GRANT, self::USER_OPEN] as $bookingTypeId) {
            $branch = \App\Models\FormField::query()
                ->where('booking_type_id', $bookingTypeId)
                ->where('unit_id', UnitEnum::H->value)
                ->where('field_name', 'branch')
                ->firstOrFail();

            $this->assertFalse((bool) $branch->autofill_locked, "ענף of type {$bookingTypeId} is locked");

            // Nothing narrows the characters: only string / max, so "ענף 3" and "3" both pass.
            $this->assertSame([], array_filter(
                array_keys((array) $branch->field_validations),
                fn (string $rule): bool => str_starts_with($rule, 'regex:') || str_starts_with($rule, 'alpha'),
            ), "ענף of type {$bookingTypeId} restricts its characters");
        }
    }

    //----------------------------- The one-type dashboard ------------------------------------//

    /**
     * 2026-12-07: the dashboard's "last activity" card looked up the holders of approver_X and vice_approver_X, which
     * do not exist on a type without those roles - every תקשוב and ביטחון מידע type - so the page was a 500 for the
     * commander of each of them. Only the barber type has a line for the barber.
     */
    public function test_every_commander_opens_the_one_type_dashboard_of_each_of_their_types(): void
    {
        foreach ([
            self::ICT_COMMANDER => [20, 21, 22, 23, 24, 25, 26],
            self::INFOSEC_COMMANDER => [14, 15, 16],
            self::ADMIN => [5],
        ] as $commander => $typeIds) {
            foreach ($typeIds as $bookingTypeId) {
                $activity = $this->as((string) $commander)->getJson(self::BASE . '/domain-dashboard?types=' . $bookingTypeId)
                    ->assertOk()
                    ->json('data.last_activity');

                $this->assertSame($bookingTypeId === 5 ? ['approver', 'vice_approver', 'barber'] : ['approver', 'vice_approver'], array_keys($activity), "{$commander} on type {$bookingTypeId}");
            }
        }

        // A role the type lacks shows no activity; the one it has still reports - here the desk taking a request.
        $booking = $this->request(self::SOFTWARE_INSTALL, Status::RECEIVED);
        $this->move(self::VICE_APPROVER, $booking, Status::IN_SERVICE_DESK)->assertOk();

        $activity = $this->as(self::ICT_COMMANDER)->getJson(self::BASE . '/domain-dashboard?types=' . self::SOFTWARE_INSTALL)->assertOk()->json('data.last_activity');

        $this->assertSame(['last_view' => null, 'last_action' => null], $activity['approver']);
        $this->assertSame((int) $booking->serial_number, (int) $activity['vice_approver']['last_action']['serial']);
    }
}
