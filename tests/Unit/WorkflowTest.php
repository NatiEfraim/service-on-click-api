<?php

namespace Tests\Unit;

use App\Domain\Workflow\Routes\ClearanceGrantRoute;
use App\Domain\Workflow\Workflow;
use App\Enums\BookingStageEnum;
use App\Enums\RoleEnum;
use App\Enums\StatusBookingEnum as S;
use PHPUnit\Framework\TestCase;

/** The turn-based rules of the booking route, on their own (no framework, no database). Booking types: 1 car, 5 barber, 8 transportation, 11 food. */
class WorkflowTest extends TestCase
{
    private Workflow $workflow;

    protected function setUp(): void
    {
        // Transportation (8) starts at the control officer; barber is 5.
        $this->workflow = new Workflow(controlOfficerBookingTypeIds: [8], transportationBookingTypeId: 8, barberBookingTypeId: 5);
    }

    /**
     * @param ?S $hold the hold the booking is on, when $from is the status it was put on hold from (where it is parked)
     * @return array<int, int> the status ids the permissions allow from the status
     */
    private function targets(S $from, array $permissions, int $bookingTypeId, ?Workflow $workflow = null, ?S $hold = null): array
    {
        return array_map(fn (array $action): int => $action['status']->value, ($workflow ?? $this->workflow)->availableActions($from, $permissions, $bookingTypeId, $hold));
    }

    public function test_the_vice_approver_and_the_approver_stand_at_one_station_and_each_decides_finally(): void
    {
        $decision = [['status' => S::APPROVED, 'label' => 'אישור סופי'], ['status' => S::REJECTED, 'label' => 'דחייה סופית']];

        foreach (['vice_approver_1', 'approver_1', 'admin_1'] as $permission) {
            $this->assertSame($decision, $this->workflow->availableActions(S::RECEIVED, [$permission], 1), $permission);
            $this->assertSame([5, 7], $this->targets(S::APPROVED, [$permission], 1), "{$permission} closes or cancels it once it is approved");

            // Nobody passes a request on to a second answer any more (15 / 16).
            $this->assertFalse($this->workflow->canChangeTo(S::RECEIVED, S::VICE_APPROVER_APPROVED, [$permission], 1), $permission);
            $this->assertFalse($this->workflow->canChangeTo(S::RECEIVED, S::VICE_APPROVER_REJECTED, [$permission], 1), $permission);
        }

        $this->assertSame([RoleEnum::VICE_APPROVER, RoleEnum::APPROVER], BookingStageEnum::APPROVER->actingRoles());
        $this->assertSame([RoleEnum::VICE_APPROVER, RoleEnum::APPROVER], BookingStageEnum::REALIZATION->actingRoles());
    }

    public function test_a_final_answer_is_the_vice_approvers_only_when_they_have_no_higher_role_on_the_type(): void
    {
        $answer = fn (S $status, array $permissions, int $typeId = 1): ?bool => Workflow::viceApproverAnswer($status, $permissions, $typeId);

        $this->assertTrue($answer(S::APPROVED, ['vice_approver_1']));
        $this->assertFalse($answer(S::REJECTED, ['vice_approver_1', 'user_1', 'approver_2']));

        foreach ([['approver_1'], ['admin_1'], ['vice_approver_1', 'approver_1'], ['vice_approver_1', 'admin_1'], ['vice_approver_2'], ['transportation_control_officer_1'], []] as $permissions) {
            $this->assertNull($answer(S::APPROVED, $permissions), implode('+', $permissions));
            $this->assertNull($answer(S::REJECTED, $permissions), implode('+', $permissions));
        }

        // Closing, canceling and waiting are not an answer; the statuses of the old route and of the barber speak for themselves.
        foreach ([S::RECEIVED, S::COMPLETED, S::CANCELED_BY_APPROVER, S::WAITING_FOR_EXTERNAL_PARTY, S::PENDING_FILE, S::CONTROL_OFFICER_APPROVED, S::CONTROL_OFFICER_REJECTED] as $status) {
            $this->assertNull($answer($status, ['vice_approver_1']), $status->name);
        }

        $this->assertSame([true, false], [$answer(S::VICE_APPROVER_APPROVED, []), $answer(S::VICE_APPROVER_REJECTED, [])]);
        $this->assertSame([true, false], [$answer(S::APPROVED_BY_BARBER, ['barber_5'], 5), $answer(S::CANCELED_BY_BARBER, ['barber_5'], 5)]);
    }

    public function test_the_domain_handler_of_an_infosec_type_holds_the_whole_route(): void
    {
        foreach ([['infosec_officer_15', 15], ['infosec_officer_16', 16]] as [$permission, $typeId]) {
            // The one answer, then the closing.
            $this->assertSame([3, 4], $this->targets(S::RECEIVED, [$permission], $typeId), $permission);
            // A request left at the old statuses 15 / 16 waits for them too, so none is stranded.
            $this->assertSame([3, 4], $this->targets(S::VICE_APPROVER_APPROVED, [$permission], $typeId), $permission);
            $this->assertSame([3, 4], $this->targets(S::VICE_APPROVER_REJECTED, [$permission], $typeId), $permission);
            $this->assertSame([5, 7], $this->targets(S::APPROVED, [$permission], $typeId), $permission);

            foreach ([S::REJECTED, S::COMPLETED, S::CANCELED_BY_APPROVER, S::CANCELED_BY_USER] as $closed) {
                $this->assertSame([], $this->targets($closed, [$permission], $typeId), "{$permission} on {$closed->name}");
            }

            // The stages stay the generic ones, so no screen needs a new one.
            $this->assertSame(BookingStageEnum::APPROVER, $this->workflow->stageOf(S::RECEIVED, $typeId));
            $this->assertSame(BookingStageEnum::REALIZATION, $this->workflow->stageOf(S::APPROVED, $typeId));
        }

        // Only on the type they hold the permission for; the old ICT handler permission moves nothing anywhere
        // (ICT runs on IctServiceDeskRoute now - see the ICT service desk section below).
        $this->assertSame([], $this->targets(S::RECEIVED, ['infosec_officer_15'], 17));
        $this->assertSame([], $this->targets(S::RECEIVED, ['ict_handler_20'], 1));
        $this->assertSame([], $this->targets(S::RECEIVED, ['ict_handler_20'], 20));

        // The rejection and the cancellation need a comment, as everywhere.
        $this->assertNotNull(Workflow::validateComment(S::REJECTED, ''));
        $this->assertNotNull(Workflow::validateComment(S::CANCELED_BY_APPROVER, ''));
        $this->assertNull(Workflow::validateComment(S::APPROVED, ''));

        // The admin of a type (the super admin on every type) decides the same way.
        $this->assertSame([3, 4], $this->targets(S::RECEIVED, ['admin_15'], 15));
        // The officer's turn is not a vice approver's or an approver's elsewhere: on a car the permission is just another name.
        $this->assertSame([], $this->targets(S::RECEIVED, ['infosec_officer_15'], 1));
        $this->assertSame([3, 4], $this->targets(S::RECEIVED, ['vice_approver_1', 'infosec_officer_15'], 1));
    }

