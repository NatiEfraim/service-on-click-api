<?php

namespace Tests\Feature;

use App\Domain\Workflow\Workflow;
use App\Enums\BookingStageEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Enums\UnitEnum;
use App\Models\Booking;
use App\Models\User;

/**
 * The status route the website and the mobile application share, case by case: booking type x status x where it was parked x role -> the buttons.
 * The same file is checked by the mobile project. It is written from the agreed contract and not from the code, so a change on one side only fails here.
 */
class SharedRouteCasesTest extends ManagementTestCase
{
    private const STATIONS = [
        'control_officer' => BookingStageEnum::CONTROL_OFFICER,
        'decision' => BookingStageEnum::APPROVER,
        'realization' => BookingStageEnum::REALIZATION,
        'end' => BookingStageEnum::CLOSED,
    ];

    private function cases(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/shared-route-cases.json')), true, 512, JSON_THROW_ON_ERROR)['cases'];
    }

    private function permission(string $role, int $bookingTypeId): string
    {
        $roleEnum = $role === 'control_officer' ? RoleEnum::controlOfficerRoleForBookingType($bookingTypeId) : null;

        return ($roleEnum?->toPermissionEnum() ?? PermissionEnum::from($role . '_'))->keyForId($bookingTypeId);
    }

    private function caseName(array $case): string
    {
        return "type {$case['booking_type_id']} status {$case['status_id']} parked " . ($case['parked_status_id'] ?? '-') . ' as ' . implode('+', $case['roles']);
    }

    public function test_every_case_gives_the_agreed_station_and_buttons(): void
    {
        $workflow = app(Workflow::class);
        $cases = $this->cases();
        $wrong = [];

        foreach ($cases as $case) {
            $typeId = $case['booking_type_id'];
            $booking = (new Booking())->forceFill(['booking_type_id' => $typeId, 'status_id' => $case['status_id'], 'parked_status_id' => $case['parked_status_id']]);
            $permissions = array_map(fn (string $role): string => $this->permission($role, $typeId), $case['roles']);

            $actions = $workflow->availableActions($booking->positionStatus(), $permissions, $typeId, $booking->holdStatus(), $booking->statusBeforeCancellation());
            $offered = array_map(fn (array $action): int => $action['status']->value, $actions);
            $expected = [...$case['actions'], ...$case['website_only_actions']];
            $station = $workflow->stageOf($booking->positionStatus(), $typeId);
            sort($offered);
            sort($expected);

            if ($offered !== $expected || $station !== self::STATIONS[$case['station']]) {
                $wrong[] = $this->caseName($case) . ": {$station->value} [" . implode(',', $offered) . "], agreed {$case['station']} [" . implode(',', $expected) . ']';
            }
        }

        $this->assertGreaterThan(900, count($cases));
        $this->assertSame([], $wrong);
    }

    public function test_the_database_finds_every_booking_at_the_station_the_model_gives_it(): void
    {
        $owner = User::where('personal_number', self::PLAIN_USER)->firstOrFail();
        $states = [];

        foreach ($this->cases() as $case) {
            $states["{$case['booking_type_id']}|{$case['status_id']}|{$case['parked_status_id']}"] = array_intersect_key($case, array_flip(['booking_type_id', 'status_id', 'parked_status_id']));
        }

        $made = array_map(fn (array $state): int => Booking::query()->create($state + ['user_id' => $owner->id, 'unit_id' => UnitEnum::H->value])->id, array_values($states));
        $bookings = Booking::query()->whereIn('id', $made)->selectRaw('bookings.*, ' . Booking::positionSql() . ' AS position_id')->get();

        $this->assertCount(count($states), $bookings);

        foreach ($bookings as $booking) {
            $this->assertSame($booking->positionStatus()->value, (int) $booking->position_id, "type {$booking->booking_type_id} status {$booking->status_id} parked {$booking->parked_status_id}");
        }
    }
}
