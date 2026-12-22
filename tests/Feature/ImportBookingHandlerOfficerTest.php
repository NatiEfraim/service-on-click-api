<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingValue;
use App\Models\Department;
use App\Services\BookingValueFormatterService;
use App\Services\ImportBookingService;

/**
 * "בחירת רמ"ד תו"ב" (form fields 106 out-unit food, 107 transportation) since the mobile change of 2026-12-10: the
 * requester picks a רמ"ד תו"ב - a person - and the bookings file sends the option of that person's department with the
 * person in its display_name, e.g. {"option_id": 357, "display_name": "לירז עזרא"} where 357 is "משקים ומטה".
 * The option keeps the department here; the names are kept as the option's value, so the booking reads
 * "משקים ומטה: לירז עזרא" - who the app says treats it, and the department it was routed to.
 */
class ImportBookingHandlerOfficerTest extends ImportJsonTestCase
{
    private function import(): void
    {
        app(ImportBookingService::class)->importFromBucket(sync: true);
    }

    /** The select's node as the mobile app writes it: the department's option, the officers as its display name. */
    private function handlerNode(int $fieldId, int $optionId, string $displayName): array
    {
        return $this->node($fieldId, null, 5, null, array_merge($this->option($optionId, $fieldId), ['display_name' => $displayName]));
    }

    /** A transportation booking (8) whose רמ"ד תו"ב is of תקיפה ואש (3): option 359 of field 107. */
    private function transportationBooking(int $serialNumber, string $displayName): array
    {
        return $this->bookingRecord($serialNumber, 8, [$this->handlerNode(107, 359, $displayName)], ['department_id' => 3]);
    }

    /** The booking_values rows of a booking as [form field, option, value]. */
    private function valueRows(int $serialNumber): array
    {
        return BookingValue::where('booking_id', Booking::where('serial_number', $serialNumber)->value('id'))
            ->orderBy('form_field_id')->orderBy('option_field_id')
            ->get()
            ->map(fn (BookingValue $value): array => [(int) $value->form_field_id, $value->option_field_id === null ? null : (int) $value->option_field_id, $value->value])
            ->all();
    }

    /** The field's chosen option as the booking page receives it (one option comes as an object, several as a list). */
    private function shownOption(int $serialNumber, int $formFieldId): array
    {
        $booking = Booking::where('serial_number', $serialNumber)->firstOrFail();
        $options = collect(app(BookingValueFormatterService::class)->format($booking))->firstWhere('form_field_id', $formFieldId)['option_fields'];

        return array_is_list($options) ? $options[0] : $options;
    }

    public function test_the_chosen_officer_is_kept_on_the_department_option(): void
    {
        $this->putBookingFile([$this->transportationBooking(1301, 'מיה ונונו')]);
        $this->import();

        $this->assertSame([[107, 359, 'מיה ונונו']], $this->valueRows(1301));
        $this->assertSame(3, (int) Booking::where('serial_number', 1301)->value('department_id'), 'the option still decides the department');
    }

    public function test_the_booking_page_shows_the_department_and_the_officer(): void
    {
        $this->putBookingFile([$this->transportationBooking(1302, 'מיה ונונו')]);
        $this->import();

        $option = $this->shownOption(1302, 107);

        // The web page writes an option as "display_name: value" (service-on-click-app src/lib/booking-values.js).
        $this->assertSame(359, $option['option_id']);
        $this->assertSame('תקיפה ואש', $option['display_name']);
        $this->assertSame('מיה ונונו', $option['value']);
    }

    public function test_the_booking_page_shows_a_renamed_department_by_its_new_name(): void
    {
        Department::whereKey(3)->firstOrFail()->update(['name' => 'אש ותמרון']);

        $this->putBookingFile([$this->transportationBooking(1306, 'מיה ונונו'), $this->transportationBooking(1307, 'תקיפה ואש')]);
        $this->import();

        $this->assertSame(['אש ותמרון', 'מיה ונונו'], [$this->shownOption(1306, 107)['display_name'], $this->shownOption(1306, 107)['value']]);

        // The app's own option keeps its name, so a booking that named only the department still keeps no value.
        $this->assertArrayNotHasKey('value', $this->shownOption(1307, 107));
    }

    public function test_several_officers_are_kept_as_the_app_joined_them(): void
    {
        $this->putBookingFile([$this->bookingRecord(1303, 10, [$this->handlerNode(106, 355, 'אופיר אזולאי, רוני יעקובי')], ['department_id' => 6])]);
        $this->import();

        $this->assertSame([[106, 355, 'אופיר אזולאי, רוני יעקובי']], $this->valueRows(1303));
    }

    public function test_an_older_booking_that_named_only_the_department_keeps_no_value(): void
    {
        // Before the app kept the officers it sent the option's own name.
        $this->putBookingFile([$this->transportationBooking(1304, 'תקיפה ואש')]);
        $this->import();

        $this->assertSame([[107, 359, null]], $this->valueRows(1304));
        $this->assertArrayNotHasKey('value', $this->shownOption(1304, 107));
    }

    public function test_a_booking_imported_before_this_change_gets_its_officer_when_it_is_sent_again(): void
    {
        $this->putBookingFile([$this->transportationBooking(1305, 'מיה ונונו')]);
        $this->import();
        BookingValue::where('form_field_id', 107)->update(['value' => null]);

        $this->putBookingFile([$this->transportationBooking(1305, 'מיה ונונו')], 'SrvOnClick_b2r_export_bookings_2026-10-29_10-00-00.json');
        $this->import();

        $this->assertSame([[107, 359, 'מיה ונונו']], $this->valueRows(1305));
        $this->assertSame(1, Booking::where('serial_number', 1305)->count());
    }

    public function test_any_other_select_keeps_only_its_own_value(): void
    {
        // Field 7 of in-unit food: the fixture's display_name ("option 3") is not the option's name, and is not kept.
        $this->putBookingFile([$this->foodBooking(1306)]);
        $this->import();

        $this->assertContains([7, 3, null], $this->valueRows(1306));
    }
}
