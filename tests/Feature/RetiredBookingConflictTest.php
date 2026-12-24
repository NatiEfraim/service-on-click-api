<?php

namespace Tests\Feature;

use App\Enums\StatusBookingEnum;
use App\Models\Booking;
use App\Models\SyncConflict;
use App\Models\Unit;
use App\Models\User;
use App\Services\BookingStatusExportService;
use App\Services\ImportBookingService;
use App\Services\RetiredBookingConflictService;
use App\Services\VaticanSyncService;

/**
 * A booking the Vatican sync canceled (status 6) because its owner left, while the app still moved it: no "נדרשת הכרעה" -
 * the cancel stands, like every booking of that person, and goes to the app again.
 */
class RetiredBookingConflictTest extends ImportJsonTestCase
{
    private const SERIAL = 6101;

    private function importBooking(int $serial = self::SERIAL): Booking
    {
        $this->putBookingFile([$this->foodBooking($serial)]);
        app(ImportBookingService::class)->importFromBucket(sync: true);

        return Booking::where('serial_number', $serial)->firstOrFail();
    }

    private function retireOwner(): User
    {
        $owner = User::where('personal_id', self::OWNER)->firstOrFail();
        $counts = ['deleted' => 0, 'canceled_bookings' => 0, 'skipped' => 0];
        app(VaticanSyncService::class)->retireSlice([(int) $owner->id], $counts, Unit::find(1));
        $this->assertSame(1, $counts['deleted']);

        return $owner->fresh();
    }

    private function importChange(int $statusId): void
    {
        $this->putBookingFile([$this->changeRecord(self::SERIAL, $statusId, time() + 120)], 'SrvOnClick_b2r_export_bookings_2026-10-30.json');
        app(ImportBookingService::class)->importFromBucket(sync: true);
    }

    public function test_the_app_moving_a_booking_of_a_person_who_left_opens_no_conflict(): void
    {
        $this->importBooking();
        $this->retireOwner();
        $this->assertSame(StatusBookingEnum::CANCELED_BY_USER->value, (int) Booking::where('serial_number', self::SERIAL)->value('status_id'));

        // The app approved it before it heard of the cancel.
        $this->importChange(StatusBookingEnum::APPROVED->value);

        $booking = Booking::where('serial_number', self::SERIAL)->firstOrFail();
        $this->assertSame(0, SyncConflict::query()->where('state', SyncConflict::STATE_OPEN)->count(), 'no "נדרשת הכרעה"');
        $this->assertSame(StatusBookingEnum::CANCELED_BY_USER->value, (int) $booking->status_id, 'the cancel stands');
        $this->assertSame(StatusBookingEnum::APPROVED->value, (int) $booking->ext_status_id);
        $this->assertFalse($booking->is_status_exported, 'the cancel goes to the app again');
        $this->assertDatabaseHas('audit_log', ['action' => 'sync.conflict.auto_resolve', 'booking_serial' => self::SERIAL]);
        $this->assertDatabaseMissing('audit_log', ['action' => 'sync.conflict.detected', 'booking_serial' => self::SERIAL]);

        [$rows] = app(BookingStatusExportService::class)->waitingRows();
        $this->assertSame(StatusBookingEnum::CANCELED_BY_USER->value, $rows[self::SERIAL]['status_id']);
        $this->assertSame(VaticanSyncService::RETIRED_BOOKING_COMMENT, $rows[self::SERIAL]['comment']);
        $this->assertSame(self::OWNER, $rows[self::SERIAL]['personal_id']);

        // When the app shows the cancel, the booking is settled.
        $this->importChange(StatusBookingEnum::CANCELED_BY_USER->value);
        $booking->refresh();
        $this->assertSame('external', $booking->status_source);
        $this->assertSame(StatusBookingEnum::CANCELED_BY_USER->value, (int) $booking->ext_status_id);
    }

    public function test_a_conflict_already_open_for_a_person_who_left_is_settled_before_the_status_file(): void
    {
        $booking = $this->importBooking();
        $this->retireOwner();
        $booking->refresh();
        $conflict = SyncConflict::query()->create([
            'booking_id' => $booking->id,
            'state' => SyncConflict::STATE_OPEN,
            'base_status_id' => 1,
            'internal_status_id' => StatusBookingEnum::CANCELED_BY_USER->value,
            'external_status_id' => StatusBookingEnum::APPROVED->value,
            'external_changed_at' => now(),
        ]);
        Booking::query()->whereKey($booking->id)->update(['ext_status_id' => StatusBookingEnum::APPROVED->value]);

        [$rows] = app(BookingStatusExportService::class)->waitingRows();

        $conflict->refresh();
        $this->assertSame(SyncConflict::STATE_RESOLVED, $conflict->state);
        $this->assertSame(SyncConflict::KEEP_INTERNAL, $conflict->resolution);
        $this->assertSame(RetiredBookingConflictService::REASON, $conflict->resolution_reason);
        $this->assertSame(StatusBookingEnum::CANCELED_BY_USER->value, $rows[self::SERIAL]['status_id'], 'no longer held back from the status file');
        $this->assertSame(VaticanSyncService::RETIRED_BOOKING_COMMENT, $rows[self::SERIAL]['comment']);
    }

    public function test_a_conflict_of_an_active_person_still_waits_for_a_decision(): void
    {
        $booking = $this->importBooking();
        $booking->forceFill(['status_id' => StatusBookingEnum::CANCELED_BY_USER->value, 'status_source' => 'internal', 'status_changed_at' => now()])->save();

        $this->importChange(StatusBookingEnum::APPROVED->value);

        $this->assertSame(1, SyncConflict::query()->where('state', SyncConflict::STATE_OPEN)->count());
        $this->assertSame(0, app(RetiredBookingConflictService::class)->settleOpen());
    }
}