    public function test_a_booking_that_waits_for_an_external_party_keeps_the_moves_of_its_stage(): void
    {
        $workflow = new Workflow(controlOfficerBookingTypeIds: [8, 10], transportationBookingTypeId: 8, barberBookingTypeId: 5, waitingForExternalPartyBookingTypeIds: [8, 10, 11]);
        $wait = S::WAITING_FOR_EXTERNAL_PARTY;
        $food = ['out_unit_food_control_officer_10', 'vice_approver_10', 'approver_10'];

        // $from is where the booking is parked, 19 the hold it is on: the moves of that stage without 19 itself.
        foreach ([[S::RECEIVED, [[17, 18], [3, 4], [3, 4]]], [S::CONTROL_OFFICER_APPROVED, [[], [3, 4], [3, 4]]], [S::VICE_APPROVER_APPROVED, [[], [3, 4], [3, 4]]]] as [$parked, $expected]) {
            foreach ($food as $index => $permission) {
                $this->assertSame($expected[$index], $this->targets($parked, [$permission], 10, $workflow, $wait), "{$permission} at {$parked->name}");
            }
        }

        // Transportation keeps its supplier holds too; without the wait 19 is offered as before.
        $this->assertSame([17, 18, 8, 9, 10], $this->targets(S::RECEIVED, ['transportation_control_officer_8'], 8, $workflow, $wait));
        $this->assertSame([17, 18, 8, 9, 10, 19], $this->targets(S::RECEIVED, ['transportation_control_officer_8'], 8, $workflow));
        $this->assertSame([17, 18, 9, 10, 19], $this->targets(S::RECEIVED, ['transportation_control_officer_8'], 8, $workflow, S::PENDING_FILE));

        // A type without a control officer waits at the station of the decision, for both of its people.
        foreach (['vice_approver_11', 'approver_11'] as $permission) {
            $this->assertSame([3, 4, 19], $this->targets(S::RECEIVED, [$permission], 11, $workflow), $permission);
            $this->assertSame([3, 4], $this->targets(S::RECEIVED, [$permission], 11, $workflow, $wait), $permission);
        }
    }

    public function test_a_request_left_at_the_old_statuses_of_the_vice_approver_waits_for_the_same_two_people(): void
    {
        foreach ([S::VICE_APPROVER_APPROVED, S::VICE_APPROVER_REJECTED, S::PROCESSING] as $old) {
            $this->assertSame(BookingStageEnum::APPROVER, $this->workflow->stageOf($old, 1), $old->name);
            $this->assertSame([3, 4], $this->targets($old, ['approver_1'], 1), $old->name);
            $this->assertSame([3, 4], $this->targets($old, ['vice_approver_1'], 1), $old->name);
        }
    }

    public function test_whoever_decides_may_decide_from_every_status_before_the_decision(): void
    {
        // The station of the decision on a car (received, and what the control officer left behind) and the control officer's station on a transport.
        $stages = [[S::RECEIVED, 1], [S::PROCESSING_BY_CONTROL_OFFICER, 1], [S::RECEIVED, 8], [S::CONTROL_OFFICER_APPROVED, 8], [S::CONTROL_OFFICER_REJECTED, 8]];

        foreach ($stages as [$from, $bookingTypeId]) {
            foreach (['vice_approver_', 'approver_', 'admin_'] as $role) {
                foreach ([S::APPROVED, S::REJECTED] as $decision) {
                    $this->assertTrue($this->workflow->canChangeTo($from, $decision, [$role . $bookingTypeId], $bookingTypeId), "{$role}{$bookingTypeId} from {$from->name} to {$decision->name}");
                }
            }
        }

        // The same words from both stations, and nothing in between: the approval goes to the realization and the rejection closes the booking.
        $decision = [['status' => S::APPROVED, 'label' => 'אישור סופי'], ['status' => S::REJECTED, 'label' => 'דחייה סופית']];
        $this->assertSame($decision, array_slice($this->workflow->availableActions(S::RECEIVED, ['approver_8'], 8), 0, 2));
        $this->assertSame($decision, array_slice($this->workflow->availableActions(S::CONTROL_OFFICER_APPROVED, ['approver_8'], 8), 0, 2));
        $this->assertSame(BookingStageEnum::REALIZATION, $this->workflow->stageOf(S::APPROVED, 1));
        $this->assertSame(BookingStageEnum::CLOSED, $this->workflow->stageOf(S::REJECTED, 1));
    }

    public function test_before_the_decision_nothing_of_the_stations_after_it_is_offered_and_the_control_officer_never_decides(): void
    {
        foreach (['vice_approver_1', 'approver_1', 'admin_1'] as $permission) {
            // Completing and canceling need an approved booking, the barber's mark is of another type.
            $this->assertFalse($this->workflow->canChangeTo(S::RECEIVED, S::COMPLETED, [$permission], 1));
            $this->assertFalse($this->workflow->canChangeTo(S::RECEIVED, S::CANCELED_BY_APPROVER, [$permission], 1), $permission . ': canceling is for an approved booking');
            $this->assertFalse($this->workflow->canChangeTo(S::RECEIVED, S::APPROVED_BY_BARBER, [$permission], 1));
            $this->assertFalse($this->workflow->canChangeTo(S::RECEIVED, S::CANCELED_BY_USER, [$permission], 1));
        }

        // Each of the three may also let a transportation wait for the supplier, from both stations.
        foreach ([S::PENDING_FILE, S::PENDING_PROCESSING, S::PENDING_APPROVED] as $hold) {
            foreach (['vice_approver_8', 'approver_8', 'admin_8'] as $permission) {
                $this->assertTrue($this->workflow->canChangeTo(S::RECEIVED, $hold, [$permission], 8), "{$permission} {$hold->name}");
                $this->assertTrue($this->workflow->canChangeTo(S::CONTROL_OFFICER_APPROVED, $hold, [$permission], 8), "{$permission} {$hold->name}");
            }
        }

        // The control officer has no final say, and the approver and the vice approver do not answer in the control officer's name.
        foreach ([S::APPROVED, S::REJECTED] as $decision) {
            $this->assertFalse($this->workflow->canChangeTo(S::RECEIVED, $decision, ['transportation_control_officer_8'], 8));
        }

        foreach ([S::CONTROL_OFFICER_APPROVED, S::CONTROL_OFFICER_REJECTED] as $answer) {
            $this->assertFalse($this->workflow->canChangeTo(S::RECEIVED, $answer, ['vice_approver_8', 'approver_8'], 8));
            $this->assertTrue($this->workflow->canChangeTo(S::RECEIVED, $answer, ['admin_8'], 8));
        }

        // Per booking type; nothing for a person without a role in it.
        $this->assertSame([], $this->targets(S::RECEIVED, ['approver_2', 'admin_2', 'user_1'], 1));

        // After the decision the realization, then nothing.
        $this->assertSame([5, 7], $this->targets(S::APPROVED, ['approver_1'], 1));
        $this->assertSame([], $this->targets(S::COMPLETED, ['approver_1', 'admin_1'], 1));
        $this->assertSame([], $this->targets(S::REJECTED, ['approver_1', 'admin_1'], 1));
    }

