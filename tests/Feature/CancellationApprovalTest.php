<?php

namespace Tests\Feature;

use App\Domain\Workflow\Workflow;
use App\Enums\ActionTypeEnum;
use App\Enums\RoleEnum;
use App\Models\ApplicationLog;
use App\Models\Booking;
use App\Models\Comment;
use App\Models\Department;
use App\Models\SyncConflict;
use App\Models\Unit;
use App\Models\User;
use App\Services\BookingStatusExportService;
use App\Services\ImportApplicationLogService;
use App\Services\ImportBookingService;
use App\Services\OpenBookingCancellationService;
use App\Services\RetiredBookingConflictService;
use App\Services\VaticanSyncService;
use App\Support\JsonTimestamp;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * The food bookings (10, 11): the requester only asks to cancel, in the application (status 20), and the approver answers, here or
 * there. Yes: canceled by the user (6). No: the booking is back where it was, and the requester is told why.
 */
class CancellationApprovalTest extends HatchTestCase
{
    private const SERIAL = 5101;
    private const BOOKING_URL = '/api/bookings-approver-management/bookings/5101';
    private const STATUS_URL = self::BOOKING_URL . '/status';
    private const LIST_URL = '/api/bookings-approver-management/bookings';

    private const IN_UNIT = 11;
    private const OUT_UNIT = 10;
    private const WAITS = 20;

    private const REASON = 'ההזמנה כבר נשלחה לספק';

    protected function setUp(): void
    {
        parent::setUp();

        User::where('personal_number', self::APPROVER)->update(['personal_id' => '323456789']);
    }

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function minutesAgo(int $minutes): int
    {
        return now()->subMinutes($minutes)->getTimestamp();
    }

    private function booking(): Booking
    {
        return Booking::where('serial_number', self::SERIAL)->firstOrFail();
    }

    //----------------------------- What the application sends ------------------------//

    private function newBooking(int $statusId, int $minutesAgo, int $bookingTypeId = self::IN_UNIT): Booking
    {
        return $this->read($this->bookingRecord(self::SERIAL, $bookingTypeId, [], ['status_id' => $statusId, 'updated_at' => (string) $this->minutesAgo($minutesAgo)]));
    }

    private function moved(int $statusId, int $minutesAgo): Booking
    {
        return $this->read($this->changeRecord(self::SERIAL, $statusId, $this->minutesAgo($minutesAgo)));
    }

    private function read(array $record): Booking
    {
        $this->putBookingFile([$record]);
        app(ImportBookingService::class)->importFromBucket(sync: true);

        return $this->booking();
    }

    /** @param array<int, array{0: int, 1: int, 2: int}> $moves action type, status, minutes ago */
    private function readHistory(array $moves): Booking
    {
        $this->putLogFile(array_map(fn (array $move): array => $this->logRecord(self::SERIAL, $move[0], self::OWNER, $this->minutesAgo($move[2]), $move[1]), $moves));
        app(ImportApplicationLogService::class)->importFromBucket(sync: true);

        return $this->booking();
    }

    /** A booking that stood at $statusId in the application when its requester asked to cancel it, half an hour ago. */
    private function askedToCancelFrom(int $statusId, int $bookingTypeId = self::IN_UNIT): Booking
    {
        $this->newBooking($statusId, 60, $bookingTypeId);

        return $this->moved(self::WAITS, 30);
    }

    //----------------------------- What is done here ------------------------//

    private function move(string $personalNumber, int $statusId, ?string $comment = null): TestResponse
    {
        return $this->as($personalNumber)->postJson(self::STATUS_URL, ['status_id' => $statusId, 'version' => $this->booking()->version] + ($comment === null ? [] : ['comment' => $comment]));
    }

    private function controlOfficer(): string
    {
        $this->createPerson('1000009', RoleEnum::OUT_UNIT_FOOD_CONTROL_OFFICER);

        return '1000009';
    }

    /** The booking's row in the status file, null when nothing waits to be sent. */
    private function rowToSend(): ?array
    {
        return app(BookingStatusExportService::class)->waitingRows()[0][self::SERIAL] ?? null;
    }

    private function statusAndCommentToSend(): array
    {
        $row = $this->rowToSend();

        return [$row['status_id'] ?? null, $row['comment'] ?? null];
    }

