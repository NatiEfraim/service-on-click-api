<?php

namespace App\Traits;

use App\Enums\BookingTypeEnum;
use App\Enums\FormFieldEnum;
use App\Enums\SystemReferenceEnum;
use App\Exceptions\DomainError;
use App\Models\Booking;
use App\Models\BookingValue;
use App\Models\FormField;
use Carbon\Carbon;

/**
 * The booking rules the mobile app checks when a booking is made - how far ahead it must be booked, and for a car
 * the service hours. A correction made here moves the very same date and time, so it has to obey them too; without
 * this, a call straight to the values endpoint could put a car booking on tomorrow morning at 03:00.
 *
 * The numbers are read from the very system_references rows the mobile app reads, so they can never drift apart:
 * only the comparison lives here. Barber service hours, the break and the overlap are checked separately, by
 * BookingValueService::moveBarberSlot(), which also moves the slot in the barber's schedule.
 */
trait EnforcesBookingRules
{
    /**
     * The date and time a correction must respect, and the references that say by when. A type that is absent (the
     * transportation booking, say, which has no advance-notice reference) is left alone.
     *
     * @return array<string, mixed>|null
     */
    protected function bookingRulesFor(int $bookingTypeId): ?array
    {
        return match (true) {
            // Car: 72 hours ahead, and both ends of the drive inside the service hours.
            $bookingTypeId === BookingTypeEnum::CAR_BOOKING->getBookingTypeId() => [
                'date' => FormFieldEnum::CAR_BOOKING_START_DATE,
                'time' => FormFieldEnum::CAR_BOOKING_START_TIME,
                'advance' => SystemReferenceEnum::CAR_RESTRICTIONS,
                'advance_message' => 'יש להזמין רכב לפחות %d שעות מראש',
                'service_hours' => SystemReferenceEnum::CAR_SERVICE_HOURS,
                'service_hours_fields' => [FormFieldEnum::CAR_BOOKING_START_TIME, FormFieldEnum::CAR_BOOKING_END_TIME],
            ],

            // Barber: 48 hours ahead. The hours themselves are moveBarberSlot's business.
            $bookingTypeId === BookingTypeEnum::BARBER_BOOKING->getBookingTypeId() => [
                'date' => FormFieldEnum::BARBER_DATE,
                'time' => FormFieldEnum::BARBER_TIME,
                'advance' => SystemReferenceEnum::BARBER_ADVANCE_TIME,
                'advance_message' => 'יש להזמין תור לפחות %d שעות מראש',
            ],

            // The two food bookings: 48 hours ahead of the supply.
            $bookingTypeId === BookingTypeEnum::OUT_UNIT_FOOD_BOOKING->getBookingTypeId() => [
                'date' => FormFieldEnum::OUT_UNIT_SUPPLY_DATE,
                'time' => FormFieldEnum::OUT_UNIT_SUPPLY_TIME,
                'advance' => SystemReferenceEnum::OUT_UNIT_FOOD_RESTRICTIONS,
                'advance_message' => 'יש להזמין מראש לפחות %d שעות',
            ],

            $bookingTypeId === BookingTypeEnum::IN_UNIT_FOOD_BOOKING->getBookingTypeId() => [
                'date' => FormFieldEnum::IN_UNIT_SUPPLY_DATE,
                'time' => FormFieldEnum::IN_UNIT_SUPPLY_TIME,
                'advance' => SystemReferenceEnum::IN_UNIT_FOOD_RESTRICTIONS,
                'advance_message' => 'יש להזמין מראש לפחות %d שעות',
            ],

            default => null,
        };
    }

    /**
     * @param array<int, array{field: FormField, row: ?BookingValue, before: mixed, after: string}> $edits
     */
    protected function assertObeysBookingRules(Booking $booking, array $edits): void
    {
        $rules = $this->bookingRulesFor((int) $booking->booking_type_id);

        if ($rules === null) {
            return;
        }

        $this->assertBookedFarEnoughAhead($booking, $edits, $rules);
        $this->assertInsideServiceHours($booking, $edits, $rules);
    }