    public function test_every_rejection_a_role_is_offered_needs_a_comment(): void
    {
        $rejections = [S::REJECTED, S::VICE_APPROVER_REJECTED, S::CONTROL_OFFICER_REJECTED, S::CANCELED_BY_APPROVER, S::CANCELED_BY_BARBER];
        $rolesByType = [
            8 => ['transportation_control_officer_8', 'vice_approver_8', 'approver_8', 'admin_8'],
            5 => ['approver_5', 'admin_5'],
        ];

        foreach ($rolesByType as $bookingTypeId => $roles) {
            foreach (S::cases() as $from) {
                foreach ($roles as $permission) {
                    foreach ($this->workflow->availableActions($from, [$permission], $bookingTypeId) as $action) {
                        if (in_array($action['status'], $rejections, true)) {
                            $this->assertNotNull(Workflow::validateComment($action['status'], ''), "{$permission} from {$from->name} to {$action['status']->name}");
                        }
                    }
                }
            }
        }
    }

    public function test_a_closed_booking_has_no_actions_and_a_permission_is_per_booking_type(): void
    {
        $this->assertSame([], $this->targets(S::COMPLETED, ['approver_1', 'vice_approver_1', 'admin_1'], 1));
        $this->assertSame([], $this->targets(S::VICE_APPROVER_APPROVED, ['approver_2'], 1));
    }

    public function test_the_admin_holds_every_turn_of_the_type_they_administer(): void
    {
        // The same moves as whoever's turn it is: the control officer's (in transportation) and the final decision (3, 4).
        $this->assertSame([3, 4], $this->targets(S::RECEIVED, ['admin_1'], 1));
        $this->assertSame([3, 4], $this->targets(S::VICE_APPROVER_APPROVED, ['admin_1'], 1));
        $this->assertSame([5, 7], $this->targets(S::APPROVED, ['admin_1'], 1));
        $this->assertSame([17, 18, 8, 9, 10, 3, 4], $this->targets(S::RECEIVED, ['admin_8'], 8));
        $this->assertSame([3, 4, 8, 9, 10], $this->targets(S::CONTROL_OFFICER_APPROVED, ['admin_8'], 8));
        $this->assertSame([3, 4, 8, 10], $this->targets(S::PENDING_PROCESSING, ['admin_8'], 8));

        // An appointment of the barber: the admin approves or cancels it, and may cancel it after the approval too.
        $this->assertSame([11, 7], $this->targets(S::RECEIVED, ['admin_5'], 5));
        $this->assertSame([7], $this->targets(S::APPROVED_BY_BARBER, ['admin_5'], 5));
    }

    public function test_the_admin_is_strongest_in_the_roles_but_cannot_act_for_the_requester_or_on_a_closed_booking(): void
    {
        $this->assertTrue($this->workflow->canChangeTo(S::RECEIVED, S::APPROVED, ['admin_1'], 1), 'decides for the people of the domain');
        $this->assertTrue($this->workflow->canChangeTo(S::RECEIVED, S::REJECTED, ['admin_1'], 1), 'and rejects too');
        $this->assertFalse($this->workflow->canChangeTo(S::RECEIVED, S::CANCELED_BY_USER, ['admin_1'], 1), 'the requester cancels in the app');

        foreach ([S::REJECTED, S::COMPLETED, S::CANCELED_BY_APPROVER, S::CANCELED_BY_USER] as $closed) {
            $this->assertSame([], $this->targets($closed, ['admin_1'], 1), $closed->name . ' is closed for the admin too');
        }

        // The permission is per booking type.
        $this->assertSame([], $this->targets(S::RECEIVED, ['admin_2'], 1));
        $this->assertSame([], $this->targets(S::RECEIVED, ['admin_1'], 2));
    }

    public function test_a_person_with_both_roles_on_one_type_gets_each_button_once(): void
    {
        $permissions = ['approver_1', 'vice_approver_1'];

        $this->assertSame([3, 4], $this->targets(S::RECEIVED, $permissions, 1));
        $this->assertSame([5, 7], $this->targets(S::APPROVED, $permissions, 1));
    }

    public function test_transportation_starts_at_the_control_officer_who_may_also_put_it_on_hold(): void
    {
        $this->assertSame([17, 18, 8, 9, 10], $this->targets(S::RECEIVED, ['transportation_control_officer_8'], 8));
        // The people of the decision do not have to wait for the control officer (own test below), who has no say on a car.
        $this->assertSame([3, 4, 8, 9, 10], $this->targets(S::RECEIVED, ['approver_8'], 8));
        $this->assertSame([], $this->targets(S::RECEIVED, ['transportation_control_officer_1'], 1));
    }

    public function test_the_people_of_the_decision_may_answer_a_transportation_before_the_control_officer(): void
    {
        foreach (['vice_approver_8', 'approver_8'] as $permission) {
            // Waiting at the control officer: exactly the buttons of their own station, skipping 17 / 18.
            $this->assertSame([3, 4, 8, 9, 10], $this->targets(S::RECEIVED, [$permission], 8), $permission);
            $this->assertSame(
                $this->workflow->availableActions(S::CONTROL_OFFICER_APPROVED, [$permission], 8),
                $this->workflow->availableActions(S::RECEIVED, [$permission], 8),
                "{$permission}: the same buttons, with the same labels, as at their own station"
            );

            // Correcting a date or a time stays with the control officer, whose turn it is.
            $this->assertFalse($this->workflow->canEditValues(S::RECEIVED, [$permission], 8), $permission);
        }

        $this->assertSame([], $this->targets(S::RECEIVED, ['vice_approver_1'], 8), 'the permission is per booking type');

        // The control officer does not reach above their stage either.
        $this->assertSame([], $this->targets(S::CONTROL_OFFICER_APPROVED, ['transportation_control_officer_8'], 8));
        $this->assertSame([], $this->targets(S::VICE_APPROVER_APPROVED, ['transportation_control_officer_8'], 8));
    }

    public function test_a_move_two_roles_offer_is_listed_once(): void
    {
        // An admin who is also a vice approver: the waits are offered by both stations, the answers of the control officer and the decision once each.
        $targets = $this->targets(S::RECEIVED, ['admin_8', 'vice_approver_8'], 8);

        $this->assertSame([17, 18, 8, 9, 10, 3, 4], $targets);
        $this->assertSame(array_values(array_unique($targets)), $targets);
        $this->assertSame([17, 18, 8, 9, 10, 3, 4], $this->targets(S::RECEIVED, ['transportation_control_officer_8', 'vice_approver_8'], 8));
    }

    public function test_in_transportation_the_route_goes_control_officer_then_the_decision_then_the_realization(): void
    {
        $this->assertSame(BookingStageEnum::CONTROL_OFFICER, $this->workflow->stageOf(S::RECEIVED, 8));

        foreach ([S::CONTROL_OFFICER_APPROVED, S::CONTROL_OFFICER_REJECTED, S::VICE_APPROVER_APPROVED] as $status) {
            $this->assertSame(BookingStageEnum::APPROVER, $this->workflow->stageOf($status, 8), $status->name);
            $this->assertSame([3, 4, 8, 9, 10], $this->targets($status, ['vice_approver_8'], 8), $status->name);
            $this->assertSame([3, 4, 8, 9, 10], $this->targets($status, ['approver_8'], 8), $status->name);
        }

        $this->assertSame(BookingStageEnum::REALIZATION, $this->workflow->stageOf(S::APPROVED, 8));

        // On every other type the route starts at the decision.
        $this->assertSame(BookingStageEnum::APPROVER, $this->workflow->stageOf(S::RECEIVED, 11));
    }

