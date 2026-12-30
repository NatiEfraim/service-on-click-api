<?php

namespace Tests\Feature;

use App\Models\ApplicationLog;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingValue;
use App\Models\FormField;
use App\Models\OptionField;
use App\Models\SlaTarget;
use App\Models\User;
use App\Services\BookingQueryService;
use App\Services\TargetClockService;
use App\Support\AccessScope;
use Illuminate\Support\Facades\DB;

/**
 * A handling target runs from a stage until a stage of the booking type's way, for the whole type or for one sub-choice of its form (plumbing,
 * electricity ...). The rows and the overdue filter are worked out apart, so the last test holds them against each other.
 */
class StageTargetsTest extends ManagementTestCase
{
    private const BASE = '/api/bookings-approver-management';
    private const TARGETS = '/api/bookings-admin-management/targets';

    // The questions of the construction form (13): "סוג תקלה" with a question under it for each trade.
    private const ELECTRICITY = 89;
    private const STRUCTURE = 90;
    private const PLUMBING = 92;

    // The options of "מטרת נסיעה" of the car form (1).
    private const MISSION = 1;
    private const VACATION = 2;

    private int $nextSerial = 800000001;

    protected function setUp(): void
    {
        parent::setUp();

        SlaTarget::query()->delete();
    }

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    /**
     * A booking opened $openedHoursAgo hours ago that went through the statuses of $way (status => hours ago). The last one is its status now.
     *
     * @param array<int, float> $way
     */
    private function booking(int $bookingTypeId, float $openedHoursAgo, array $way = [], ?int $parked = null, array $attributes = []): Booking
    {
        $owner = (int) User::where('personal_number', self::PLAIN_USER)->value('id');
        $way = [1 => $openedHoursAgo] + $way;
        $booking = Booking::create($attributes + [
            'serial_number' => $this->nextSerial++,
            'unit_id' => 1,
            'booking_type_id' => $bookingTypeId,
            'user_id' => $owner,
            'status_id' => array_key_last($way),
            'parked_status_id' => $parked,
            'status_changed_at' => now()->subMinutes((int) round(end($way) * 60)),
            'version' => 1,
        ]);
        $booking->forceFill(['created_at' => now()->subMinutes((int) round($openedHoursAgo * 60))])->save();

        foreach ($way as $statusId => $hoursAgo) {
            $this->logEntry($booking, $statusId, $hoursAgo);
        }

        return $booking;
    }

    private function logEntry(Booking $booking, int $statusId, float $hoursAgo): void
    {
        ApplicationLog::create(['booking_id' => $booking->id, 'action_type_id' => 1, 'status_id' => $statusId, 'source' => 'external', 'user_id' => $booking->user_id, 'is_exported' => true])
            ->forceFill(['created_at' => now()->subMinutes((int) round($hoursAgo * 60))])->save();
    }

    /** The answer to a sub-choice: the question of the trade, or the option itself. */
    private function chose(Booking $booking, ?int $formFieldId, ?int $optionFieldId): Booking
    {
        BookingValue::create(['booking_id' => $booking->id, 'form_field_id' => $formFieldId ?? OptionField::findOrFail($optionFieldId)->form_field_id, 'option_field_id' => $optionFieldId]);

        return $booking;
    }

    private function target(int $bookingTypeId, float $hours, string $from = 'received', string $to = 'closed', array $choice = []): void
    {
        SlaTarget::create($choice + ['booking_type_id' => $bookingTypeId, 'from_stage' => $from, 'to_stage' => $to, 'target_hours' => $hours, 'warn_ratio' => 0.8]);
    }

    /** @return array<string, mixed> the row of the booking in the calls list */
    private function row(Booking $booking, string $personalNumber = self::ADMIN): array
    {
        return $this->as($personalNumber)->getJson(self::BASE . "/bookings?ids={$booking->serial_number}")->assertOk()->json('data.0');
    }

