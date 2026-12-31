<?php

namespace Tests\Feature;

use App\Domain\Workflow\Workflow;
use App\Models\Booking;
use App\Models\Comment;
use App\Models\Department;
use App\Models\Unit;
use App\Models\User;
use App\Services\BookingStatusExportService;
use App\Services\BookingStatusSnapshotService;
use App\Services\ImportBookingService;

/**
 * The comment the deciding role wrote travels with its decision in the r2b booking status file, so the mobile app can put it in the SMS it
 * sends the requester instead of its general "the details are in the Army system" line. Both channels - the bucket and the FTP - send the
 * same row, and nothing leaves that the mobile app's schema would refuse (the whitelist) or that must not cross at all (a unit, a department).
 */
class BookingStatusCommentExportTest extends HatchTestCase
{
    private const SERIAL = 5001;
    private const STATUS_URL = '/api/bookings-approver-management/bookings/5001/status';

    protected function setUp(): void
    {
        parent::setUp();

        // The mobile app knows whoever decides by their ID number (the vice approver's is set by HatchTestCase).
        User::where('personal_number', self::APPROVER)->update(['personal_id' => '323456789']);
    }

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    /** An in-unit food booking (type 11) in status 1, as the mobile app sent it. */
    private function importBooking(int $serial = self::SERIAL): Booking
    {
        $this->putBookingFile([$this->foodBooking($serial)]);
        app(ImportBookingService::class)->importFromBucket(sync: true);

        return Booking::where('serial_number', $serial)->firstOrFail();
    }

    /** The final approval of the vice approver (3), with the comment they wrote for the move. */
    private function viceApproverApproves(?string $comment = null, int $version = 1): \Illuminate\Testing\TestResponse
    {
        return $this->as(self::VICE_APPROVER)
            ->postJson(self::STATUS_URL, ['status_id' => 3, 'version' => $version] + ($comment === null ? [] : ['comment' => $comment]));
    }

    /** The row of a booking in the file that went to the bucket. @return array<string, mixed> */
    private function exportedRow(int $serial = self::SERIAL): array
    {
        app(BookingStatusExportService::class)->run();

        $files = $this->bucket()->files('export-json/booking-status');
        $this->assertNotEmpty($files, 'the booking status file was not written');

        $rows = json_decode($this->bucket()->get($files[0]), true)['bookings'];
        $row = collect($rows)->firstWhere('serial_number', $serial);

        $this->assertNotNull($row, "booking {$serial} is not in the file");

        return $row;
    }

    /** Puts a comment in the database the way something other than the status change would (a b2r import, an older version). */
    private function writeComment(Booking $booking, string $personalNumber, string $text, int $secondsAfterTheDecision = 0): void
    {
        $user = User::where('personal_number', $personalNumber)->firstOrFail();

        Comment::query()->toBase()->insert([
            'booking_id' => $booking->id,
            'user_id' => $user->id,
            'comment' => $text,
            'created_at' => now()->addSeconds($secondsAfterTheDecision),
            'updated_at' => now()->addSeconds($secondsAfterTheDecision),
        ]);
    }

    //----------------------------- What travels ------------------------------------//

    public function test_the_comment_of_the_role_that_decided_travels_with_its_decision(): void
    {
        $this->importBooking();
        $this->viceApproverApproves('אושר בכפוף להגעה בזמן')->assertOk();

        $row = $this->exportedRow();

        $this->assertSame(3, $row['status_id']);
        $this->assertSame('123456789', $row['personal_id'], 'the ID number of whoever decided');
        $this->assertSame('אושר בכפוף להגעה בזמן', $row['comment'], 'their comment goes with it');
    }

    public function test_a_final_rejection_sends_the_comment_it_demands(): void
    {
        $this->importBooking();

        // Rejecting finally (4) is a move that cannot be made without a comment, for the vice approver and for the approver alike.
        foreach ([self::VICE_APPROVER, self::APPROVER] as $personalNumber) {
            $this->as($personalNumber)->postJson(self::STATUS_URL, ['status_id' => 4, 'version' => 1])
                ->assertStatus(422)
                ->assertJsonFragment(['message' => 'יש לצרף הערה לביצוע פעולה זו']);
        }

        $this->as(self::APPROVER)->postJson(self::STATUS_URL, ['status_id' => 4, 'version' => 1, 'comment' => 'דחייה סופית'])->assertOk();

        $row = $this->exportedRow();

        $this->assertSame(4, $row['status_id']);
        $this->assertSame('323456789', $row['personal_id']);
        $this->assertSame('דחייה סופית', $row['comment']);
    }