    public function test_the_waits_have_a_name_of_their_own_for_the_filter_and_the_people_of_the_decision_act_on_them(): void
    {
        $names = [[S::PENDING_FILE, BookingStageEnum::SUPPLIER_FILES], [S::PENDING_PROCESSING, BookingStageEnum::SUPPLIER_APPROVAL], [S::PENDING_APPROVED, BookingStageEnum::SUPPLIER_NUMBER], [S::WAITING_FOR_EXTERNAL_PARTY, BookingStageEnum::EXTERNAL_PARTY]];

        foreach ($names as [$wait, $stage]) {
            $this->assertSame($stage, $this->workflow->stageOf($wait, 8));
            $this->assertTrue($stage->isWait());
            $this->assertSame([], $this->targets($wait, ['transportation_control_officer_8'], 8), $wait->name);
        }

        $this->assertSame([3, 4, 8, 10], $this->targets(S::PENDING_PROCESSING, ['approver_8'], 8));
        $this->assertSame([3, 4, 8, 10], $this->targets(S::PENDING_PROCESSING, ['vice_approver_8'], 8));

        foreach ([BookingStageEnum::CONTROL_OFFICER, BookingStageEnum::APPROVER, BookingStageEnum::REALIZATION, BookingStageEnum::CLOSED, BookingStageEnum::BARBER, BookingStageEnum::SERVICE_DESK_QUEUE] as $station) {
            $this->assertFalse($station->isWait(), $station->value);
        }

        // A link or a saved filter from when the vice approver had a station of their own finds the one station both stand at now.
        $this->assertSame(BookingStageEnum::APPROVER, BookingStageEnum::fromFilter('vice_approver'));
        $this->assertSame(BookingStageEnum::APPROVER, BookingStageEnum::fromFilter('approver'));
        $this->assertNull(BookingStageEnum::fromFilter('no_such_stage'));
    }

    public function test_a_hold_never_moves_a_transportation_booking_it_stays_with_the_stage_it_was_put_on_hold_from(): void
    {
        // Put on hold at the control officer's stage (parked at status 1): still the control officer's, with the other two holds and the same skips.
        $this->assertSame([17, 18, 9, 10], $this->targets(S::RECEIVED, ['transportation_control_officer_8'], 8, hold: S::PENDING_FILE));
        $this->assertSame([3, 4, 9, 10], $this->targets(S::RECEIVED, ['vice_approver_8'], 8, hold: S::PENDING_FILE));
        $this->assertSame([3, 4, 9, 10], $this->targets(S::RECEIVED, ['approver_8'], 8, hold: S::PENDING_FILE));
        $this->assertSame([17, 18, 9, 10, 3, 4], $this->targets(S::RECEIVED, ['admin_8'], 8, hold: S::PENDING_FILE));
        $this->assertSame(BookingStageEnum::CONTROL_OFFICER, $this->workflow->stageOf(S::RECEIVED, 8));

        // At the station of the decision (parked at what the control officer left, at a status of the old route or at the old "in handling" ones).
        foreach ([S::CONTROL_OFFICER_APPROVED, S::CONTROL_OFFICER_REJECTED, S::PROCESSING_BY_CONTROL_OFFICER, S::VICE_APPROVER_APPROVED, S::VICE_APPROVER_REJECTED, S::PROCESSING] as $parked) {
            foreach (['vice_approver_8', 'approver_8', 'admin_8'] as $permission) {
                $this->assertSame([3, 4, 8, 10], $this->targets($parked, [$permission], 8, hold: S::PENDING_PROCESSING), "{$permission} at {$parked->name}");
            }

            $this->assertSame([], $this->targets($parked, ['transportation_control_officer_8'], 8, hold: S::PENDING_PROCESSING), 'the control officer is done with it');
        }
    }

    public function test_the_hold_a_booking_is_on_is_never_offered_again_and_the_other_two_always_are(): void
    {
        foreach ([S::PENDING_FILE, S::PENDING_PROCESSING, S::PENDING_APPROVED] as $hold) {
            foreach ([[S::RECEIVED, 'admin_8'], [S::CONTROL_OFFICER_APPROVED, 'vice_approver_8'], [S::VICE_APPROVER_APPROVED, 'approver_8'], [S::RECEIVED, 'transportation_control_officer_8']] as [$parked, $permission]) {
                $targets = $this->targets($parked, [$permission], 8, hold: $hold);

                $this->assertNotContains($hold->value, $targets, "{$permission} on {$hold->name}");

                foreach (array_diff([8, 9, 10], [$hold->value]) as $other) {
                    $this->assertContains($other, $targets, "{$permission} on {$hold->name}");
                }
            }
        }
    }

    public function test_a_booking_on_hold_can_still_have_its_values_corrected_by_the_role_it_is_parked_with(): void
    {
        // The position decides, so the control officer who put it on hold may still move its date; nobody gains the right by the hold alone.
        $this->assertTrue($this->workflow->canEditValues(S::RECEIVED, ['transportation_control_officer_8'], 8));
        $this->assertFalse($this->workflow->canEditValues(S::RECEIVED, ['vice_approver_8'], 8));
        $this->assertTrue($this->workflow->canEditValues(S::CONTROL_OFFICER_APPROVED, ['vice_approver_8'], 8));
        $this->assertTrue($this->workflow->canEditValues(S::CONTROL_OFFICER_APPROVED, ['approver_8'], 8));
        $this->assertFalse($this->workflow->canEditValues(S::CONTROL_OFFICER_APPROVED, ['transportation_control_officer_8'], 8));
        $this->assertTrue($this->workflow->canEditValues(S::VICE_APPROVER_APPROVED, ['approver_8'], 8));
    }

    public function test_which_statuses_a_booking_can_be_put_on_hold_from_and_which_are_holds(): void
    {
        $this->assertSame([8, 9, 10], S::holdIds());

        foreach ([S::RECEIVED, S::PROCESSING, S::PROCESSING_BY_CONTROL_OFFICER, S::CONTROL_OFFICER_APPROVED, S::CONTROL_OFFICER_REJECTED, S::VICE_APPROVER_APPROVED, S::VICE_APPROVER_REJECTED] as $stage) {
            $this->assertTrue($stage->canBeParked(), $stage->name);
        }

        foreach ([S::PENDING_FILE, S::PENDING_PROCESSING, S::PENDING_APPROVED, S::APPROVED, S::APPROVED_BY_BARBER, S::REJECTED, S::COMPLETED, S::CANCELED_BY_USER, S::CANCELED_BY_APPROVER, S::CANCELED_BY_BARBER, S::CANCELED_BY_CHANGING_TIME] as $other) {
            $this->assertFalse($other->canBeParked(), $other->name);
        }
    }

    /** @return array<int, array{0: int, 1: string}> the status and the label of every button at an appointment of the barber */
    private function appointmentButtons(S $current, array $permissions): array
    {
        return array_map(fn (array $action): array => [$action['status']->value, $action['label']], $this->workflow->availableActions($current, $permissions, 5));
    }