    /** @return array<int, int> the serial numbers of the overdue view */
    private function overdueList(): array
    {
        return collect($this->as(self::ADMIN)->getJson(self::BASE . '/bookings?overdue=1&per_page=100')->assertOk()->json('data'))->pluck('serial_number')->sort()->values()->all();
    }

    //----------------------------- From a stage until a stage ---------------//

    public function test_a_target_without_stages_runs_from_the_opening_until_the_closing_as_before(): void
    {
        $this->target(1, 24);

        $late = $this->booking(1, 30, [3 => 2]);
        $inTime = $this->booking(1, 20);
        $closed = $this->booking(1, 90, [3 => 60, 5 => 40]);

        $row = $this->row($late);
        $this->assertTrue($row['overdue']);
        $this->assertEquals(24, $row['target_hours']);
        $this->assertEquals(['from_stage' => 'received', 'to_stage' => 'closed', 'choice_label' => null, 'target_hours' => 24, 'warn_ratio' => 0.8, 'elapsed_hours' => 30], $row['target']);

        $this->assertFalse($this->row($inTime)['overdue']);
        $this->assertSame([null, false, null], [$this->row($closed)['target_hours'], $this->row($closed)['overdue'], $this->row($closed)['target']]);
        $this->assertSame([$late->serial_number], $this->overdueList());
    }

    public function test_a_target_until_the_final_answer_stops_when_it_is_given(): void
    {
        $this->target(1, 24, 'received', 'realization');

        $waits = $this->booking(1, 30);
        $answered = $this->booking(1, 90, [3 => 80]);

        $this->assertTrue($this->row($waits)['overdue']);
        $this->assertNull($this->row($answered)['target']);
        $this->assertSame([$waits->serial_number], $this->overdueList());
    }

    public function test_a_row_tells_whether_its_domain_has_a_target_at_all(): void
    {
        $this->target(1, 24, 'received', 'realization');

        $this->assertSame([true, null], [$this->row($answered = $this->booking(1, 90, [3 => 80]))['has_targets'], $this->row($answered)['target']], 'the domain has a target, but none for the stage the booking is in');
        $this->assertSame([false, null], [$this->row($other = $this->booking(2, 90))['has_targets'], $this->row($other)['target']]);
    }

    public function test_a_target_of_the_realization_starts_with_the_approval_and_not_with_the_opening(): void
    {
        $this->target(1, 24, 'realization', 'closed');

        $approvedLongAgo = $this->booking(1, 200, [3 => 30]);
        $approvedNow = $this->booking(1, 200, [3 => 5]);
        $waits = $this->booking(1, 200);

        $this->assertSame([true, 30.0], [$this->row($approvedLongAgo)['overdue'], (float) $this->row($approvedLongAgo)['target']['elapsed_hours']]);
        $this->assertSame([false, 5.0], [$this->row($approvedNow)['overdue'], (float) $this->row($approvedNow)['target']['elapsed_hours']]);
        $this->assertNull($this->row($waits)['target']);
        $this->assertSame([$approvedLongAgo->serial_number], $this->overdueList());
    }

    public function test_the_stage_of_the_officer_has_its_own_target_and_a_wait_does_not_stop_it(): void
    {
        $this->target(8, 24, 'received', 'approver');
        $this->target(8, 48, 'approver', 'realization');

        $waitsAtTheOfficer = $this->booking(8, 30, [19 => 20], 1);
        $waitsAtTheFinalAnswer = $this->booking(8, 90, [17 => 60, 19 => 10], 17);
        $justPassedOn = $this->booking(8, 90, [17 => 3]);

        $this->assertSame(['received', 'approver', true], [$this->row($waitsAtTheOfficer)['target']['from_stage'], $this->row($waitsAtTheOfficer)['target']['to_stage'], $this->row($waitsAtTheOfficer)['overdue']]);
        $this->assertSame([60.0, true], [(float) $this->row($waitsAtTheFinalAnswer)['target']['elapsed_hours'], $this->row($waitsAtTheFinalAnswer)['overdue']]);
        $this->assertSame([3.0, false], [(float) $this->row($justPassedOn)['target']['elapsed_hours'], $this->row($justPassedOn)['overdue']]);
        $this->assertSame([$waitsAtTheOfficer->serial_number, $waitsAtTheFinalAnswer->serial_number], $this->overdueList());
    }