    /** @param array<string, mixed> $rules */
    private function assertBookedFarEnoughAhead(Booking $booking, array $edits, array $rules): void
    {
        $hours = (int) ($this->bookingRuleValue($booking, $rules['advance'])['bookings_limit_time'] ?? 0);

        // Only a correction that moves the date or the time can break this rule: correcting anything else on a
        // booking whose date has meanwhile come close must stay possible.
        if ($hours <= 0 || !$this->corrects($edits, [$rules['date'], $rules['time']])) {
            return;
        }

        $startsAt = $this->momentOf(
            $this->valueAfterEdits($booking, $edits, $rules['date']),
            $this->valueAfterEdits($booking, $edits, $rules['time']),
        );

        if ($startsAt === null) {
            return;
        }

        // Counted to the moment the booking starts, not to the end of the day it falls on.
        if ($startsAt->lessThan(now()->addHours($hours))) {
            throw new DomainError(sprintf($rules['advance_message'], $hours), 422);
        }
    }

    /** @param array<string, mixed> $rules */
    private function assertInsideServiceHours(Booking $booking, array $edits, array $rules): void
    {
        if (!isset($rules['service_hours'])) {
            return;
        }

        $serviceHours = $this->bookingRuleValue($booking, $rules['service_hours']);
        $opens = $this->asHourAndMinute($serviceHours['start_time'] ?? null);
        $closes = $this->asHourAndMinute($serviceHours['end_time'] ?? null);

        if ($opens === null || $closes === null) {
            return;
        }

        foreach ($rules['service_hours_fields'] as $field) {
            if (!$this->corrects($edits, [$field])) {
                continue;
            }

            $time = $this->asHourAndMinute($this->valueAfterEdits($booking, $edits, $field));

            // Both ends are allowed, as they are when the booking is made in the app.
            if ($time === null || $time < $opens || $time > $closes) {
                throw new DomainError("שעת ההתחלה/הסיום חייבת להיות בין {$opens} ל-{$closes}", 422);
            }
        }
    }

    /** @return array<string, mixed> */
    private function bookingRuleValue(Booking $booking, SystemReferenceEnum $reference): array
    {
        return SystemReferenceEnum::getSystemReferenceValue(
            bookingTypeId: (int) $booking->booking_type_id,
            systemReferenceId: $reference->getSystemReferenceId(),
        );
    }

    /** @param array<int, FormFieldEnum> $fields */
    private function corrects(array $edits, array $fields): bool
    {
        $names = array_filter(array_map(fn (FormFieldEnum $field): ?string => $field->getFormFieldName(), $fields));

        foreach ($edits as $edit) {
            if (in_array($edit['field']->field_name, $names, true)) {
                return true;
            }
        }

        return false;
    }

    /** What the field will hold once the correction is saved: the corrected value, or else the one already stored. */
    private function valueAfterEdits(Booking $booking, array $edits, FormFieldEnum $field): ?string
    {
        $name = $field->getFormFieldName();

        foreach ($edits as $edit) {
            if ($edit['field']->field_name === $name) {
                return $edit['after'];
            }
        }

        // By name and not by a fixed id: the same field carries a different id in another unit's form.
        $fieldId = FormField::query()
            ->where('booking_type_id', $booking->booking_type_id)
            ->where('unit_id', $booking->unit_id)
            ->where('field_name', $name)
            ->value('id');

        if ($fieldId === null) {
            return null;
        }

        $stored = BookingValue::query()
            ->where('booking_id', $booking->id)
            ->where('form_field_id', $fieldId)
            ->whereNull('option_field_id')
            ->value('value');

        // An older row may still hold the value wrapped in a list of one.
        if (is_array($stored) && array_is_list($stored) && count($stored) === 1) {
            $stored = $stored[0];
        }

        return is_scalar($stored) ? (string) $stored : null;
    }

    /** The moment a booking starts, from its date and its time. */
    private function momentOf(?string $date, ?string $time): ?Carbon
    {
        if ($date === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return null;
        }

        // A booking with no time of its own is taken to start at the beginning of its day - the strictest reading.
        $time = $this->asHourAndMinute($time) ?? '00:00';

        return Carbon::createFromFormat('Y-m-d H:i', "{$date} {$time}", $this->bookingTimezone());
    }

    /**
     * The clock the date and the time were chosen on. The application itself runs in UTC (config('app.timezone')),
     * so reading them without this would put the booking two or three hours off and make the rule that much softer.
     * DueMoment does the same for the interview of a clearance grant.
     */
    private function bookingTimezone(): string
    {
        return (string) (config('app.export_report.timezone') ?: 'Asia/Jerusalem');
    }

    /** "11:00" from "11:00" or "11:00:00"; null if it is not a time at all. Comparable as a string, being zero padded. */
    private function asHourAndMinute(mixed $time): ?string
    {
        if (!is_string($time) || preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $time) !== 1) {
            return null;
        }

        return substr($time, 0, 5);
    }
}