    public function test_the_barber_answers_an_appointment_and_the_people_above_approve_or_cancel_it(): void
    {
        $approve = [11, 'אישור התור'];
        $cancel = [7, 'ביטול התור'];

        $this->assertSame(BookingStageEnum::BARBER, $this->workflow->stageOf(S::RECEIVED, 5));
        $this->assertSame([RoleEnum::BARBER], BookingStageEnum::BARBER->actingRoles());

        $this->assertSame([$approve, [12, 'דחיית התור']], $this->appointmentButtons(S::RECEIVED, ['barber_5']));
        $this->assertSame([$approve, $cancel], $this->appointmentButtons(S::RECEIVED, ['approver_5']));
        $this->assertSame([$approve, $cancel], $this->appointmentButtons(S::RECEIVED, ['admin_5']));
        $this->assertSame([$cancel], $this->appointmentButtons(S::RECEIVED, ['vice_approver_5']), 'the vice approver cancels and does not approve');
        $this->assertSame([], $this->appointmentButtons(S::RECEIVED, ['barber_1', 'vice_approver_1', 'approver_1', 'admin_1', 'user_5']), 'not the roles of another type, not the requester');

        // A booking left in a status of the old route waits for the barber too, so it is not stranded.
        foreach ([S::PROCESSING, S::APPROVED, S::VICE_APPROVER_APPROVED, S::VICE_APPROVER_REJECTED] as $old) {
            $this->assertSame([$approve, [12, 'דחיית התור']], $this->appointmentButtons($old, ['barber_5']), $old->name);
        }

        // Rejecting and canceling need a comment; approving does not.
        $this->assertNotNull(Workflow::validateComment(S::CANCELED_BY_BARBER, ''));
        $this->assertNotNull(Workflow::validateComment(S::CANCELED_BY_APPROVER, ''));
        $this->assertNull(Workflow::validateComment(S::APPROVED_BY_BARBER, ''));
    }

    public function test_an_approved_appointment_can_still_be_canceled_and_a_canceled_one_is_closed_to_everybody(): void
    {
        $this->assertSame([[12, 'ביטול התור']], $this->appointmentButtons(S::APPROVED_BY_BARBER, ['barber_5']));

        foreach (['vice_approver_5', 'approver_5', 'admin_5'] as $above) {
            $this->assertSame([[7, 'ביטול התור']], $this->appointmentButtons(S::APPROVED_BY_BARBER, [$above]), $above);
        }

        $everyRole = ['barber_5', 'vice_approver_5', 'approver_5', 'admin_5'];

        foreach ([S::CANCELED_BY_APPROVER, S::CANCELED_BY_BARBER, S::CANCELED_BY_CHANGING_TIME, S::CANCELED_BY_USER] as $closed) {
            $this->assertSame(BookingStageEnum::CLOSED, $this->workflow->stageOf($closed, 5), $closed->name);
            $this->assertSame([], $this->appointmentButtons($closed, $everyRole), $closed->name);
            array_map(fn (string $role) => $this->assertSame([], $this->appointmentButtons($closed, [$role]), "{$closed->name} {$role}"), $everyRole);
        }

        // An approved appointment stays at the closed stage: it waits for nobody.
        $this->assertSame(BookingStageEnum::CLOSED, $this->workflow->stageOf(S::APPROVED_BY_BARBER, 5));
    }

    public function test_whoever_is_the_barber_too_acts_as_the_barber(): void
    {
        foreach (['vice_approver_5', 'approver_5', 'admin_5'] as $above) {
            $this->assertSame([[11, 'אישור התור'], [12, 'דחיית התור']], $this->appointmentButtons(S::RECEIVED, ['barber_5', $above]), $above);
            $this->assertSame([[12, 'ביטול התור']], $this->appointmentButtons(S::APPROVED_BY_BARBER, [$above, 'barber_5']), $above);
        }

        // The barber of another type is nobody here.
        $this->assertSame([[11, 'אישור התור'], [7, 'ביטול התור']], $this->appointmentButtons(S::RECEIVED, ['barber_1', 'approver_5']));
    }

    public function test_the_barber_type_and_the_others_do_not_mix_their_statuses(): void
    {
        // 13 is never a button - the system sets it when the barber's schedule changes - nor is 6 (the requester's) or any status of the standard route.
        $notButtons = [S::CANCELED_BY_CHANGING_TIME, S::CANCELED_BY_USER, S::VICE_APPROVER_APPROVED, S::VICE_APPROVER_REJECTED, S::APPROVED, S::REJECTED, S::COMPLETED];

        foreach ($notButtons as $never) {
            foreach (['barber_5', 'vice_approver_5', 'approver_5', 'admin_5'] as $role) {
                $this->assertFalse($this->workflow->canChangeTo(S::RECEIVED, $never, [$role], 5), "{$never->name} {$role}");
                $this->assertFalse($this->workflow->canChangeTo(S::APPROVED_BY_BARBER, $never, [$role], 5), "{$never->name} {$role}");
            }
        }

        $this->assertFalse($this->workflow->canChangeTo(S::RECEIVED, S::APPROVED_BY_BARBER, ['admin_1'], 1));
        $this->assertFalse($this->workflow->canChangeTo(S::RECEIVED, S::CANCELED_BY_BARBER, ['vice_approver_1'], 1));
        $this->assertFalse($this->workflow->canChangeTo(S::RECEIVED, S::CANCELED_BY_APPROVER, ['vice_approver_1'], 1), 'the vice approver of another type does not cancel');
        $this->assertSame([], $this->workflow->availableActions(S::APPROVED_BY_BARBER, ['admin_1', 'approver_1', 'vice_approver_1'], 1));
    }

    public function test_an_appointment_waits_for_whoever_may_approve_it(): void
    {
        foreach (['barber_5' => true, 'approver_5' => true, 'admin_5' => true, 'vice_approver_5' => false, 'user_5' => false] as $role => $waits) {
            $this->assertSame($waits, $this->workflow->waitsFor(S::RECEIVED, [$role], 5), $role);
            $this->assertSame($waits, $this->workflow->canEditValues(S::RECEIVED, [$role], 5), "{$role}: whoever may approve may correct the day or the hour");
            $this->assertFalse($this->workflow->waitsFor(S::APPROVED_BY_BARBER, [$role], 5), "{$role}: an approved appointment waits for nobody");
            $this->assertFalse($this->workflow->canEditValues(S::APPROVED_BY_BARBER, [$role], 5), "{$role}: not after the approval");
        }

        $this->assertFalse($this->workflow->canEditValues(S::RECEIVED, ['approver_1'], 5), 'the approver of another type');

        // The other types: a booking waits for whoever has a button on it, as before.
        $this->assertTrue($this->workflow->waitsFor(S::RECEIVED, ['vice_approver_1'], 1));
        $this->assertTrue($this->workflow->waitsFor(S::APPROVED, ['approver_1'], 1));
        $this->assertTrue($this->workflow->waitsFor(S::WAITING_FOR_CANCELLATION_APPROVAL, ['approver_11'], 11));
        $this->assertFalse($this->workflow->waitsFor(S::WAITING_FOR_CANCELLATION_APPROVAL, ['vice_approver_11'], 11));
    }

