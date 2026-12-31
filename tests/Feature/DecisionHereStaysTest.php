<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\SyncConflict;
use App\Services\BookingStatusExportService;
use App\Services\ImportBookingService;
use App\Services\RetiredBookingConflictService;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The final answer is given on the website alone, and in the application the people only promote a request (his request of 2026-12-31). So a promotion
 * that comes from there after the decision was made here opens no "נדרשת הכרעה": the decision stays and goes to the application again, with a newer time.
 */
class DecisionHereStaysTest extends ImportJsonTestCase
{
    private const SERIAL = 6201;

    private function booking(int $typeId = 11): Booking
    {
        $this->putBookingFile([$typeId === 11 ? $this->foodBooking(self::SERIAL) : $this->bookingRecord(self::SERIAL, $typeId, [])]);
        app(ImportBookingService::class)->importFromBucket(sync: true);

        return Booking::where('serial_number', self::SERIAL)->sole();
    }

    private function decide(int $statusId): void
    {
        $this->actingAsPersonalNumber(self::APPROVER)->postJson('/api/bookings-approver-management/bookings/' . self::SERIAL . '/status', [
            'status_id' => $statusId,
            'version' => (int) Booking::where('serial_number', self::SERIAL)->value('version'),
        ] + ($statusId === 3 ? [] : ['comment' => 'אין אפשרות']))->assertOk();
    }

    private function applicationMovesTo(int $statusId, int $at, string $file = 'SrvOnClick_b2r_export_bookings_2026-10-30.json'): void
    {
        $this->putBookingFile([$this->changeRecord(self::SERIAL, $statusId, $at)], $file);
        app(ImportBookingService::class)->importFromBucket(sync: true);
    }

    private function openConflicts(): int
    {
        return SyncConflict::query()->where('state', SyncConflict::STATE_OPEN)->count();
    }

    /** @return array<string, array{0: int, 1: int, 2: int}> booking type, the decision here, the step there */
    public static function promotions(): array
    {
        return [
            'approved here, promoted there' => [11, 3, 15],
            'rejected here, not recommended there' => [1, 4, 16],
            'approved here, answered by the officer there' => [8, 3, 17],
            'rejected here, waiting for an outside party there' => [10, 4, 19],
        ];
    }

    #[DataProvider('promotions')]
    public function test_a_later_promotion_leaves_the_decision_and_sends_it_again(int $typeId, int $decision, int $step): void
    {
        $this->booking($typeId);
        $this->decide($decision);
        $at = time() + 60;

        $this->travel(5)->minutes();
        $this->applicationMovesTo($step, $at);

        $booking = Booking::where('serial_number', self::SERIAL)->sole();
        $this->assertSame([$decision, $step, 'internal', false], [(int) $booking->status_id, (int) $booking->ext_status_id, $booking->status_source, $booking->is_status_exported]);
        $this->assertSame(0, $this->openConflicts(), 'no "נדרשת הכרעה"');
        $this->assertSame([RetiredBookingConflictService::DECIDED_HERE_REASON], AuditLog::query()->where('action', 'sync.conflict.auto_resolve')->where('booking_serial', self::SERIAL)->pluck('reason')->all());

        [$rows] = app(BookingStatusExportService::class)->waitingRows();
        $this->assertSame($decision, $rows[self::SERIAL]['status_id']);
        $this->assertGreaterThan($at, (int) $rows[self::SERIAL]['updated_at'], 'newer than the promotion, so the application takes it');

        // The application shows the decision: both sides agree.
        $this->travel(1)->minutes();
        $this->applicationMovesTo($decision, time(), 'SrvOnClick_b2r_export_bookings_2026-10-31.json');
        $this->assertSame([$decision, 'external'], [(int) $booking->fresh()->status_id, $booking->fresh()->status_source]);
    }

    public function test_a_promotion_from_before_the_decision_changes_nothing(): void
    {
        $this->booking();
        $this->travel(10)->minutes();
        $this->decide(3);
        $before = Booking::where('serial_number', self::SERIAL)->sole()->getAttributes();

        $this->applicationMovesTo(15, now()->subMinutes(5)->getTimestamp());

        $this->assertSame($before, Booking::where('serial_number', self::SERIAL)->sole()->getAttributes());
        $this->assertSame([0, 0], [$this->openConflicts(), AuditLog::query()->where('action', 'like', 'sync.conflict%')->count()]);
    }

    public function test_a_promotion_before_any_decision_moves_the_request_and_the_decision_is_made_here(): void
    {
        $this->booking();
        $this->applicationMovesTo(15, time() + 60);
        $this->assertSame([15, 'external'], [(int) Booking::where('serial_number', self::SERIAL)->value('status_id'), Booking::where('serial_number', self::SERIAL)->value('status_source')]);

        $this->travel(2)->minutes();
        $this->decide(3);

        [$rows] = app(BookingStatusExportService::class)->waitingRows();
        $this->assertSame(3, $rows[self::SERIAL]['status_id']);
        $this->assertSame(0, $this->openConflicts());
    }

    /** A decision of the application can still come from a phone that was not updated: two decisions are for a person to choose between. */
    public function test_two_decisions_still_ask_a_person(): void
    {
        $this->booking();
        $this->decide(3);
        $this->applicationMovesTo(4, time() + 60);

        $this->assertSame(1, $this->openConflicts());
        $this->assertSame(3, (int) Booking::where('serial_number', self::SERIAL)->value('status_id'));
    }

    public function test_a_step_here_and_another_step_there_still_ask_a_person(): void
    {
        $this->booking();
        $this->decide(19);
        $this->applicationMovesTo(15, time() + 60);

        $this->assertSame(1, $this->openConflicts());
    }
}