    public function test_a_decision_with_no_comment_still_carries_the_key(): void
    {
        $this->importBooking();
        $this->viceApproverApproves()->assertOk();

        $row = $this->exportedRow();

        $this->assertArrayHasKey('comment', $row, 'every row carries the same keys');
        $this->assertNull($row['comment']);
        $this->assertSame(['serial_number', 'status_id', 'personal_id', 'comment', 'updated_at'], array_keys($row));
    }

    public function test_the_comment_of_an_earlier_decision_does_not_travel_with_a_later_one(): void
    {
        $this->importBooking();
        $this->viceApproverApproves('מאושר, נא להגיע עם אישור כניסה')->assertOk();

        $this->assertSame('מאושר, נא להגיע עם אישור כניסה', $this->exportedRow()['comment']);

        // The approver closes it without writing anything: the vice approver's comment belongs to the move before, not to this one.
        $this->as(self::APPROVER)->postJson(self::STATUS_URL, ['status_id' => 5, 'version' => 2])->assertOk();

        $row = $this->exportedRow();

        $this->assertSame(5, $row['status_id']);
        $this->assertNull($row['comment']);
    }

    public function test_a_comment_somebody_else_wrote_does_not_travel(): void
    {
        $booking = $this->importBooking();
        $this->viceApproverApproves()->assertOk();

        // A comment of another person on the same booking (a b2r file brings these): not the decider's, so not the decision's.
        $this->writeComment($booking, self::APPROVER, 'הערה של גורם אחר');

        $this->assertNull($this->exportedRow()['comment']);
    }

    public function test_an_older_comment_of_the_decider_does_not_travel(): void
    {
        $booking = $this->importBooking();
        $this->writeComment($booking, self::VICE_APPROVER, 'הערה שנכתבה לפני ההחלטה', -600);

        $this->viceApproverApproves()->assertOk();

        $this->assertNull($this->exportedRow()['comment'], 'only what was written WITH the decision');
    }

    //----------------------------- The whitelist ------------------------------------//

    public function test_the_api_takes_the_characters_of_the_whitelist(): void
    {
        $this->importBooking();
        $this->viceApproverApproves('Rejected 12 times! Call @ 03-1234567 (room #4), 50$.')->assertOk();

        $this->assertSame('Rejected 12 times! Call @ 03-1234567 (room #4), 50$.', $this->exportedRow()['comment']);
    }

    public function test_the_api_refuses_a_character_outside_the_whitelist(): void
    {
        $this->importBooking();

        $this->viceApproverApproves('<script>alert(1)</script>')
            ->assertStatus(422)
            ->assertJsonFragment(['message' => Workflow::COMMENT_CHARACTERS_ERROR]);

        $this->assertSame(1, (int) Booking::where('serial_number', self::SERIAL)->value('status_id'), 'the move was refused with it');
        $this->assertSame(0, Comment::count());
    }

    public function test_a_line_break_becomes_a_space_instead_of_a_refusal(): void
    {
        $this->importBooking();
        $this->viceApproverApproves("שורה ראשונה\nשורה שנייה")->assertOk();

        $this->assertSame('שורה ראשונה שורה שנייה', $this->exportedRow()['comment']);
    }

    public function test_a_comment_that_came_in_some_other_way_is_cleaned_before_it_leaves(): void
    {
        $booking = $this->importBooking();
        $this->viceApproverApproves()->assertOk();

        // Nothing stops a row like this from reaching the table (a b2r import, a version before the whitelist).
        $this->writeComment($booking, self::VICE_APPROVER, "רכב <b>שיתופי</b> נדחה ע\"י גורם טכני {100%}");

        // < > { } % are gone; the letters and the / of the tag stay - a comment is text, and / is a legal character (12/05, ו/או).
        $this->assertSame('רכב bשיתופי/b נדחה ע"י גורם טכני 100', $this->exportedRow()['comment']);
    }

    public function test_a_comment_of_nothing_but_refused_characters_leaves_as_null(): void
    {
        $booking = $this->importBooking();
        $this->viceApproverApproves()->assertOk();
        $this->writeComment($booking, self::VICE_APPROVER, '<<< *** >>>');

        $this->assertNull($this->exportedRow()['comment']);
    }