    public function test_a_barber_slot_is_held_until_the_booking_is_canceled(): void
    {
        $freed = array_map(fn (S $status): int => $status->value, array_values(array_filter(S::cases(), fn (S $status): bool => $status->freesBarberSlot())));

        $this->assertSame([5, 6, 7, 12, 13], $freed);
        $this->assertFalse(S::APPROVED_BY_BARBER->freesBarberSlot(), 'an approved appointment is still ahead');
        $this->assertTrue(S::APPROVED_BY_BARBER->canBeCanceledByUser(), 'and the requester may still cancel it');
        $this->assertFalse(S::CANCELED_BY_BARBER->canBeCanceledByUser());
    }

    public function test_nobody_here_sets_the_requesters_own_cancellation(): void
    {
        $this->assertTrue(Workflow::isRequesterOnly(S::CANCELED_BY_USER));
        $this->assertFalse($this->workflow->canChangeTo(S::RECEIVED, S::CANCELED_BY_USER, ['admin_1', 'approver_1', 'vice_approver_1'], 1));

        // A request to cancel is the requester's too; only the answer to one is given here.
        foreach (S::cases() as $from) {
            $this->assertTrue(Workflow::isRequesterOnly(S::WAITING_FOR_CANCELLATION_APPROVAL, $from), $from->name);
            $this->assertSame($from !== S::WAITING_FOR_CANCELLATION_APPROVAL, Workflow::isRequesterOnly(S::CANCELED_BY_USER, $from), $from->name);
            $this->assertNotContains(20, $this->targets($from, ['admin_11', 'approver_11', 'vice_approver_11'], 11), $from->name);
        }
    }

    public function test_a_request_to_cancel_waits_for_the_approver_who_agrees_or_returns_the_booking_to_where_it_was(): void
    {
        $waits = S::WAITING_FOR_CANCELLATION_APPROVAL;

        $this->assertSame(BookingStageEnum::APPROVER, $this->workflow->stageOf($waits, 11));
        $this->assertFalse($waits->isTerminal());
        $this->assertFalse($waits->isPendingForSupplier());
        $this->assertFalse($waits->canBeParked());
        $this->assertFalse($waits->canBeCanceledByUser(), 'they asked already');
        $this->assertTrue($waits->isActiveForCapacityValidation(), 'the meals are still ordered');

        foreach ([S::RECEIVED, S::CONTROL_OFFICER_APPROVED, S::VICE_APPROVER_APPROVED, S::VICE_APPROVER_REJECTED, S::APPROVED] as $before) {
            foreach (['approver_11', 'admin_11'] as $permission) {
                [$yes, $no] = $this->workflow->availableActions($waits, [$permission], 11, beforeCancellation: $before);

                $this->assertSame([S::CANCELED_BY_USER, 'אישור הביטול'], [$yes['status'], $yes['label']]);
                $this->assertSame([$before, 'דחיית הביטול', true, 'reject'], [$no['status'], $no['label'], $no['comment_required'], $no['direction']]);
            }
        }

        $this->assertSame([6, 1], $this->targets($waits, ['approver_11'], 11), 'where it was is not known: from the start, so nobody is passed over');
        $this->assertSame([], $this->targets($waits, ['vice_approver_11', 'user_11', 'approver_10', 'infosec_officer_11'], 11));
        $this->assertFalse($this->workflow->canEditValues($waits, ['approver_11', 'admin_11'], 11));

        $opening = \App\Enums\ActionTypeEnum::REJECT_BOOKING_CANCELLATION->getDisplayType() . ': ';
        $this->assertSame(Workflow::COMMENT_MAX_LENGTH, mb_strlen($opening) + Workflow::REFUSED_CANCELLATION_COMMENT_MAX_LENGTH);
        $this->assertNull(Workflow::validateComment(S::RECEIVED, $opening), 'the application accepts these characters');
    }

    public function test_without_a_control_officer_role_nothing_waits_for_one(): void
    {
        // Nobody holds the role for transportation in this setup: the route must not start at a stage no one can act in.
        $without = new Workflow(controlOfficerBookingTypeIds: [], transportationBookingTypeId: 8, barberBookingTypeId: 5);

        $this->assertSame(BookingStageEnum::APPROVER, $without->stageOf(S::RECEIVED, 8));
        $this->assertSame([3, 4, 8, 9, 10], $this->targets(S::RECEIVED, ['vice_approver_8'], 8, $without));
    }

    public function test_the_stage_of_a_status(): void
    {
        $this->assertSame(BookingStageEnum::APPROVER, $this->workflow->stageOf(S::RECEIVED, 1));
        $this->assertSame(BookingStageEnum::CONTROL_OFFICER, $this->workflow->stageOf(S::RECEIVED, 8));
        $this->assertSame(BookingStageEnum::APPROVER, $this->workflow->stageOf(S::CONTROL_OFFICER_APPROVED, 8));
        $this->assertSame('supplier', $this->workflow->stageOf(S::PENDING_PROCESSING, 8)->waitKind());
        $this->assertSame(BookingStageEnum::CLOSED, $this->workflow->stageOf(S::REJECTED, 1));
        $this->assertSame(BookingStageEnum::REALIZATION, $this->workflow->stageOf(S::APPROVED, 1));
        $this->assertSame(BookingStageEnum::BARBER, $this->workflow->stageOf(S::RECEIVED, 5));
        $this->assertSame(BookingStageEnum::CLOSED, $this->workflow->stageOf(S::APPROVED_BY_BARBER, 5));
    }

    public function test_values_are_corrected_by_whoever_has_the_turn_until_the_final_approval(): void
    {
        $this->assertTrue($this->workflow->canEditValues(S::VICE_APPROVER_APPROVED, ['approver_1'], 1), 'a request of the old route');
        $this->assertTrue($this->workflow->canEditValues(S::PENDING_PROCESSING, ['approver_8'], 8));
        $this->assertFalse($this->workflow->canEditValues(S::APPROVED, ['approver_1'], 1));
        $this->assertFalse($this->workflow->canEditValues(S::COMPLETED, ['approver_1'], 1));
        $this->assertTrue($this->workflow->canEditValues(S::RECEIVED, ['admin_1'], 1), 'the admin holds every turn');
        $this->assertTrue($this->workflow->canEditValues(S::VICE_APPROVER_APPROVED, ['admin_1'], 1));
        $this->assertFalse($this->workflow->canEditValues(S::APPROVED, ['admin_1'], 1), 'not after the final approval, not even for the admin');
        $this->assertFalse($this->workflow->canEditValues(S::RECEIVED, ['admin_2'], 1), 'the admin of another type');

        foreach (['vice_approver_', 'approver_'] as $role) {
            $this->assertTrue($this->workflow->canEditValues(S::RECEIVED, ["{$role}1"], 1), "{$role}: one station, both correct");
            $this->assertTrue($this->workflow->canEditValues(S::CONTROL_OFFICER_APPROVED, ["{$role}8"], 8), $role);
            $this->assertFalse($this->workflow->canEditValues(S::RECEIVED, ["{$role}8"], 8), "{$role}: not on the control officer's turn, even though they may decide before it");
        }

        $this->assertTrue($this->workflow->canEditValues(S::RECEIVED, ['transportation_control_officer_8'], 8));
        $this->assertFalse($this->workflow->canEditValues(S::CONTROL_OFFICER_APPROVED, ['transportation_control_officer_8'], 8));
        $this->assertFalse($this->workflow->canEditValues(S::RECEIVED, ['user_1', 'approver_2'], 1));
    }

