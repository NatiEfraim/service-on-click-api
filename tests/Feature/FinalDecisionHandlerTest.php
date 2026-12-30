<?php

namespace Tests\Feature;

use App\Enums\ActionTypeEnum;
use App\Enums\RoleEnum;
use App\Models\Booking;
use App\Models\User;
use App\Models\ViceApproverHasBooking;
use App\Services\ImportApplicationLogService;
use App\Services\ImportBookingService;
use Illuminate\Support\Facades\DB;

/**
 * Who handled a booking, now that the vice approver gives the final answer (3, 4) as well: written down when the answer is given here and when it
 * is read from the application's log, and shown by the newest answer. And the texts of the answers, which name no role any more.
 */
class FinalDecisionHandlerTest extends HatchTestCase
{
    private const SERIAL = 5301;
    private const URL = '/api/bookings-approver-management/bookings/5301';
    private const VICE_ID = '123456789';
    private const APPROVER_ID = '323456789';

    protected function setUp(): void
    {
        parent::setUp();

        User::where('personal_number', self::APPROVER)->update(['personal_id' => self::APPROVER_ID]);
    }

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function person(string $personalNumber): User
    {
        return User::where('personal_number', $personalNumber)->firstOrFail();
    }

    private function booking(): Booking
    {
        return Booking::where('serial_number', self::SERIAL)->firstOrFail();
    }

    /** The booking file and the log file of one round of the application. @param array<int, array{0: int, 1: string, 2: int, 3: int}> $answers action type, ID number, minutes ago, status */
    private function applicationSends(int $statusId, array $answers): void
    {
        $this->putBookingFile([$this->foodBooking(self::SERIAL)]);
        app(ImportBookingService::class)->importFromBucket(sync: true);
        $this->putBookingFile([$this->changeRecord(self::SERIAL, $statusId, now()->subMinutes(1)->getTimestamp())]);
        app(ImportBookingService::class)->importFromBucket(sync: true);
        $this->sendsLog($answers);
    }

    private function sendsLog(array $answers): void
    {
        $this->putLogFile(array_map(fn (array $answer): array => $this->logRecord(self::SERIAL, $answer[0], $answer[1], now()->subMinutes($answer[2])->getTimestamp(), $answer[3]), $answers));
        app(ImportApplicationLogService::class)->importFromBucket(sync: true);
    }

    /** @return array<int, array{0: string, 1: bool}> who answered (personal number) and how, by the order of the rows */
    private function handlers(): array
    {
        return ViceApproverHasBooking::query()->where('booking_id', $this->booking()->id)->orderBy('id')->get()
            ->map(fn (ViceApproverHasBooking $row): array => [$row->user->personal_number, (bool) $row->approved_by_vice_approver])
            ->all();
    }

    public function test_a_final_approval_given_in_the_application_is_remembered_with_its_own_time(): void
    {
        $this->applicationSends(3, [[ActionTypeEnum::APPROVE_BOOKING->value, self::VICE_ID, 30, 3]]);

        $this->assertSame([[self::VICE_APPROVER, true]], $this->handlers());
        $row = ViceApproverHasBooking::query()->firstOrFail();
        $this->assertEqualsWithDelta(now()->subMinutes(30)->getTimestamp(), $row->updated_at->getTimestamp(), 5, 'the time of the answer, not of the file');

        // The same file again adds nothing.
        $this->sendsLog([[ActionTypeEnum::APPROVE_BOOKING->value, self::VICE_ID, 30, 3]]);
        $this->assertCount(1, $this->handlers());

        // The booking says who handled it.
        $this->assertSame($this->person(self::VICE_APPROVER)->full_name, $this->as(self::APPROVER)->getJson(self::URL)->assertOk()->json('data.vice_approver.full_name'));
    }

    public function test_a_final_rejection_given_in_the_application_is_remembered_as_one(): void
    {
        $this->applicationSends(4, [[ActionTypeEnum::REJECT_BOOKING->value, self::VICE_ID, 30, 4]]);

        $this->assertSame([[self::VICE_APPROVER, false]], $this->handlers());
    }