    public function test_a_booking_that_came_back_to_a_stage_starts_it_again(): void
    {
        $this->target(8, 24, 'approver', 'realization');

        // Passed on 90 hours ago, back at the officer 50 hours ago, passed on again 10 hours ago.
        $booking = $this->booking(8, 100, [17 => 90]);
        $this->logEntry($booking, 1, 50);
        $this->logEntry($booking, 18, 10);
        $booking->forceFill(['status_id' => 18])->save();

        $this->assertSame([10.0, false], [(float) $this->row($booking)['target']['elapsed_hours'], $this->row($booking)['overdue']]);
        $this->assertSame([], $this->overdueList());
    }

    public function test_a_request_to_cancel_an_approved_booking_does_not_start_the_target_of_the_answer_again(): void
    {
        $this->target(11, 24, 'received', 'realization');
        $this->target(11, 100, 'realization', 'closed');

        $booking = $this->booking(11, 200, [3 => 90, 20 => 5], 3);

        $row = $this->row($booking);
        $this->assertSame(['realization', 90.0, false], [$row['target']['from_stage'], (float) $row['target']['elapsed_hours'], $row['overdue']]);
        $this->assertSame([], $this->overdueList());
    }

    public function test_without_a_log_the_time_of_the_last_change_counts(): void
    {
        $this->target(1, 24, 'realization', 'closed');
        $booking = $this->booking(1, 200, [3 => 30]);
        ApplicationLog::query()->where('booking_id', $booking->id)->delete();

        $this->assertSame([30.0, true], [(float) $this->row($booking)['target']['elapsed_hours'], $this->row($booking)['overdue']]);
        $this->assertSame([$booking->serial_number], $this->overdueList());
    }

    public function test_of_several_running_targets_the_one_that_used_most_of_its_time_is_shown(): void
    {
        $this->target(1, 100);
        $this->target(1, 24, 'received', 'realization');

        // 30 of 24 hours, against 30 of 100.
        $this->assertSame(['realization', true], [$this->row($waits = $this->booking(1, 30))['target']['to_stage'], $this->row($waits)['overdue']]);
        // After the answer only the long one runs.
        $this->assertSame(['closed', false], [$this->row($approved = $this->booking(1, 30, [3 => 2]))['target']['to_stage'], $this->row($approved)['overdue']]);
        // Late by the long one alone.
        $this->assertTrue($this->row($this->booking(1, 130, [3 => 110]))['overdue']);
        $this->assertCount(2, $this->overdueList());
    }

    //----------------------------- By sub-choice ----------------------------//

    public function test_the_target_of_a_sub_choice_comes_before_the_one_of_the_domain_longer_or_shorter(): void
    {
        $this->target(13, 48);
        $this->target(13, 6, choice: ['form_field_id' => self::PLUMBING]);
        $this->target(13, 100, choice: ['form_field_id' => self::ELECTRICITY]);

        $plumbing = $this->chose($this->booking(13, 10), self::PLUMBING, 231);
        $electricity = $this->chose($this->booking(13, 60), self::ELECTRICITY, 214);
        $structure = $this->chose($this->booking(13, 60), self::STRUCTURE, 218);

        $this->assertSame([6.0, 'אינסטלציה', true], [(float) $this->row($plumbing)['target_hours'], $this->row($plumbing)['target']['choice_label'], $this->row($plumbing)['overdue']]);
        $this->assertSame([100.0, 'חשמל', false], [(float) $this->row($electricity)['target_hours'], $this->row($electricity)['target']['choice_label'], $this->row($electricity)['overdue']]);
        $this->assertSame([48.0, null, true], [(float) $this->row($structure)['target_hours'], $this->row($structure)['target']['choice_label'], $this->row($structure)['overdue']]);
        $this->assertSame([$plumbing->serial_number, $structure->serial_number], $this->overdueList());
    }