    public function test_the_comment_rules(): void
    {
        $this->assertNotNull(Workflow::validateComment(S::REJECTED, ''), 'a rejection needs a comment');
        $this->assertNull(Workflow::validateComment(S::APPROVED, ''), 'an approval does not');
        $this->assertNull(Workflow::validateComment(S::REJECTED, 'חסר מידע'));
        $this->assertNotNull(Workflow::validateComment(S::REJECTED, str_repeat('א', 101)), 'at most 100 characters');
        $this->assertNull(Workflow::validateComment(S::REJECTED, str_repeat('א', 100)));

        // The whitelist: Hebrew, English, digits and a few signs are in it; everything else is not.
        $this->assertNull(Workflow::validateComment(S::REJECTED, 'Rejected 12 times! Call @ 03-1234567 (room #4), 50$.'));
        $this->assertNull(Workflow::validateComment(S::REJECTED, 'ו/או: "חסר מידע" - יש להשלים'));

        foreach (['<script>', 'a & b', '100%', 'a*b', 'a|b', 'a\\b', 'a{b}', 'a[b]', 'a;b', 'a=b', 'a?b', 'a`b', 'a~b', 'a^b', 'שָׁלוֹם'] as $refused) {
            $this->assertSame(Workflow::COMMENT_CHARACTERS_ERROR, Workflow::validateComment(S::REJECTED, $refused), $refused . ' is outside the whitelist');
        }

        // A line break is not refused: it becomes a space, so Enter in the comment box costs nobody their move.
        $this->assertNull(Workflow::validateComment(S::REJECTED, "שורה\nשורה"));
        $this->assertSame('שורה שורה', Workflow::normalizeComment("שורה\n  שורה "));

        // What leaves in the r2b file: cleaned, never refused - one bad character must not cost a whole file.
        $this->assertSame('bשלום/b 50', Workflow::sanitizeComment('<b>שלום</b> 50%'));
        $this->assertNull(Workflow::sanitizeComment('*** ***'));
        $this->assertNull(Workflow::sanitizeComment(null));
        $this->assertSame(Workflow::COMMENT_MAX_LENGTH, mb_strlen((string) Workflow::sanitizeComment(str_repeat('א', 250))));
    }

    public function test_the_food_cancellation_deadline_skips_friday_and_saturday(): void
    {
        // 2026-10-27 is a Tuesday: two business days before it is Sunday the 25th; three days before is Thursday the 22nd.
        $this->assertSame('2026-10-25', Workflow::lastAllowedCancellation(new \DateTimeImmutable('2026-10-27'), 2)->format('Y-m-d'));
        $this->assertSame('2026-10-22', Workflow::lastAllowedCancellation(new \DateTimeImmutable('2026-10-27'), 3)->format('Y-m-d'));
        $this->assertSame('23:59:59', Workflow::lastAllowedCancellation(new \DateTimeImmutable('2026-10-27'), 1)->format('H:i:s'));
    }

    public function test_the_terminal_statuses_are_the_closed_ones(): void
    {
        // 105 is the successful end of the clearance grant route (web only).
        $this->assertSame([4, 5, 6, 7, 12, 13, 105], S::terminalIds());
        $this->assertTrue(S::COMPLETED->isTerminal());
        $this->assertTrue(S::CLEARANCE_GRANTED->isTerminal());
        $this->assertFalse(S::PENDING_FILE->isTerminal());
        $this->assertFalse(S::AWAITING_CLEARANCE->isTerminal());
    }

    //----------------------------- A route of its own: the clearance grant (type 14) -----------------//

    private function withClearanceRoute(): Workflow
    {
        return new Workflow(controlOfficerBookingTypeIds: [8], transportationBookingTypeId: 8, barberBookingTypeId: 5, routes: [14 => new ClearanceGrantRoute()]);
    }

    public function test_a_type_with_a_route_of_its_own_follows_that_route_and_the_generic_types_are_untouched(): void
    {
        $workflow = $this->withClearanceRoute();

        // The route's stages, not the approver chain's.
        $this->assertSame(BookingStageEnum::INTERVIEW_ASSIGNMENT, $workflow->stageOf(S::INTERVIEW_ASSIGNMENT, 14));
        $this->assertSame(BookingStageEnum::INTERVIEW_SCHEDULED, $workflow->stageOf(S::INTERVIEW_SCHEDULED, 14));
        $this->assertSame(BookingStageEnum::INTERVIEWED, $workflow->stageOf(S::INTERVIEWED, 14));
        $this->assertSame(BookingStageEnum::AWAITING_CLEARANCE, $workflow->stageOf(S::AWAITING_CLEARANCE, 14));
        $this->assertSame(BookingStageEnum::CLOSED, $workflow->stageOf(S::CLEARANCE_GRANTED, 14));
        $this->assertSame(BookingStageEnum::CLOSED, $workflow->stageOf(S::REJECTED, 14));
        // Older data left in a generic status stands at the start of the route, not stranded.
        $this->assertSame(BookingStageEnum::INTERVIEW_ASSIGNMENT, $workflow->stageOf(S::RECEIVED, 14));
        $this->assertSame(S::INTERVIEW_ASSIGNMENT, $workflow->initialStatus(14));
        $this->assertSame(S::RECEIVED, $workflow->initialStatus(1));

        // The coordinator schedules and passes the interview on; the officer also moves back, refuses and closes; the super admin (admin_14) everything.
        $this->assertSame([102, 4], $this->targets(S::INTERVIEW_ASSIGNMENT, ['infosec_officer_14'], 14, $workflow));
        $this->assertSame([102], $this->targets(S::INTERVIEW_ASSIGNMENT, ['interview_coordinator_14'], 14, $workflow));
        // The scheduler moves it on when the moment passes; since 2026-12-03 the officer may also say it already happened.
        $this->assertSame([103, 101, 4], $this->targets(S::INTERVIEW_SCHEDULED, ['infosec_officer_14'], 14, $workflow));
        $this->assertSame([103], $this->targets(S::INTERVIEW_SCHEDULED, ['interview_coordinator_14'], 14, $workflow), 'the coordinator may say the interview happened, nothing more');
        $this->assertSame([104, 101, 4], $this->targets(S::INTERVIEWED, ['infosec_officer_14'], 14, $workflow));
        $this->assertSame([104], $this->targets(S::INTERVIEWED, ['interview_coordinator_14'], 14, $workflow));
        $this->assertSame([105, 101, 4], $this->targets(S::AWAITING_CLEARANCE, ['infosec_officer_14'], 14, $workflow));
        $this->assertSame([], $this->targets(S::AWAITING_CLEARANCE, ['interview_coordinator_14'], 14, $workflow));
        $this->assertSame([102, 4], $this->targets(S::INTERVIEW_ASSIGNMENT, ['admin_14'], 14, $workflow));
        $this->assertSame([], $this->targets(S::CLEARANCE_GRANTED, ['infosec_officer_14', 'admin_14'], 14, $workflow));

        // Nothing of the approver chain opens the route, and the requester has no button.
        $this->assertSame([], $this->targets(S::INTERVIEW_ASSIGNMENT, ['approver_14', 'vice_approver_14', 'department_security_officer_14', 'infosec_officer_15'], 14, $workflow));
        $this->assertFalse($workflow->canChangeTo(S::INTERVIEW_ASSIGNMENT, S::APPROVED, ['admin_14'], 14));

        // The transition carries what the move needs; a move back clears the interview and needs a comment.
        $schedule = $workflow->transitionFor(14, S::INTERVIEW_ASSIGNMENT, S::INTERVIEW_SCHEDULED);
        $this->assertTrue($schedule->requiresHandler);
        $this->assertSame(['interview_location', 'interview_date', 'interview_time'], $schedule->requiredFields);
        $back = $workflow->transitionFor(14, S::AWAITING_CLEARANCE, S::INTERVIEW_ASSIGNMENT);
        $this->assertTrue($back->commentRequired);
        $this->assertSame(['interview_location', 'interview_date', 'interview_time'], $back->clearsFields);
        $this->assertNotNull(Workflow::validateComment(S::INTERVIEW_ASSIGNMENT, '', $back->commentRequired));
        $this->assertNull(Workflow::validateComment(S::INTERVIEW_SCHEDULED, '', $schedule->commentRequired));
        // 102 -> 103 is reached two ways: the scheduler's automatic move, and the manual "התחקיר בוצע". transitionFor
        // looks for the MANUAL one, so it finds the button and not the clock.
        $interviewed = $workflow->transitionFor(14, S::INTERVIEW_SCHEDULED, S::INTERVIEWED);
        $this->assertSame('התחקיר בוצע', $interviewed->label);
        $this->assertNull($interviewed->auto);
        $this->assertFalse($interviewed->commentRequired);

        // The handler fields are written while the request waits for the assignment or the interview, by the route's roles.
        $this->assertTrue($workflow->canEditValues(S::INTERVIEW_ASSIGNMENT, ['interview_coordinator_14'], 14));
        $this->assertTrue($workflow->canEditValues(S::INTERVIEW_SCHEDULED, ['infosec_officer_14'], 14));
        $this->assertFalse($workflow->canEditValues(S::INTERVIEWED, ['infosec_officer_14'], 14));
        $this->assertFalse($workflow->canEditValues(S::INTERVIEW_ASSIGNMENT, ['department_security_officer_14'], 14));

        // The generic types did not move: a car still waits for the people of its domain.
        $this->assertSame([3, 4], $this->targets(S::RECEIVED, ['vice_approver_1'], 1, $workflow));
        $this->assertSame([5, 105], $workflow->completedStatusIds());
    }