    private function lastLog(): ApplicationLog
    {
        return ApplicationLog::where('booking_id', $this->booking()->id)->orderByDesc('id')->firstOrFail();
    }

    //----------------------------- The answer ------------------------------------//

    public function test_the_request_waits_for_the_approver_and_for_whoever_stands_above(): void
    {
        $booking = $this->askedToCancelFrom(15);

        $this->assertSame([self::WAITS, 15, self::WAITS, 'external'], [(int) $booking->status_id, $booking->parked_status_id, (int) $booking->ext_status_id, $booking->status_source]);
        $this->assertNull($this->rowToSend(), 'nothing to tell the application');

        foreach ([self::APPROVER, self::ADMIN, self::SUPER_ADMIN] as $person) {
            $data = $this->as($person)->getJson(self::BOOKING_URL)->assertOk()->json('data');

            $this->assertSame([self::WAITS, 'ממתין לאישור ביטול', 'approver', 15], [$data['status_id'], $data['status_label'], $data['stage'], $data['parked_status_id']], $person);
            $this->assertSame([
                [6, 'אישור הביטול', false, 86, 'close'],
                [15, 'דחיית הביטול', true, 86, 'reject'],
            ], array_map(fn (array $action): array => [$action['status_id'], $action['label'], $action['comment_required'], $action['comment_max_length'], $action['direction']], $data['actions']), $person);

            $waiting = $this->as($person)->getJson(self::LIST_URL . '?mine=1&booking_type_ids=' . self::IN_UNIT)->assertOk()->json('data');
            $this->assertSame([self::SERIAL], array_column($waiting, 'serial_number'), $person);
        }
    }

    public function test_nobody_else_answers_and_nobody_here_asks(): void
    {
        $officer = $this->controlOfficer();
        $this->askedToCancelFrom(1, self::OUT_UNIT);

        foreach ([self::VICE_APPROVER, $officer] as $handler) {
            $this->as($handler)->getJson(self::BOOKING_URL)->assertNotFound();
            $this->move($handler, 6)->assertNotFound();
            $this->move($handler, 1, self::REASON)->assertNotFound();
        }

        foreach ([3, 4, 5, 7, 15, 19] as $other) {
            $this->move(self::APPROVER, $other, self::REASON)->assertForbidden();
        }

        $this->move(self::APPROVER, self::WAITS)->assertForbidden();
        $this->assertSame(self::WAITS, (int) $this->booking()->status_id);

        // The booking is back at the control officer: a cancellation, or a request for one, is the requester's again.
        $this->move(self::APPROVER, 1, self::REASON)->assertOk();
        $this->move(self::APPROVER, 6)->assertForbidden();
        $this->move(self::APPROVER, self::WAITS)->assertForbidden();
        $this->assertSame(1, (int) $this->booking()->status_id);
    }

    public function test_yes_cancels_the_booking_as_its_requester_asked(): void
    {
        $this->askedToCancelFrom(3);

        $this->move(self::APPROVER, 6)->assertOk()->assertJsonPath('data.status_id', 6)->assertJsonPath('data.sync_state', 'pending');

        $booking = $this->booking();
        $this->assertSame([6, null, 'internal'], [(int) $booking->status_id, $booking->parked_status_id, $booking->status_source]);

        $log = $this->lastLog();
        $this->assertSame([ActionTypeEnum::APPROVE_BOOKING_CANCELLATION->value, 6, 'internal'], [(int) $log->action_type_id, (int) $log->status_id, $log->source]);
        $this->assertSame(User::where('personal_number', self::APPROVER)->value('id'), $log->user_id);
        $this->assertDatabaseHas('audit_log', ['action' => 'booking.status_change', 'result' => 'success', 'booking_serial' => self::SERIAL]);

        $row = $this->rowToSend();
        $this->assertSame([6, '323456789', null], [$row['status_id'], $row['personal_id'], $row['comment']]);
        $this->assertSame([], $this->as(self::APPROVER)->getJson(self::BOOKING_URL)->assertOk()->json('data.actions'), 'closed');
    }