    public function test_a_question_with_options_of_its_own_is_divided_by_them(): void
    {
        $this->target(1, 10, choice: ['option_field_id' => self::MISSION]);

        $mission = $this->chose($this->booking(1, 20), null, self::MISSION);
        $vacation = $this->chose($this->booking(1, 20), null, self::VACATION);

        $this->assertSame([10.0, true], [(float) $this->row($mission)['target_hours'], $this->row($mission)['overdue']]);
        $this->assertNull($this->row($vacation)['target'], 'only the mission has a target');
        $this->assertSame([$mission->serial_number], $this->overdueList());
    }

    public function test_a_deep_answer_belongs_to_the_question_above_it(): void
    {
        // Men's equipment (3): ביגוד (35) has questions of its own - the shirt (38) is one of them.
        $this->target(3, 10, choice: ['form_field_id' => 35]);

        $shirt = $this->chose($this->booking(3, 20), 38, 22);
        $shoes = $this->chose($this->booking(3, 20), 41, 44);

        $this->assertSame(['ביגוד', true], [$this->row($shirt)['target']['choice_label'], $this->row($shirt)['overdue']]);
        $this->assertNull($this->row($shoes)['target']);
        $this->assertSame([$shirt->serial_number], $this->overdueList());
    }

    public function test_the_same_choice_in_the_form_of_another_unit_has_the_same_target(): void
    {
        $this->target(13, 6, choice: ['form_field_id' => self::PLUMBING]);

        $question = FormField::findOrFail(86)->replicate(['uuid'])->fill(['unit_id' => 2]);
        $question->forceFill(['id' => 6001, 'uuid' => (string) \Illuminate\Support\Str::uuid()])->save();
        $plumbing = FormField::findOrFail(self::PLUMBING)->replicate(['uuid'])->fill(['unit_id' => 2, 'form_field_id' => 6001]);
        $plumbing->forceFill(['id' => 6002, 'uuid' => (string) \Illuminate\Support\Str::uuid()])->save();

        $booking = $this->booking(13, 10, attributes: ['unit_id' => 2]);
        BookingValue::create(['booking_id' => $booking->id, 'form_field_id' => 6002]);

        $this->assertSame([6.0, true], [(float) $this->row($booking, self::SUPER_ADMIN)['target_hours'], $this->row($booking, self::SUPER_ADMIN)['overdue']]);
        // And the window offers the trade once, not once per unit.
        $labels = collect($this->as(self::SUPER_ADMIN)->getJson(self::TARGETS . '/13')->json('data.questions.0.choices'))->pluck('label');
        $this->assertSame($labels->unique()->values()->all(), $labels->all());
    }

    //----------------------------- The window of the commander --------------//