    public function test_a_comment_longer_than_the_limit_is_cut_to_the_limit(): void
    {
        $booking = $this->importBooking();
        $this->viceApproverApproves()->assertOk();
        $this->writeComment($booking, self::VICE_APPROVER, str_repeat('א', 250));

        $comment = $this->exportedRow()['comment'];

        $this->assertSame(Workflow::COMMENT_MAX_LENGTH, mb_strlen($comment));
        $this->assertSame(str_repeat('א', Workflow::COMMENT_MAX_LENGTH), $comment, 'cut, never cut-and-marked: an ellipsis is not in the whitelist');
    }

    //----------------------------- What must not cross ------------------------------------//

    public function test_a_comment_naming_a_unit_or_a_department_is_left_out_and_the_rest_still_goes(): void
    {
        Unit::query()->whereKey(1)->update(['internal_name' => 'מפקדת המחנה הגדולה']);
        Department::query()->create(['unit_id' => 1, 'name' => 'מחלקה פנימית בלבד', 'is_active' => true]);

        $first = $this->importBooking();
        $this->viceApproverApproves('ההחלטה של מפקדת המחנה הגדולה')->assertOk();

        $second = $this->importBooking(5002);
        // The guard reads whole words only, so the name stands on its own here (a Hebrew prefix glued to it - "למחלקה" - is not a match).
        $this->as(self::VICE_APPROVER)->postJson('/api/bookings-approver-management/bookings/5002/status', ['status_id' => 3, 'version' => 1, 'comment' => 'הועבר אל מחלקה פנימית בלבד'])->assertOk();

        $this->assertNull($this->exportedRow(5001)['comment'], 'a unit name never crosses');
        $this->assertNull($this->exportedRow(5002)['comment'], 'a department that the mobile app does not share never crosses');

        // The decisions themselves go out: only the comments are left behind.
        $this->assertSame(3, $this->exportedRow(5001)['status_id']);
        $this->assertSame(3, $this->exportedRow(5002)['status_id']);
        $this->assertSame(2, app(BookingStatusSnapshotService::class)->export()['marked']);
        $this->assertTrue($first->fresh()->is_status_exported);
        $this->assertTrue($second->fresh()->is_status_exported);
    }

    //----------------------------- The FTP channel ------------------------------------//

    public function test_the_ftp_channel_sends_the_very_same_row(): void
    {
        $this->importBooking();
        $this->viceApproverApproves('אושר חלקית בשל חוסר במלאי')->assertOk();

        $result = app(BookingStatusSnapshotService::class)->export();

        $this->assertSame($this->statusFileName(), $result['file']);

        $sent = json_decode($this->ftp()->get(self::RED_TO_BLACK . $this->statusFileName()), true)['bookings'];

        $this->assertSame([[
            'serial_number' => self::SERIAL,
            'status_id' => 3,
            'personal_id' => '123456789',
            'comment' => 'אושר חלקית בשל חוסר במלאי',
            'updated_at' => (string) Booking::where('serial_number', self::SERIAL)->firstOrFail()->statusSince()->getTimestamp(),
        ]], $sent);
    }

    public function test_a_row_written_before_the_comment_existed_is_given_the_key(): void
    {
        // Today's file as a run of the previous version left it: four keys, no comment.
        $this->bucket()->put('export-json/ftp/booking-status/' . $this->statusFileName(), json_encode([
            'bookings' => [['serial_number' => 4999, 'status_id' => 3, 'personal_id' => '123456789', 'updated_at' => '1791784345']],
        ], JSON_UNESCAPED_UNICODE));

        $this->importBooking();
        $this->viceApproverApproves('הערה חדשה')->assertOk();

        app(BookingStatusSnapshotService::class)->export();

        $rows = json_decode($this->ftp()->get(self::RED_TO_BLACK . $this->statusFileName()), true)['bookings'];

        $this->assertCount(2, $rows, 'the day is cumulative: the older row stays');

        foreach ($rows as $row) {
            $this->assertArrayHasKey('comment', $row, 'every row in the file has the same keys');
        }

        $this->assertNull(collect($rows)->firstWhere('serial_number', 4999)['comment']);
        $this->assertSame('הערה חדשה', collect($rows)->firstWhere('serial_number', self::SERIAL)['comment']);
    }
}