    public function test_no_returns_the_booking_to_where_it_was_and_says_why(): void
    {
        $this->askedToCancelFrom(15);

        $this->move(self::APPROVER, 15)->assertStatus(422)->assertJsonFragment(['message' => 'יש לצרף הערה לביצוע פעולה זו']);
        $this->move(self::APPROVER, 15, str_repeat('א', 87))->assertStatus(422)->assertJsonFragment(['message' => 'ההערה ארוכה מ-86 תווים']);
        $this->assertSame(self::WAITS, (int) $this->booking()->status_id);

        $this->move(self::APPROVER, 15, self::REASON)->assertOk();

        $booking = $this->booking();
        $this->assertSame([15, null], [(int) $booking->status_id, $booking->parked_status_id]);
        $this->assertSame(ActionTypeEnum::REJECT_BOOKING_CANCELLATION->value, (int) $this->lastLog()->action_type_id);
        $this->assertSame([self::REASON], Comment::where('booking_id', $booking->id)->pluck('comment')->all());
        $this->assertDatabaseMissing('vice_approver_has_bookings', ['booking_id' => $booking->id]);

        $row = $this->rowToSend();
        $this->assertSame([15, '323456789', 'דחיית הביטול: ' . self::REASON], [$row['status_id'], $row['personal_id'], $row['comment']]);
    }

    public function test_what_is_decided_next_still_says_that_the_request_was_refused_until_the_application_shows_the_booking_again(): void
    {
        $this->askedToCancelFrom(15);
        $this->move(self::APPROVER, 15, self::REASON)->assertOk();

        // The day's file holds one row for a booking, so the row of the refusal may never have been read there.
        $this->travel(5)->minutes();
        $this->move(self::APPROVER, 19, str_repeat('ב', 87))->assertStatus(422)->assertJsonFragment(['message' => 'ההערה ארוכה מ-86 תווים']);
        $this->move(self::APPROVER, 19, 'בבדיקה מול הספק')->assertOk();
        $this->assertSame([19, 'דחיית הביטול: בבדיקה מול הספק'], $this->statusAndCommentToSend());

        $this->travel(5)->minutes();
        $this->move(self::APPROVER, 3)->assertOk();
        $this->assertSame([3, 'דחיית הביטול'], $this->statusAndCommentToSend());

        $this->travel(5)->minutes();
        $this->assertSame(3, (int) $this->moved(3, 1)->ext_status_id);
        $this->assertNull($this->rowToSend());

        $this->move(self::APPROVER, 7, str_repeat('ב', 100))->assertOk();
        $this->assertSame([7, str_repeat('ב', 100)], $this->statusAndCommentToSend());
    }

    public function test_a_booking_that_was_closed_after_a_refusal_goes_as_any_closed_booking(): void
    {
        $this->askedToCancelFrom(3);
        $this->move(self::APPROVER, 3, self::REASON)->assertOk();

        $this->travel(5)->minutes();
        $this->move(self::APPROVER, 7, 'הספק ביטל')->assertOk();

        $this->assertSame([7, 'הספק ביטל'], $this->statusAndCommentToSend());
    }

    public function test_the_longest_reason_fits_in_the_file_with_its_opening(): void
    {
        $this->askedToCancelFrom(1);
        $this->move(self::APPROVER, 1, str_repeat('א', Workflow::REFUSED_CANCELLATION_COMMENT_MAX_LENGTH))->assertOk();

        $this->assertSame(Workflow::COMMENT_MAX_LENGTH, mb_strlen($this->rowToSend()['comment']));
    }

    public function test_a_reason_that_may_not_leave_still_goes_as_a_refusal(): void
    {
        Department::query()->create(['unit_id' => 1, 'name' => 'מחלקה פנימית בלבד', 'is_active' => true]);
        $this->askedToCancelFrom(1);

        $this->move(self::APPROVER, 1, 'לפי מחלקה פנימית בלבד')->assertOk();

        $this->assertSame('דחיית הביטול', $this->rowToSend()['comment']);
    }

    public function test_no_value_is_corrected_while_the_request_waits(): void
    {
        $this->askedToCancelFrom(15);

        foreach ([self::APPROVER, self::ADMIN, self::VICE_APPROVER] as $person) {
            $this->assertFalse($this->mayEditValues($person, self::SERIAL), $person);
        }
    }