    public function test_the_answer_of_an_approver_and_moves_that_are_no_answer_leave_no_handler(): void
    {
        $this->applicationSends(5, [
            [ActionTypeEnum::MOVE_TO_WAITING_EXTERNAL_PARTY->value, self::VICE_ID, 50, 19],
            [ActionTypeEnum::APPROVE_BOOKING->value, self::APPROVER_ID, 40, 3],
            [ActionTypeEnum::COMPLETE_BOOKING->value, self::VICE_ID, 30, 5],
        ]);

        $this->assertSame([], $this->handlers());
    }

    public function test_a_person_who_is_vice_approver_and_approver_of_the_type_answers_as_the_approver(): void
    {
        $this->person(self::VICE_APPROVER)->givePermissionTo('approver_11');

        $this->applicationSends(3, [[ActionTypeEnum::APPROVE_BOOKING->value, self::VICE_ID, 30, 3]]);

        $this->assertSame([], $this->handlers());
    }

    public function test_an_older_answer_that_arrives_late_does_not_replace_a_newer_one(): void
    {
        $this->applicationSends(4, [[ActionTypeEnum::REJECT_BOOKING->value, self::VICE_ID, 10, 4]]);
        $this->sendsLog([[ActionTypeEnum::APPROVE_BOOKING->value, self::VICE_ID, 45, 3]]);

        $this->assertSame([[self::VICE_APPROVER, false]], $this->handlers());
    }

    public function test_the_handler_shown_is_whoever_answered_last(): void
    {
        $second = $this->createPerson('1000044', RoleEnum::VICE_APPROVER, ['personal_id' => '423456789', 'full_name' => 'מש"ק נוסף לדוגמה']);

        // The first passed it on in the route before (15); the second approved it finally, and the answer of the first arrives in the file after it.
        $this->applicationSends(3, [
            [ActionTypeEnum::APPROVE_BOOKING->value, '423456789', 20, 3],
            [ActionTypeEnum::VICE_APPROVER_PROCESSING_BOOKING->value, self::VICE_ID, 60, 15],
        ]);

        $this->assertEqualsCanonicalizing([['1000044', true], [self::VICE_APPROVER, true]], $this->handlers());
        $this->assertSame($second->full_name, $this->as(self::ADMIN)->getJson(self::URL)->assertOk()->json('data.vice_approver.full_name'));

        // A row that was taken back is not the handler.
        ViceApproverHasBooking::query()->where('user_id', $second->id)->update(['is_deleted' => true]);
        $this->assertSame($this->person(self::VICE_APPROVER)->full_name, $this->as(self::ADMIN)->getJson(self::URL)->assertOk()->json('data.vice_approver.full_name'));
    }

    public function test_the_answers_are_described_without_a_role_on_a_server_that_only_runs_the_migrations(): void
    {
        $before = [
            4 => 'מפקד תחום אישר את ההזמנה', 5 => 'מפקד תחום דחה את ההזמנה',
            6 => 'מפקד תחום סגר את ההזמנה לאחר שהטיפול בה הסתיים', 7 => 'מפקד תחום ביטל את ההזמנה',
        ];
        $now = [
            4 => 'ההזמנה אושרה סופית', 5 => 'ההזמנה נדחתה סופית',
            6 => 'ההזמנה נסגרה לאחר שהטיפול בה הסתיים', 7 => 'ההזמנה בוטלה ע"י גורם מאשר',
        ];
        $texts = fn (): array => DB::table('action_types')->whereIn('id', [4, 5, 6, 7])->orderBy('id')->pluck('description', 'id')->all();
        $others = fn (): array => DB::table('action_types')->whereNotIn('id', [4, 5, 6, 7])->orderBy('id')->get()->all();

        $this->assertSame($now, $texts(), 'a new database has them from the seeder');
        $rest = $others();

        $migration = require database_path('migrations/2026_12_30_100000_texts_of_the_final_decision_without_a_role.php');
        $migration->down();
        $this->assertSame($before, $texts());
        $migration->up();
        $migration->up();
        $this->assertSame($now, $texts());
        $this->assertEquals($rest, $others(), 'no other row is touched');
    }
}