    public function test_the_window_gets_the_stages_the_sub_choices_and_the_targets_of_the_domain(): void
    {
        $this->target(13, 48);
        $this->target(13, 6, 'received', 'realization', ['form_field_id' => self::PLUMBING]);

        $construction = $this->as(self::ADMIN)->getJson(self::TARGETS . '/13')->assertOk()->json('data');

        $this->assertSame([['received', 'realization'], ['realization', 'closed']], [$construction['from_stages'], $construction['to_stages']]);
        $this->assertSame('סוג תקלה', $construction['questions'][0]['label']);
        $this->assertSame(['חשמל', 'בינוי', 'מיזוג', 'אינסטלציה'], array_column($construction['questions'][0]['choices'], 'label'));
        $this->assertSame([self::ELECTRICITY, null], [$construction['questions'][0]['choices'][0]['form_field_id'], $construction['questions'][0]['choices'][0]['option_field_id']]);
        $this->assertEquals([['realization', 'אינסטלציה', 6], ['closed', null, 48]], array_map(fn (array $target): array => [$target['to_stage'], $target['choice_label'], $target['target_hours']], $construction['targets']));

        $transport = $this->as(self::ADMIN)->getJson(self::TARGETS . '/8')->assertOk()->json('data');
        $this->assertSame([['received', 'approver', 'realization'], ['approver', 'realization', 'closed']], [$transport['from_stages'], $transport['to_stages']]);
        // The field the application fills in with the officer's name is no question of the requester.
        $this->assertNotContains('בחירת רמ"ד תו"ב', array_column($transport['questions'], 'label'));

        $cars = $this->as(self::ADMIN)->getJson(self::TARGETS . '/1')->assertOk()->json('data.questions');
        $this->assertSame([['label' => 'מטרת נסיעה', 'choices' => [
            ['form_field_id' => null, 'option_field_id' => self::MISSION, 'label' => 'משימה'],
            ['form_field_id' => null, 'option_field_id' => self::VACATION, 'label' => 'נופש קבע'],
        ]]], $cars);
    }

    public function test_the_targets_of_a_range_are_saved_together_and_those_left_out_are_removed(): void
    {
        $save = fn (array $body): array => $this->as(self::ADMIN)->putJson(self::TARGETS, $body + ['booking_type_id' => 13, 'from_stage' => 'received', 'to_stage' => 'realization', 'warn_ratio' => 0.7])->assertOk()->json('data');
        $saved = fn (): array => SlaTarget::query()->where('booking_type_id', 13)->orderBy('id')->get()->map(fn (SlaTarget $target): array => [$target->to_stage, $target->form_field_id, $target->target_hours, $target->warn_ratio])->all();

        $save(['target_hours' => 24, 'choices' => [['form_field_id' => self::PLUMBING, 'target_hours' => 6], ['form_field_id' => self::ELECTRICITY, 'target_hours' => 12]]]);
        $this->assertSame([['realization', null, 24.0, 0.7], ['realization', self::PLUMBING, 6.0, 0.7], ['realization', self::ELECTRICITY, 12.0, 0.7]], $saved());

        // Another range of the same domain stands beside it.
        $save(['to_stage' => 'closed', 'target_hours' => 72]);
        $this->assertCount(4, $saved());

        // Without "choices" (the page before this change) only the target of the domain is touched.
        $save(['target_hours' => 30]);
        $this->assertSame([30.0, 6.0, 12.0], array_column(array_slice($saved(), 0, 3), 2));

        // With it, what is not in the list goes; the domain itself may have no target.
        $answer = $save(['target_hours' => null, 'choices' => [['form_field_id' => self::PLUMBING, 'target_hours' => 8]]]);
        $this->assertSame([['realization', self::PLUMBING, 8.0, 0.7], ['closed', null, 72.0, 0.7]], $saved());
        $this->assertCount(2, $answer['targets']);
    }

    public function test_every_change_is_written_to_the_audit_with_its_stages_and_its_choice_and_no_change_is_not(): void
    {
        $body = ['booking_type_id' => 13, 'from_stage' => 'received', 'to_stage' => 'realization', 'target_hours' => 24, 'choices' => [['form_field_id' => self::PLUMBING, 'target_hours' => 6]]];
        $rows = fn (): array => AuditLog::query()->where('entity_type', 'sla_target')->orderBy('id')->get()->map(fn (AuditLog $row): array => [$row->action, $row->before, $row->after])->all();

        $this->as(self::ADMIN)->putJson(self::TARGETS, $body)->assertOk();
        $about = fn (?string $choice, float $hours): array => ['from_stage' => 'received', 'to_stage' => 'realization', 'choice' => $choice, 'target_hours' => $hours, 'warn_ratio' => 0.8];
        $this->assertEquals([['config.sla_target.set', null, $about(null, 24)], ['config.sla_target.set', null, $about('אינסטלציה', 6)]], $rows());

        $this->as(self::ADMIN)->putJson(self::TARGETS, $body)->assertOk();
        $this->assertCount(2, $rows());

        $this->as(self::ADMIN)->putJson(self::TARGETS, ['choices' => []] + $body)->assertOk();
        $this->assertEquals(['config.sla_target.remove', $about('אינסטלציה', 6), null], $rows()[2]);
    }

