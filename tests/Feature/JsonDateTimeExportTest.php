<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\User;
use App\Services\BookingStatusExportService;
use App\Services\ImportBookingService;
use App\Services\UsersExportService;
use App\Support\JsonTimestamp;

/**
 * EXPORT_JSON_DATE_TIME (2026-12-14): the users and booking_status files write created_at / updated_at as
 * "Y-m-d H:i:s" Israel time instead of unix seconds. Off - the default - writes them exactly as before.
 */
class JsonDateTimeExportTest extends HatchTestCase
{
    private const UNIX = '/^[0-9]{10}$/';

    /** @return array<int, array<string, mixed>> the rows of the users file, with the switch as given */
    private function userRows(bool $dateTime): array
    {
        config(['app.export_json.date_time' => $dateTime]);

        return app(UsersExportService::class)->payload();
    }

    public function test_the_users_file_writes_unix_seconds_while_the_switch_is_off_and_israel_time_while_on(): void
    {
        $person = User::where('personal_id', '123456789')->firstOrFail();
        User::query()->whereKey($person->id)->toBase()->update(['created_at' => '2026-10-29 07:06:11', 'updated_at' => '2026-07-01 09:00:00']);

        $off = $this->userRows(false);
        $on = $this->userRows(true);

        $this->assertNotEmpty($off);
        $this->assertSame(array_column($off, 'personal_id'), array_column($on, 'personal_id'), 'the same people, in the same order');

        foreach ($off as $index => $row) {
            foreach (['created_at', 'updated_at'] as $key) {
                $this->assertMatchesRegularExpression(self::UNIX, $row[$key], 'off: unix seconds, as before');
                $this->assertMatchesRegularExpression(JsonTimestamp::DATE_TIME_PATTERN, $on[$index][$key], 'on: a date and time');
                $this->assertTrue(JsonTimestamp::parse($row[$key])->equalTo(JsonTimestamp::parse($on[$index][$key])), "{$row['personal_id']} {$key}: the same moment either way");
            }
        }

        $row = collect($on)->firstWhere('personal_id', '123456789');
        $this->assertSame('2026-10-29 09:06:11', $row['created_at'], 'Israel winter time, UTC+2');
        $this->assertSame('2026-07-01 12:00:00', $row['updated_at'], 'Israel summer time, UTC+3');
        $this->assertSame('1793257571', collect($off)->firstWhere('personal_id', '123456789')['created_at']);
    }

    public function test_the_booking_status_file_writes_the_time_of_the_decision_the_way_the_switch_says(): void
    {
        $this->putBookingFile([$this->foodBooking(5001)]);
        app(ImportBookingService::class)->importFromBucket(sync: true);

        $booking = Booking::where('serial_number', 5001)->firstOrFail();
        Booking::query()->whereKey($booking->id)->toBase()->update(['status_changed_at' => '2026-10-29 07:06:11']);
        $bookings = Booking::query()->whereKey($booking->id)->get();

        config(['app.export_json.date_time' => false]);
        $off = app(BookingStatusExportService::class)->statusRows($bookings)[(int) $booking->serial_number];

        config(['app.export_json.date_time' => true]);
        $on = app(BookingStatusExportService::class)->statusRows($bookings)[(int) $booking->serial_number];

        $this->assertSame('1793257571', $off['updated_at'], 'off: unix seconds, as before');
        $this->assertSame('2026-10-29 09:06:11', $on['updated_at'], 'on: Israel time');
        $this->assertSame(array_keys($off), array_keys($on), 'nothing else of the row changes');
    }
}
