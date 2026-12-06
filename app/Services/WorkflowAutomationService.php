<?php

namespace App\Services;

use App\Domain\Clearance\ClearanceLevel;
use App\Domain\Clearance\ClearanceRegistry;
use App\Domain\Workflow\Routes\ClearanceGrantFields;
use App\Domain\Workflow\Transition;
use App\Domain\Workflow\Workflow;
use App\Enums\ActionTypeEnum;
use App\Enums\StatusBookingEnum;
use App\Models\Booking;
use App\Models\BookingValue;
use App\Models\FormField;
use App\Models\OptionField;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WorkflowAutomationService
{
    public function __construct(
        private readonly Workflow $workflow,
        private readonly BookingStatusRecorder $recorder,
        private readonly AuditService $audit,
        private readonly ClearanceRegistry $registry,
    ) {
    }

    public function advanceDue(): array
    {
        $moved = 0;
        $checked = 0;

        foreach ($this->workflow->routeTypeIds() as $bookingTypeId) {
            foreach ($this->workflow->routeFor($bookingTypeId)->transitions() as $transition) {
                if ($transition->auto !== Transition::AUTO_DUE) {
                    continue;
                }

                $ids = Booking::query()
                    ->where('booking_type_id', $bookingTypeId)
                    ->where('status_id', $transition->from)
                    ->whereNotNull('stage_due_at')
                    ->where('stage_due_at', '<=', now())
                    ->orderBy('id')
                    ->pluck('id');

                foreach ($ids as $id) {
                    $checked++;

                    if ($this->move((int) $id, $transition, fn (Booking $booking): bool => $booking->stage_due_at !== null && $booking->stage_due_at->lte(now()), 'מועד התחקיר חלף')) {
                        $moved++;
                    }
                }
            }
        }

        return ['moved' => $moved, 'checked' => $checked];
    }

    public function advanceAutomated(): array
    {
        $moved = 0;
        $checked = 0;
        $classes = (array) config('workflow.ict.automation', []);

        foreach ($classes as $bookingTypeId => $class) {
            $route = $this->workflow->routeFor((int) $bookingTypeId);

            if ($route === null || !is_a($class, \App\Domain\Workflow\Automation\IctAutomation::class, true)) {
                continue;
            }

            $automation = app($class);

            foreach ($route->transitions() as $transition) {
                if ($transition->auto !== Transition::AUTO_AUTOMATION) {
                    continue;
                }

                $ids = Booking::query()
                    ->where('booking_type_id', (int) $bookingTypeId)
                    ->where('status_id', $transition->from)
                    ->orderBy('id')
                    ->pluck('id');

                foreach ($ids as $id) {
                    $checked++;
                    $booking = Booking::query()->find($id);

                    if ($booking !== null && $automation->run($booking)
                        && $this->move((int) $id, $transition, fn (Booking $fresh): bool => (int) $fresh->status_id === $transition->from, 'טופל אוטומטית')) {
                        $moved++;
                    }
                }
            }
        }

        return ['moved' => $moved, 'checked' => $checked];
    }

    public function closeGranted(): array
    {
        if (!config('workflow.clearance.auto_close', false)) {
            return ['moved' => 0, 'checked' => 0, 'skipped' => 'auto_close_off'];
        }

        $moved = 0;
        $checked = 0;

        foreach ($this->workflow->routeTypeIds() as $bookingTypeId) {
            foreach ($this->workflow->routeFor($bookingTypeId)->transitions() as $transition) {
                if ($transition->auto !== Transition::AUTO_REGISTRY) {
                    continue;
                }

                $bookings = Booking::query()
                    ->where('booking_type_id', $bookingTypeId)
                    ->where('status_id', $transition->from)
                    ->orderBy('id')
                    ->get(['id', 'unit_id', 'booking_type_id', 'status_id']);

                foreach ($bookings as $booking) {
                    $checked++;
                    ['personal_number' => $personalNumber, 'requested_code' => $requestedCode] = $this->candidate($booking);

                    if ($personalNumber === null || $requestedCode === null) {
                        continue;
                    }

                    try {
                        $granted = $this->registry->levelCodeFor($personalNumber);
                    } catch (\Throwable $e) {
                        Log::warning('WorkflowAutomationService: the clearance registry could not be reached: ' . $e->getMessage());

                        return ['moved' => $moved, 'checked' => $checked, 'skipped' => 'registry_unavailable'];
                    }

                    if (!ClearanceLevel::satisfies($granted, $requestedCode)) {
                        continue;
                    }

                    if ($this->move((int) $booking->id, $transition, fn (): bool => true, 'הסיווג נקלט בוותיקן')) {
                        $moved++;
                    }
                }
            }
        }

        return ['moved' => $moved, 'checked' => $checked];
    }

    /**
     * The candidate the registry is asked about. Keyed by the PERSONAL NUMBER (מ.א) - that is what the registry is
     * indexed by, not the ID number.
     *
     * @return array{personal_number: ?string, requested_code: ?string}
     */
    private function candidate(Booking $booking): array
    {
        $fields = FormField::query()
            ->where('booking_type_id', $booking->booking_type_id)
            ->where('unit_id', $booking->unit_id)
            ->whereIn('field_name', [ClearanceGrantFields::PERSONAL_NUMBER, ClearanceGrantFields::REQUESTED_LEVEL])
            ->get()
            ->keyBy('field_name');

        $rows = BookingValue::query()
            ->where('booking_id', $booking->id)
            ->whereIn('form_field_id', $fields->pluck('id')->all())
            ->get()
            ->keyBy('form_field_id');

        $personalNumber = null;
        $requestedCode = null;

        if (($field = $fields->get(ClearanceGrantFields::PERSONAL_NUMBER)) !== null && ($row = $rows->get($field->id)) !== null) {
            $value = $row->value;
            $value = is_array($value) && array_is_list($value) && count($value) === 1 ? $value[0] : $value;
            $personalNumber = is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
        }

        if (($field = $fields->get(ClearanceGrantFields::REQUESTED_LEVEL)) !== null && ($row = $rows->get($field->id)) !== null && $row->option_field_id !== null) {
            $requestedCode = OptionField::query()->whereKey($row->option_field_id)->value('code');
        }

        return ['personal_number' => $personalNumber, 'requested_code' => $requestedCode === null ? null : (string) $requestedCode];
    }

    private function move(int $bookingId, Transition $transition, callable $stillApplies, string $reason): bool
    {
        return (bool) DB::transaction(function () use ($bookingId, $transition, $stillApplies, $reason): bool {
            $booking = Booking::query()->whereKey($bookingId)->lockForUpdate()->first();

            if ($booking === null || (int) $booking->status_id !== $transition->from || !$stillApplies($booking)) {
                return false;
            }

            $before = ['status_id' => (int) $booking->status_id, 'version' => (int) $booking->version];
            $target = StatusBookingEnum::from($transition->to);

            $correlationId = $this->recorder->apply($booking, $target, null, 'system', null, ActionTypeEnum::ADVANCE_STAGE, ['stage_due_at' => null]);

            $this->audit->record([
                'action' => 'booking.status_change',
                'entity_type' => 'booking',
                'entity_id' => $booking->serial_number,
                'booking_serial' => $booking->serial_number,
                'unit_id' => $booking->unit_id,
                'booking_type_id' => $booking->booking_type_id,
                'before' => $before,
                'after' => ['status_id' => $target->value, 'version' => (int) $booking->version],
                'reason' => $reason,
                'correlation_id' => $correlationId,
                'source' => 'system',
            ], null);

            return true;
        });
    }
}
