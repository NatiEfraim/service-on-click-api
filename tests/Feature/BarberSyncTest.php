<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\BarberBooking;
use App\Models\Booking;
use App\Models\SyncConflict;
use App\Models\User;
use App\Services\BookingStatusExportService;
use App\Services\ImportBookingService;
use App\Services\RetiredBookingConflictService;
use App\Support\JsonTimestamp;

/**
 * An appointment that both systems decide about before they hear of each other: canceled on either side, it is canceled on both,
 * whoever approved it and when; canceled on both sides, the application's status stays. The application has the same rule.
 */
class BarberSyncTest extends HatchTestCase
{
    private const SERIAL = 5201;
    private const STATUS_URL = '/api/bookings-approver-management/bookings/5201/status';
    private const BARBER = '1000030';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPerson(self::BARBER, RoleEnum::BARBER, ['personal_id' => '423456789']);
        User::where('personal_number', self::VICE_APPROVER)->update(['personal_id' => '323456789']);
    }

    private function minutesAgo(int $minutes): int
    {
        return now()->subMinutes($minutes)->getTimestamp();
    }

    private function booking(): Booking
    {
        return Booking::where('serial_number', self::SERIAL)->firstOrFail();
    }

    private function read(array $record): Booking
    {
        $this->putBookingFile([$record]);
        app(ImportBookingService::class)->importFromBucket(sync: true);

        return $this->booking();
    }

    /** An appointment that both systems know in this status since an hour ago. */
    private function knownAt(int $statusId): void
    {
        Booking::query()->where('serial_number', self::SERIAL)->delete();
        $day = now()->addDays(10)->next('Monday')->toDateString();
        $this->read($this->barberBooking(self::SERIAL, $day, '10:00', ['status_id' => $statusId, 'updated_at' => (string) $this->minutesAgo(60)]));
    }

    private function decideHere(int $statusId): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAsPersonalNumber(in_array($statusId, [11, 12], true) ? self::BARBER : self::VICE_APPROVER)
            ->postJson(self::STATUS_URL, ['status_id' => $statusId, 'version' => $this->booking()->version, 'comment' => 'הוחלט באתר'])
            ->assertOk();
    }

    /** The booking's row in the status file, null when nothing waits to be sent. */
    private function rowToSend(): ?array
    {
        return app(BookingStatusExportService::class)->waitingRows()[0][self::SERIAL] ?? null;
    }

    private function slotIsFree(): bool
    {
        return (bool) BarberBooking::where('booking_id', $this->booking()->id)->value('is_deleted');
    }

    public function test_a_cancellation_in_the_application_wins_over_an_approval_made_here(): void
    {
        foreach ([6, 7, 12, 13] as $closing) {
            foreach ([90, 1] as $minutesAgo) {
                $this->knownAt(1);
                $this->decideHere(11);
                $this->booking()->forceFill(['status_changed_at' => now()->subMinutes(45)])->save();

                // Canceled before the approval, or after it: the time does not count.
                $booking = $this->read($this->changeRecord(self::SERIAL, $closing, $this->minutesAgo($minutesAgo)));

                $case = "{$closing}, {$minutesAgo} minutes ago";
                $this->assertSame([$closing, $closing, 'external'], [(int) $booking->status_id, (int) $booking->ext_status_id, $booking->status_source], $case);
                $this->assertTrue($this->slotIsFree(), $case);
                $this->assertNull($this->rowToSend(), "{$case}: the approval is not sent any more");
                $this->assertSame(0, SyncConflict::query()->count(), "{$case}: nobody has to decide");
            }
        }
    }

    public function test_an_approval_in_the_application_does_not_open_what_was_canceled_here(): void
    {
        foreach ([7, 12] as $closing) {
            foreach ([90, 1] as $minutesAgo) {
                $this->knownAt(1);
                $this->decideHere($closing);
                $this->booking()->forceFill(['status_changed_at' => now()->subMinutes(45), 'is_status_exported' => true])->save();
                $approvedThere = $this->changeRecord(self::SERIAL, 11, $this->minutesAgo($minutesAgo));

                $booking = $this->read($approvedThere);

                $case = "{$closing}, approved {$minutesAgo} minutes ago";
                $this->assertSame([$closing, 11, 'internal'], [(int) $booking->status_id, (int) $booking->ext_status_id, $booking->status_source], $case);
                $this->assertTrue($this->slotIsFree(), "{$case}: the time stays free");
                $this->assertSame(0, SyncConflict::query()->count(), $case);

                $row = $this->rowToSend();
                $this->assertSame([$closing, 'הוחלט באתר'], [$row['status_id'], $row['comment']], "{$case}: sent again, with its reason");
                $this->assertGreaterThan($this->minutesAgo($minutesAgo), JsonTimestamp::parse($row['updated_at'])->getTimestamp(), $case);

                $this->assertSame($booking->version, $this->read($approvedThere)->version, "{$case}: the same file again says nothing new");
                $this->assertDatabaseHas('audit_log', ['action' => 'sync.conflict.auto_resolve', 'booking_serial' => self::SERIAL, 'reason' => RetiredBookingConflictService::APPOINTMENT_CANCELED_REASON]);

                // The application took it.
                $confirmed = $this->read($this->changeRecord(self::SERIAL, $closing, now()->addMinute()->getTimestamp()));
                $this->assertSame([$closing, 'external'], [(int) $confirmed->status_id, $confirmed->status_source], $case);
                $this->assertNull($this->rowToSend(), $case);
            }
        }
    }

    public function test_canceled_on_both_sides_the_status_of_the_application_stays(): void
    {
        foreach ([[1, 7, 12], [1, 12, 7], [1, 7, 6], [11, 7, 12], [11, 12, 7], [11, 12, 6]] as [$known, $here, $there]) {
            foreach ([50, 1] as $minutesAgo) {
                $this->knownAt($known);
                $this->decideHere($here);
                $this->booking()->forceFill(['status_changed_at' => now()->subMinutes(45)])->save();

                $booking = $this->read($this->changeRecord(self::SERIAL, $there, $this->minutesAgo($minutesAgo)));

                $case = "{$here} here, {$there} there {$minutesAgo} minutes ago";
                $this->assertSame([$there, 'external'], [(int) $booking->status_id, $booking->status_source], $case);
                $this->assertTrue($this->slotIsFree(), $case);
                $this->assertNull($this->rowToSend(), $case);
                $this->assertSame(0, SyncConflict::query()->count(), $case);
            }
        }
    }

    public function test_the_status_file_tells_who_decided_about_the_appointment_and_why(): void
    {
        foreach ([[1, 11, '423456789'], [1, 12, '423456789'], [1, 7, '323456789'], [11, 7, '323456789'], [11, 12, '423456789']] as [$known, $statusId, $decider]) {
            $this->knownAt($known);
            $this->decideHere($statusId);

            $row = $this->rowToSend();

            $this->assertSame([$statusId, $decider, 'הוחלט באתר'], [$row['status_id'], $row['personal_id'], $row['comment']]);
        }
    }

    public function test_the_same_approval_on_both_sides_is_confirmed(): void
    {
        $this->knownAt(1);
        $this->decideHere(11);

        $booking = $this->read($this->changeRecord(self::SERIAL, 11, $this->minutesAgo(1)));

        $this->assertSame([11, 'external'], [(int) $booking->status_id, $booking->status_source]);
        $this->assertFalse($this->slotIsFree());
        $this->assertNull($this->rowToSend());
    }
}