    public function test_the_booking_of_a_person_who_left_closes_without_an_answer(): void
    {
        $this->askedToCancelFrom(15);

        $counts = ['deleted' => 0, 'canceled_bookings' => 0, 'skipped' => 0];
        app(VaticanSyncService::class)->retireSlice([(int) $this->booking()->user_id], $counts, Unit::find(1));
        $this->assertSame(['deleted' => 1, 'canceled_bookings' => 1, 'skipped' => 0], $counts);

        $booking = $this->booking();
        $this->assertSame([6, null, 'internal'], [(int) $booking->status_id, $booking->parked_status_id, $booking->status_source]);
        $this->assertSame(ActionTypeEnum::CANCEL_BOOKING_BY_USER->value, (int) $this->lastLog()->action_type_id, 'nobody approved the request');
        $this->assertSame([6, OpenBookingCancellationService::RETIRED_BOOKING_COMMENT], $this->statusAndCommentToSend());
    }

    //----------------------------- Where a refusal returns it ------------------------------------//

    public function test_the_history_tells_how_far_the_booking_was_when_it_moved_more_than_once_between_two_files(): void
    {
        $booking = $this->askedToCancelFrom(1, self::OUT_UNIT);
        $this->assertSame(1, $booking->parked_status_id);

        $after = $this->readHistory([[1, 1, 60], [10, 17, 50], [3, 15, 40], [15, self::WAITS, 30]]);

        $this->assertSame([self::WAITS, 15, $booking->version + 1], [(int) $after->status_id, $after->parked_status_id, $after->version]);
        $this->assertSame($booking->getRawOriginal('updated_at'), $after->getRawOriginal('updated_at'));

        $this->assertSame($after->version, $this->readHistory([[15, self::WAITS, 30]])->version, 'nothing new, nothing changes');
        $this->move(self::APPROVER, 15, self::REASON)->assertOk();
    }

    public function test_a_booking_first_seen_with_the_request_returns_to_the_start_until_its_history_comes(): void
    {
        $booking = $this->newBooking(self::WAITS, 30);
        $this->assertNull($booking->parked_status_id);
        $this->assertSame(1, $this->as(self::APPROVER)->getJson(self::BOOKING_URL)->assertOk()->json('data.actions.1.status_id'));

        $this->readHistory([[1, 1, 60], [3, 16, 40], [15, self::WAITS, 30]]);
        $this->assertSame(16, $this->as(self::APPROVER)->getJson(self::BOOKING_URL)->assertOk()->json('data.actions.1.status_id'));
    }

    public function test_an_answered_request_is_not_touched_by_its_history(): void
    {
        $this->askedToCancelFrom(1);
        $this->move(self::APPROVER, 6)->assertOk();

        $booking = $this->readHistory([[1, 1, 60], [3, 15, 40], [15, self::WAITS, 30]]);

        $this->assertSame([6, null], [(int) $booking->status_id, $booking->parked_status_id]);
    }

    public function test_a_request_over_a_wait_for_an_outside_party_returns_to_the_station_that_was_left(): void
    {
        foreach ([self::IN_UNIT, self::OUT_UNIT] as $bookingTypeId) {
            Booking::query()->where('serial_number', self::SERIAL)->delete();
            $this->newBooking(15, 60, $bookingTypeId);
            $this->move(self::APPROVER, 19)->assertOk();

            $booking = $this->moved(self::WAITS, 30);
            $this->assertSame([self::WAITS, 15], [(int) $booking->status_id, $booking->parked_status_id], "type {$bookingTypeId}");

            $this->move(self::APPROVER, 15, self::REASON)->assertOk();
            $this->assertSame([15, null], [(int) $this->booking()->status_id, $this->booking()->parked_status_id], "type {$bookingTypeId}");
        }
    }

    //----------------------------- Both sides at once ------------------------------------//