    public function test_a_wrong_range_or_a_choice_of_another_form_is_refused_and_nothing_is_saved(): void
    {
        $refused = fn (array $body) => $this->as(self::ADMIN)->putJson(self::TARGETS, $body + ['booking_type_id' => 13, 'target_hours' => 24])->assertUnprocessable();

        $refused(['from_stage' => 'realization', 'to_stage' => 'realization']);
        $refused(['from_stage' => 'closed', 'to_stage' => 'closed']);
        $refused(['from_stage' => 'control_officer', 'to_stage' => 'closed']);
        $refused(['from_stage' => 'received', 'to_stage' => 'approver']);
        $refused(['from_stage' => 'received', 'to_stage' => 'nowhere']);
        $refused(['choices' => [['form_field_id' => 35, 'target_hours' => 5]]]);
        $refused(['choices' => [['form_field_id' => self::PLUMBING, 'option_field_id' => 231, 'target_hours' => 5]]]);
        $refused(['choices' => [['form_field_id' => self::PLUMBING, 'target_hours' => 0.5]]]);
        $refused(['choices' => [['form_field_id' => self::PLUMBING, 'target_hours' => 24 * 181]]]);
        $refused(['choices' => [['form_field_id' => self::PLUMBING]]]);
        $refused(['choices' => 'all']);

        $this->assertSame(0, SlaTarget::query()->count());

        // The window is the commander's: the approver sees the targets on the page of the domain.
        $this->as(self::APPROVER)->getJson(self::TARGETS . '/13')->assertForbidden();
        $onlyCars = User::factory()->create(['personal_number' => '1000098', 'unit_id' => 1]);
        $onlyCars->assignRole('admin');
        $onlyCars->givePermissionTo('admin_1');
        $this->as('1000098')->getJson(self::TARGETS . '/13')->assertForbidden();
        $this->as('1000098')->getJson(self::TARGETS . '/1')->assertOk();
    }

    public function test_the_page_of_the_domain_shows_its_targets_to_the_approver_and_counts_by_them(): void
    {
        $this->target(13, 24, 'received', 'realization');
        $this->target(13, 6, 'received', 'realization', ['form_field_id' => self::PLUMBING]);
        $before = $this->as(self::APPROVER)->getJson(self::BASE . '/domain-dashboard?types=13')->assertOk()->json('data');

        $this->chose($this->booking(13, 10), self::PLUMBING, 231);
        $this->booking(13, 90, [3 => 2]);

        $data = $this->as(self::APPROVER)->getJson(self::BASE . '/domain-dashboard?types=13')->assertOk()->json('data');

        $this->assertNull($data['target'], 'no target from the opening until the closing');
        $this->assertSame(['received', 'realization', null], [$data['targets'][0]['from_stage'], $data['targets'][0]['to_stage'], $data['targets'][0]['choice_label']]);
        $this->assertSame('אינסטלציה', $data['targets'][1]['choice_label']);
        $this->assertSame($before['totals']['overdue'] + 1, $data['totals']['overdue']);

        $stages = collect($data['stages'])->keyBy('stage');
        $this->assertNotNull($stages['approver']['breached_open']);
        $this->assertNull($stages['realization']['breached_open'], 'no target covers the realization');

        // The tiles of the main screen and the statistics count the same bookings.
        $home = collect($this->as(self::ADMIN)->getJson('/api/bookings-admin-management/home')->assertOk()->json('data.domains'))->firstWhere('booking_type_id', 13);
        $statistics = collect($this->as(self::ADMIN)->getJson(self::BASE . '/statistics')->assertOk()->json('data.booking_types'))->firstWhere('booking_type_id', 13);
        $this->assertSame([$data['totals']['overdue'], $data['totals']['overdue']], [$home['overdue'], $statistics['overdue']]);
        $this->assertNull($home['target_hours']);
    }