    public function test_every_status_has_an_action_type_for_the_timeline(): void
    {
        foreach (S::cases() as $status) {
            $this->assertGreaterThan(0, $status->getActionType()->value, $status->name);
        }
    }

    //----------------------------- A route of its own: the ICT service desk (types 20-25) -----------------//

    private function withIctRoute(): Workflow
    {
        $ict = new \App\Domain\Workflow\Routes\IctServiceDeskRoute();

        return new Workflow(controlOfficerBookingTypeIds: [8], transportationBookingTypeId: 8, barberBookingTypeId: 5, routes: [20 => $ict, 21 => $ict]);
    }

    public function test_the_ict_service_desk_route_gives_the_desk_its_buttons(): void
    {
        $workflow = $this->withIctRoute();

        // The desk's stages, not the approver chain's; a new request starts in the queue.
        $this->assertSame(BookingStageEnum::SERVICE_DESK_QUEUE, $workflow->stageOf(S::RECEIVED, 20));
        $this->assertSame(BookingStageEnum::SERVICE_DESK_HANDLING, $workflow->stageOf(S::IN_SERVICE_DESK, 20));
        $this->assertSame(BookingStageEnum::CLOSED, $workflow->stageOf(S::COMPLETED, 20));
        $this->assertSame(BookingStageEnum::SERVICE_DESK_QUEUE, $workflow->stageOf(S::APPROVED, 20), 'older data waits in the queue');
        $this->assertSame(S::RECEIVED, $workflow->initialStatus(20));

        // The representative and the commander take, close and put back; only the commander reopens; the super admin (admin_20) everything.
        foreach (['vice_approver_20', 'admin_ict_20', 'admin_20'] as $permission) {
            $this->assertSame([151, 5, 7], $this->targets(S::RECEIVED, [$permission], 20, $workflow), $permission);
            $this->assertSame([5, 7, 1], $this->targets(S::IN_SERVICE_DESK, [$permission], 20, $workflow), $permission);
        }

        $this->assertSame([], $this->targets(S::COMPLETED, ['vice_approver_20'], 20, $workflow), 'reopening is not the representative\'s');
        $this->assertSame([151], $this->targets(S::COMPLETED, ['admin_ict_20'], 20, $workflow));
        $this->assertSame([151], $this->targets(S::CANCELED_BY_APPROVER, ['admin_ict_20'], 20, $workflow));
        $this->assertSame([151], $this->targets(S::COMPLETED, ['admin_20'], 20, $workflow), 'the super admin holds the commander\'s moves');
        $this->assertSame([], $this->targets(S::CANCELED_BY_USER, ['admin_ict_20'], 20, $workflow), 'the requester\'s own cancellation is final');

        // The permission is per type; the requester, the old ICT handler and the roles of the chain have no button.
        $this->assertSame([], $this->targets(S::RECEIVED, ['vice_approver_20'], 21, $workflow));
        $this->assertSame([], $this->targets(S::RECEIVED, ['user_20', 'ict_handler_20', 'approver_20'], 20, $workflow));

        // The take carries the assignment, the way back the release; closing without doing and reopening need a comment, the rest do not.
        $take = $workflow->transitionFor(20, S::RECEIVED, S::IN_SERVICE_DESK);
        $this->assertTrue($take->assignsActor);
        $back = $workflow->transitionFor(20, S::IN_SERVICE_DESK, S::RECEIVED);
        $this->assertTrue($back->releasesHandler);
        $this->assertNull(Workflow::validateComment(S::RECEIVED, '', $back->commentRequired), 'back to the queue: the comment is optional');
        $this->assertNotNull(Workflow::validateComment(S::CANCELED_BY_APPROVER, '', $workflow->transitionFor(20, S::IN_SERVICE_DESK, S::CANCELED_BY_APPROVER)->commentRequired));
        $this->assertNull(Workflow::validateComment(S::COMPLETED, '', $workflow->transitionFor(20, S::IN_SERVICE_DESK, S::COMPLETED)->commentRequired));
        $this->assertNotNull(Workflow::validateComment(S::IN_SERVICE_DESK, '', $workflow->transitionFor(20, S::COMPLETED, S::IN_SERVICE_DESK)->commentRequired), 'a reopen explains itself');

        // No handler section on the ICT forms: nobody edits values through the route.
        $this->assertFalse($workflow->canEditValues(S::RECEIVED, ['vice_approver_20', 'admin_ict_20'], 20));

        // The generic types did not move, and the desk's success counts as done.
        $this->assertSame([3, 4], $this->targets(S::RECEIVED, ['vice_approver_1'], 1, $workflow));
        $this->assertSame([5], $workflow->completedStatusIds());
    }
}