    public function test_a_move_made_here_is_no_answer_to_a_request_that_was_not_known_yet(): void
    {
        $this->newBooking(1, 60);
        $this->move(self::VICE_APPROVER, 15, 'מאושר מבחינתי')->assertOk();
        $this->assertSame([15, 'מאושר מבחינתי'], $this->statusAndCommentToSend(), 'without the opening the request goes on waiting there');

        // The requester asked half an hour ago, before that move, and the file came only now.
        $booking = $this->moved(self::WAITS, 30);

        $this->assertSame([self::WAITS, 15, self::WAITS, 'external'], [(int) $booking->status_id, $booking->parked_status_id, (int) $booking->ext_status_id, $booking->status_source]);
        $this->assertNull($this->rowToSend());
        $this->assertSame(0, SyncConflict::query()->count());
        $this->assertDatabaseMissing('audit_log', ['action' => 'sync.conflict.auto_resolve', 'booking_serial' => self::SERIAL]);
        $this->assertSame($booking->version, $this->moved(self::WAITS, 30)->version, 'the same file again');

        $this->move(self::APPROVER, 15, self::REASON)->assertOk();
        $this->assertSame([15, 'דחיית הביטול: ' . self::REASON], $this->statusAndCommentToSend());
    }

    public function test_a_request_made_after_a_move_from_here_finds_the_booking_where_it_was_moved(): void
    {
        $this->newBooking(1, 60);
        $this->move(self::VICE_APPROVER, 15)->assertOk();
        Booking::query()->update(['status_changed_at' => now()->subMinutes(40)]);

        $booking = $this->moved(self::WAITS, 30);

        $this->assertSame([self::WAITS, 15], [(int) $booking->status_id, $booking->parked_status_id]);
        $this->assertNull($this->rowToSend());
    }

    public function test_a_request_is_taken_also_where_moves_made_here_led_back_to_what_the_application_shows(): void
    {
        $this->newBooking(15, 60)->forceFill(['status_source' => 'internal', 'status_changed_at' => now()])->save();

        $booking = $this->moved(self::WAITS, 30);

        $this->assertSame([self::WAITS, 15], [(int) $booking->status_id, $booking->parked_status_id], 'asked before both of them');
        $this->assertNull($this->rowToSend());
    }

    public function test_a_booking_closed_here_stays_closed_and_the_application_hears_it_again(): void
    {
        $this->newBooking(15, 60);
        $this->move(self::APPROVER, 4, 'אין תקציב')->assertOk();
        Booking::query()->update(['status_changed_at' => now()->subMinutes(40), 'is_status_exported' => true]);

        $booking = $this->moved(self::WAITS, 30);

        $this->assertSame([4, self::WAITS, false], [(int) $booking->status_id, (int) $booking->ext_status_id, $booking->is_status_exported]);
        $this->assertSame(0, SyncConflict::query()->count(), 'nobody has to decide');
        $this->assertDatabaseHas('audit_log', ['action' => 'sync.conflict.auto_resolve', 'booking_serial' => self::SERIAL, 'reason' => RetiredBookingConflictService::CLOSED_HERE_REASON]);

        $row = $this->rowToSend();
        $this->assertSame(4, $row['status_id']);
        $this->assertGreaterThan($this->minutesAgo(30), JsonTimestamp::parse($row['updated_at'])->getTimestamp(), 'newer than the request, or the application skips it');

        $this->assertSame($booking->version, $this->moved(self::WAITS, 30)->version, 'the same request again says nothing new');
    }

    public function test_an_answered_request_that_comes_again_changes_nothing_and_a_new_one_opens_again(): void
    {
        $this->askedToCancelFrom(15);
        $this->move(self::APPROVER, 15, self::REASON)->assertOk();
        Booking::query()->update(['status_changed_at' => now()->subMinutes(20)]);
        $answered = $this->booking();

        $this->assertSame([15, $answered->version], [(int) $this->moved(self::WAITS, 30)->status_id, $this->booking()->version]);

        $again = $this->moved(self::WAITS, 10);
        $this->assertSame([self::WAITS, 15], [(int) $again->status_id, $again->parked_status_id]);
        $this->assertSame(0, SyncConflict::query()->count());
    }

    public function test_the_approver_may_answer_in_the_application(): void
    {
        $this->askedToCancelFrom(15);
        $this->assertSame([15, null], [(int) $this->moved(15, 20)->status_id, $this->booking()->parked_status_id], 'refused there');

        $this->moved(self::WAITS, 10);
        $this->assertSame([6, null], [(int) $this->moved(6, 5)->status_id, $this->booking()->parked_status_id], 'approved there');
        $this->assertSame(0, SyncConflict::query()->count());
        $this->assertNull($this->rowToSend());
    }