    //----------------------------- The filter and the rows ------------------//

    public function test_the_overdue_filter_finds_exactly_the_rows_that_say_overdue(): void
    {
        $this->target(1, 40);
        $this->target(1, 20, 'received', 'realization');
        $this->target(1, 15, 'realization', 'closed', ['option_field_id' => self::MISSION]);
        $this->target(8, 30, 'received', 'approver');
        $this->target(8, 25, 'approver', 'realization');
        $this->target(8, 60, 'approver', 'closed');
        $this->target(10, 50, 'received', 'realization');
        $this->target(13, 48);
        $this->target(13, 6, choice: ['form_field_id' => self::PLUMBING]);
        $this->target(13, 100, choice: ['form_field_id' => self::ELECTRICITY]);
        $this->target(13, 12, 'realization', 'closed', ['form_field_id' => self::STRUCTURE]);

        mt_srand(20261230);
        $ways = [
            1 => [[], [3], [15], [15, 3], [3, 5], [4]],
            8 => [[], [17], [18, 3], [17, 3, 7], [19], [17, 9], [17, 19], [3]],
            10 => [[], [17], [17, 19], [17, 3], [17, 3, 20], [20]],
            13 => [[], [19], [3], [3, 5]],
        ];

        foreach (range(1, 90) as $ignored) {
            $typeId = array_rand($ways);
            $way = $ways[$typeId][array_rand($ways[$typeId])];
            $hours = $opened = mt_rand(10, 1500) / 10;
            $entered = [];

            foreach ($way as $statusId) {
                $entered[$statusId] = $hours = $hours * mt_rand(10, 95) / 100;
            }

            $last = end($way) ?: 1;
            $before = count($way) > 1 ? $way[count($way) - 2] : 1;
            $booking = $this->booking($typeId, $opened, $entered, in_array($last, [8, 9, 10, 19, 20], true) ? $before : null);

            match (true) {
                $typeId === 1 => $this->chose($booking, null, mt_rand(self::MISSION, self::VACATION)),
                $typeId === 13 && mt_rand(0, 3) > 0 => $this->chose($booking, [self::ELECTRICITY, self::STRUCTURE, self::PLUMBING][mt_rand(0, 2)], null),
                default => null,
            };
        }

        $bookings = Booking::query()->where('serial_number', '>=', 800000001)->get();
        $scope = new AccessScope(User::where('personal_number', self::SUPER_ADMIN)->firstOrFail());
        $rows = app(BookingQueryService::class)->rows($bookings, $scope);
        $late = $rows->where('overdue', true)->pluck('serial_number')->sort()->values()->all();

        $filtered = function (bool $overdue): array {
            $query = Booking::query()->where('serial_number', '>=', 800000001);
            app(TargetClockService::class)->limitToOverdue($query, $overdue);

            return $query->orderBy('serial_number')->pluck('serial_number')->all();
        };

        $this->assertGreaterThan(15, count($late));
        $this->assertSame($late, $filtered(true));
        $this->assertSame($rows->where('overdue', false)->pluck('serial_number')->sort()->values()->all(), $filtered(false));

        // A page takes a fixed number of queries, whatever its length.
        $count = function (int $rows) use ($bookings, $scope): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(BookingQueryService::class)->rows($bookings->take($rows), $scope);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->assertLessThanOrEqual($count(45) + 1, $count(90));
    }
}
