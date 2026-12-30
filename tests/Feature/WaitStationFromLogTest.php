<?php

namespace Tests\Feature;

use App\Enums\ActionTypeEnum;
use App\Models\Booking;
use App\Services\ImportApplicationLogService;
use App\Services\ImportBookingService;

/**
 * The bookings file tells only the status a booking has now. When the application moved it twice between two files - the control officer answered
 * (17) and then somebody put it on a wait (19, 8, 9, 10) - only the log tells at which station it waits.
 */
class WaitStationFromLogTest extends HatchTestCase
{
    private const SERIAL = 5401;
    private const URL = '/api/bookings-approver-management/bookings/5401';

    private function booking(): Booking
    {
        return Booking::where('serial_number', self::SERIAL)->firstOrFail();
    }

    private function bookingsFile(array $record): void
    {
        $this->putBookingFile([$record]);
        app(ImportBookingService::class)->importFromBucket(sync: true);
    }

    private function newBooking(int $bookingTypeId, int $statusId, int $minutesAgo): void
    {
        $this->bookingsFile($this->bookingRecord(self::SERIAL, $bookingTypeId, [], ['status_id' => $statusId, 'updated_at' => (string) now()->subMinutes($minutesAgo)->getTimestamp()]));
    }

    private function moved(int $statusId, int $minutesAgo): void
    {
        $this->bookingsFile($this->changeRecord(self::SERIAL, $statusId, now()->subMinutes($minutesAgo)->getTimestamp()));
    }

    /** @param array<int, array{0: int, 1: ActionTypeEnum, 2: int}> $moves status, action, minutes ago */
    private function logFile(array $moves): void
    {
        $this->putLogFile(array_map(fn (array $move): array => $this->logRecord(self::SERIAL, $move[1]->value, self::OWNER, now()->subMinutes($move[2])->getTimestamp(), $move[0]), $moves));
        app(ImportApplicationLogService::class)->importFromBucket(sync: true);
    }

    /** @return array{0: int, 1: ?int, 2: string} the status, where it waits, and the station the screens show */
    private function stands(): array
    {
        $this->app['auth']->forgetGuards();
        $booking = $this->booking();

        return [(int) $booking->status_id, $booking->parked_status_id, $this->actingAsPersonalNumber(self::ADMIN)->getJson(self::URL)->assertOk()->json('data.stage')];
    }

    public function test_a_booking_seen_for_the_first_time_on_a_wait_stands_where_the_log_says(): void
    {
        $this->newBooking(10, 19, 5);
        $this->assertSame([19, null, 'control_officer'], $this->stands(), 'the file alone says nothing of the officer\'s answer');

        $this->logFile([[1, ActionTypeEnum::STORE_BOOKING, 60], [17, ActionTypeEnum::CONTROL_OFFICER_PROCESSING_BOOKING, 30], [19, ActionTypeEnum::MOVE_TO_WAITING_EXTERNAL_PARTY, 5]]);

        $this->assertSame([19, 17, 'approver'], $this->stands());
        $this->assertTrue($this->booking()->is_status_exported, 'nothing to tell the application');

        // The same log again changes nothing.
        $version = $this->booking()->version;
        $this->logFile([[1, ActionTypeEnum::STORE_BOOKING, 60], [17, ActionTypeEnum::CONTROL_OFFICER_PROCESSING_BOOKING, 30], [19, ActionTypeEnum::MOVE_TO_WAITING_EXTERNAL_PARTY, 5]]);
        $this->assertSame([19, 17, 'approver'], $this->stands());
        $this->assertSame($version, $this->booking()->version);
    }

    public function test_the_order_of_the_two_files_does_not_matter(): void
    {
        $this->newBooking(8, 1, 60);
        $this->logFile([[1, ActionTypeEnum::STORE_BOOKING, 60], [18, ActionTypeEnum::CONTROL_OFFICER_PROCESSING_BOOKING, 30], [9, ActionTypeEnum::MOVE_TO_PENDING_BOOKING, 5]]);
        $this->assertSame([1, null, 'control_officer'], $this->stands(), 'the log alone moves nothing');

        $this->moved(9, 5);

        $this->assertSame([9, 18, 'approver'], $this->stands());
    }

    public function test_a_wait_put_on_by_the_officer_stays_with_the_officer(): void
    {
        $this->newBooking(10, 1, 60);
        $this->moved(19, 5);
        $this->logFile([[1, ActionTypeEnum::STORE_BOOKING, 60], [19, ActionTypeEnum::MOVE_TO_WAITING_EXTERNAL_PARTY, 5]]);

        $this->assertSame([19, 1, 'control_officer'], $this->stands());
    }

    public function test_the_log_never_takes_a_booking_back_and_never_past_the_final_answer(): void
    {
        $this->newBooking(10, 17, 60);
        $this->moved(19, 20);
        $this->assertSame([19, 17, 'approver'], $this->stands());

        // Only the opening is in the log; and an approval in it is no place to wait at.
        $this->logFile([[1, ActionTypeEnum::STORE_BOOKING, 60], [3, ActionTypeEnum::APPROVE_BOOKING, 10]]);

        $this->assertSame([19, 17, 'approver'], $this->stands());
    }
}