    public function test_the_request_settles_a_conflict_that_waited_for_a_person(): void
    {
        $this->newBooking(1, 60);
        $this->move(self::APPROVER, 3)->assertOk();
        $this->moved(4, 40);
        $this->assertSame(1, SyncConflict::query()->where('state', SyncConflict::STATE_OPEN)->count());

        $booking = $this->moved(self::WAITS, 30);

        $this->assertSame([self::WAITS, 3], [(int) $booking->status_id, $booking->parked_status_id]);
        $this->assertSame(0, SyncConflict::query()->where('state', SyncConflict::STATE_OPEN)->count());
        $this->assertSame(SyncConflict::SUPERSEDED_BY_MOBILE, SyncConflict::query()->value('resolution'));
        $this->move(self::APPROVER, 6)->assertOk();
    }

    //----------------------------- A server that is already running ------------------------------------//

    /** @return array<int, array<int, array<string, mixed>>> */
    private function stored(): array
    {
        $rows = fn (string $table, array $columns, string $order): array => DB::table($table)->orderBy($order)->orderBy($columns[0])->get($columns)->map(fn (object $row): array => (array) $row)->all();

        return [
            $rows('statuses', ['id', 'name', 'display_name', 'position'], 'position'),
            $rows('action_types', ['id', 'type', 'display_type', 'description'], 'id'),
            $rows('booking_type_has_statuses', ['status_id', 'booking_type_id'], 'booking_type_id'),
        ];
    }

    public function test_the_migration_adds_what_the_seeders_add_and_takes_it_back_without_losing_a_booking(): void
    {
        $migration = require database_path('migrations/2026_12_28_100000_add_the_cancellation_approval_status.php');
        $seeded = $this->stored();
        $this->assertSame(range(1, 27), array_column($seeded[0], 'position'), 'every status has a place of its own');

        $this->askedToCancelFrom(15);
        $this->readHistory([[1, 1, 60], [3, 15, 50], [15, self::WAITS, 30]]);
        $canceled = Booking::where('serial_number', self::SERIAL)->firstOrFail()->replicate(['uuid', 'serial_number'])->fill(['status_id' => 6, 'parked_status_id' => null, 'serial_number' => 5102]);
        $canceled->save();
        ApplicationLog::query()->create(['booking_id' => $canceled->id, 'action_type_id' => 16, 'status_id' => 6, 'source' => 'internal']);
        $firstSeen = Booking::where('serial_number', self::SERIAL)->firstOrFail()->replicate(['uuid', 'serial_number'])->fill(['parked_status_id' => null, 'serial_number' => 5103]);
        $firstSeen->save();

        $migration->down();

        $this->assertSame([5101 => 15, 5102 => 6, 5103 => 1], Booking::query()->orderBy('serial_number')->pluck('status_id', 'serial_number')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame(0, Booking::query()->whereNotNull('parked_status_id')->count());
        $this->assertSame([[1, 1], [3, 15], [2, null]], ApplicationLog::where('booking_id', $this->booking()->id)->orderBy('created_at')->get()->map(fn (ApplicationLog $log): array => [(int) $log->action_type_id, $log->status_id === null ? null : (int) $log->status_id])->all());
        $this->assertSame(9, (int) ApplicationLog::where('booking_id', $canceled->id)->value('action_type_id'));
        $this->assertSame([26, 18, 0], [DB::table('statuses')->count(), DB::table('action_types')->count(), DB::table('booking_type_has_statuses')->where('status_id', self::WAITS)->count()]);
        $this->assertSame(range(1, 26), DB::table('statuses')->orderBy('position')->pluck('position')->map(fn ($position): int => (int) $position)->all());

        $migration->up();
        $this->assertSame($seeded, $this->stored());

        $migration->up();
        $this->assertSame($seeded, $this->stored(), 'a second run changes nothing');
    }

    public function test_the_migration_waits_for_the_seeders_on_an_empty_database(): void
    {
        Booking::query()->delete();
        DB::table('booking_type_has_statuses')->delete();
        DB::table('statuses')->delete();
        DB::table('action_types')->delete();

        (require database_path('migrations/2026_12_28_100000_add_the_cancellation_approval_status.php'))->up();

        $this->assertSame([0, 0, 0], [DB::table('statuses')->count(), DB::table('action_types')->count(), DB::table('booking_type_has_statuses')->count()]);
    }
}
