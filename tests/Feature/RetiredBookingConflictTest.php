<?php

namespace Tests\Feature;

use App\Enums\StatusBookingEnum;
use App\Models\Booking;
use App\Models\SyncConflict;
use App\Models\Unit;
use App\Models\User;
use App\Services\BookingStatusExportService;
use App\Services\ImportBookingService;
use App\Services\OpenBookingCancellationService;
use App\Services\RetiredBookingConflictService;
use App\Services\VaticanSyncService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * A booking canceled here (status 6) because its owner left, or moved to another unit, while the app still moved it: no "נדרשת הכרעה" -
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

    /** @return array<string, array{0: array<int, int>, 1: string, 2: string}> the units the owner moved to (none: they left), the comment on the booking, and why it stays canceled */
    public static function owners(): array
    {
        return [
            'who left' => [[], OpenBookingCancellationService::RETIRED_BOOKING_COMMENT, RetiredBookingConflictService::REASON],
            'who moved to another unit' => [[2], OpenBookingCancellationService::MOVED_BOOKING_COMMENT, RetiredBookingConflictService::MOVED_REASON],
            'who moved, and is back already' => [[2, 1], OpenBookingCancellationService::MOVED_BOOKING_COMMENT, RetiredBookingConflictService::MOVED_REASON],
        ];
    }

    private function ownerGoes(array $toUnits): void
    {
        $toUnits === [] ? $this->retireOwner() : $this->moveOwner($toUnits);
    }

    private function moveOwner(array $toUnits = [2]): void
    {
        $owner = User::where('personal_id', self::OWNER)->firstOrFail();

        foreach ($toUnits as $i => $unitId) {
            $owner->forceFill(['unit_id' => $unitId])->save();
            $this->assertSame($i === 0 ? [self::SERIAL] : [], app(OpenBookingCancellationService::class)->cancelOfWhoMoved($owner, Unit::find($unitId)));
        }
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

    #[DataProvider('owners')]
    public function test_the_app_moving_a_booking_canceled_with_its_owner_opens_no_conflict(array $toUnits, string $comment, string $reason): void
    {
        $this->importBooking();
        $this->ownerGoes($toUnits);
        $this->assertSame(StatusBookingEnum::CANCELED_BY_USER->value, (int) Booking::where('serial_number', self::SERIAL)->value('status_id'));

        // The app approved it before it heard of the cancel.
        $this->importChange(StatusBookingEnum::APPROVED->value);

        $booking = Booking::where('serial_number', self::SERIAL)->firstOrFail();
        $this->assertSame(0, SyncConflict::query()->where('state', SyncConflict::STATE_OPEN)->count(), 'no "נדרשת הכרעה"');
        $this->assertSame(StatusBookingEnum::CANCELED_BY_USER->value, (int) $booking->status_id, 'the cancel stands');
        $this->assertSame(StatusBookingEnum::APPROVED->value, (int) $booking->ext_status_id);
        $this->assertFalse($booking->is_status_exported, 'the cancel goes to the app again');
        $this->assertDatabaseHas('audit_log', ['action' => 'sync.conflict.auto_resolve', 'booking_serial' => self::SERIAL, 'reason' => $reason]);
        $this->assertDatabaseMissing('audit_log', ['action' => 'sync.conflict.detected', 'booking_serial' => self::SERIAL]);

        [$rows] = app(BookingStatusExportService::class)->waitingRows();
        $this->assertSame(StatusBookingEnum::CANCELED_BY_USER->value, $rows[self::SERIAL]['status_id']);
        $this->assertSame($comment, $rows[self::SERIAL]['comment']);
        $this->assertSame(self::OWNER, $rows[self::SERIAL]['personal_id']);

        // When the app shows the cancel, the booking is settled.
        $this->importChange(StatusBookingEnum::CANCELED_BY_USER->value);
        $booking->refresh();
        $this->assertSame('external', $booking->status_source);
        $this->assertSame(StatusBookingEnum::CANCELED_BY_USER->value, (int) $booking->ext_status_id);
    }

    #[DataProvider('owners')]
    public function test_a_conflict_already_open_for_such_a_booking_is_settled_before_the_status_file(array $toUnits, string $comment, string $reason): void
    {
        $booking = $this->importBooking();
        $this->ownerGoes($toUnits);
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
        $this->assertSame($reason, $conflict->resolution_reason);
        $this->assertSame(StatusBookingEnum::CANCELED_BY_USER->value, $rows[self::SERIAL]['status_id'], 'no longer held back from the status file');
        $this->assertSame($comment, $rows[self::SERIAL]['comment']);
    }

    /** The app cancels the booking of a person who moved by itself too: whatever was decided here meanwhile, both sides end canceled. */
    public function test_the_cancel_of_the_app_wins_over_a_decision_made_here_and_its_comment_is_saved_once(): void
    {
        $booking = $this->importBooking();
        $this->moveOwner();
        $this->assertSame(1, $booking->comments()->count());

        $this->putBookingFile([$this->changeRecord(self::SERIAL, StatusBookingEnum::CANCELED_BY_USER->value, time() + 120, comments: [
            ['personal_id' => self::OWNER, 'comment' => OpenBookingCancellationService::MOVED_BOOKING_COMMENT],
        ])], 'SrvOnClick_b2r_export_bookings_2026-10-30.json');
        app(ImportBookingService::class)->importFromBucket(sync: true);

        $this->assertSame([StatusBookingEnum::CANCELED_BY_USER->value, 'external'], [(int) $booking->fresh()->status_id, $booking->fresh()->status_source]);
        $this->assertSame([OpenBookingCancellationService::MOVED_BOOKING_COMMENT], $booking->comments()->pluck('comment')->all());

        // Approved here before anybody knew of the move; the app already canceled it.
        $other = $this->importBooking(self::SERIAL + 1);
        $other->forceFill(['status_id' => StatusBookingEnum::APPROVED->value, 'status_source' => 'internal', 'status_changed_at' => now(), 'is_status_exported' => false])->save();
        $this->putBookingFile([$this->changeRecord(self::SERIAL + 1, StatusBookingEnum::CANCELED_BY_USER->value, time() + 120)], 'SrvOnClick_b2r_export_bookings_2026-10-31.json');
        app(ImportBookingService::class)->importFromBucket(sync: true);

        $this->assertSame(StatusBookingEnum::CANCELED_BY_USER->value, (int) $other->fresh()->status_id);
        $this->assertSame(0, SyncConflict::query()->where('state', SyncConflict::STATE_OPEN)->count());
    }

    /** Also of a person of another unit: what comes from the app is saved here under חט"ל, whoever opened it. */
    #[TestWith([1])]
    #[TestWith([2])]
    public function test_a_conflict_of_an_active_person_still_waits_for_a_decision(int $unitId): void
    {
        $booking = $this->importBooking();
        User::where('personal_id', self::OWNER)->update(['unit_id' => $unitId]);
        $this->assertSame(1, (int) $booking->unit_id);
        $booking->forceFill(['status_id' => StatusBookingEnum::CANCELED_BY_USER->value, 'status_source' => 'internal', 'status_changed_at' => now()])->save();

        $this->importChange(StatusBookingEnum::APPROVED->value);

        $this->assertSame(1, SyncConflict::query()->where('state', SyncConflict::STATE_OPEN)->count());
        $this->assertSame(0, app(RetiredBookingConflictService::class)->settleOpen());
    }
}
