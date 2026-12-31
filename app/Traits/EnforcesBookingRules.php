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

trait EnforcesBookingRules
{
    protected function bookingRulesFor(int $bookingTypeId): ?array
    {
        return match (true) {
            $bookingTypeId === BookingTypeEnum::CAR_BOOKING->getBookingTypeId() => [
                'date' => FormFieldEnum::CAR_BOOKING_START_DATE,
                'time' => FormFieldEnum::CAR_BOOKING_START_TIME,
                'advance' => SystemReferenceEnum::CAR_RESTRICTIONS,
                'advance_message' => 'יש להזמין רכב לפחות %s מראש',
                'service_hours' => SystemReferenceEnum::CAR_SERVICE_HOURS,
                'service_hours_fields' => [FormFieldEnum::CAR_BOOKING_START_TIME, FormFieldEnum::CAR_BOOKING_END_TIME],
            ],

            $bookingTypeId === BookingTypeEnum::BARBER_BOOKING->getBookingTypeId() => [
                'date' => FormFieldEnum::BARBER_DATE,
                'time' => FormFieldEnum::BARBER_TIME,
                'advance' => SystemReferenceEnum::BARBER_ADVANCE_TIME,
                'advance_message' => 'יש להזמין תור לפחות %s מראש',
            ],

            $bookingTypeId === BookingTypeEnum::OUT_UNIT_FOOD_BOOKING->getBookingTypeId() => [
                'date' => FormFieldEnum::OUT_UNIT_SUPPLY_DATE,
                'time' => FormFieldEnum::OUT_UNIT_SUPPLY_TIME,
                'advance' => SystemReferenceEnum::OUT_UNIT_FOOD_RESTRICTIONS,
                'advance_message' => 'יש להזמין מראש לפחות %s',
            ],

            $bookingTypeId === BookingTypeEnum::IN_UNIT_FOOD_BOOKING->getBookingTypeId() => [
                'date' => FormFieldEnum::IN_UNIT_SUPPLY_DATE,
                'time' => FormFieldEnum::IN_UNIT_SUPPLY_TIME,
                'advance' => SystemReferenceEnum::IN_UNIT_FOOD_RESTRICTIONS,
                'advance_message' => 'יש להזמין מראש לפחות %s',
            ],

            default => null,
        };
    }

    protected function assertObeysBookingRules(Booking $booking, array $edits): void
    {
        $rules = $this->bookingRulesFor((int) $booking->booking_type_id);

        if ($rules === null) {
            return;
        }

        $this->assertBookedFarEnoughAhead($booking, $edits, $rules);
        $this->assertInsideServiceHours($booking, $edits, $rules);
    }

    private function assertBookedFarEnoughAhead(Booking $booking, array $edits, array $rules): void
    {
        $days = SystemReferenceEnum::noticeDays($this->bookingRuleValue($booking, $rules['advance'])) ?? 0;

        if ($days <= 0 || !$this->corrects($edits, [$rules['date'], $rules['time']])) {
            return;
        }

        $startsAt = $this->momentOf(
            $this->valueAfterEdits($booking, $edits, $rules['date']),
            $this->valueAfterEdits($booking, $edits, $rules['time']),
        );

        if ($startsAt === null) {
            return;
        }

        if ($startsAt->lessThan(now()->addHours($days * 24))) {
            throw new DomainError(sprintf($rules['advance_message'], SystemReferenceEnum::noticeText($days)), 422);
        }
    }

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

            if ($time === null || $time < $opens || $time > $closes) {
                throw new DomainError("שעת ההתחלה/הסיום חייבת להיות בין {$opens} ל-{$closes}", 422);
            }
        }
    }

    private function bookingRuleValue(Booking $booking, SystemReferenceEnum $reference): array
    {
        return SystemReferenceEnum::getSystemReferenceValue(
            bookingTypeId: (int) $booking->booking_type_id,
            systemReferenceId: $reference->getSystemReferenceId(),
        );
    }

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

    private function valueAfterEdits(Booking $booking, array $edits, FormFieldEnum $field): ?string
    {
        $name = $field->getFormFieldName();

        foreach ($edits as $edit) {
            if ($edit['field']->field_name === $name) {
                return $edit['after'];
            }
        }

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

        if (is_array($stored) && array_is_list($stored) && count($stored) === 1) {
            $stored = $stored[0];
        }

        return is_scalar($stored) ? (string) $stored : null;
    }

    private function momentOf(?string $date, ?string $time): ?Carbon
    {
        if ($date === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return null;
        }

        $time = $this->asHourAndMinute($time) ?? '00:00';

        return Carbon::createFromFormat('Y-m-d H:i', "{$date} {$time}", $this->bookingTimezone());
    }

    private function bookingTimezone(): string
    {
        return (string) (config('app.export_report.timezone') ?: 'Asia/Jerusalem');
    }

    private function asHourAndMinute(mixed $time): ?string
    {
        if (!is_string($time) || preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $time) !== 1) {
            return null;
        }

        return substr($time, 0, 5);
    }
}
