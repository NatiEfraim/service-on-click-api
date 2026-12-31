<?php

namespace Tests\Feature;

use App\Enums\SystemReferenceEnum;
use App\Models\Booking;
use App\Models\BookingValue;
use App\Models\SyncFile;
use App\Models\User;
use Carbon\Carbon;

/**
 * A correction made here moves the very date and time the mobile app validates when the booking is made, so the
 * rules of the type hold for it too: how far ahead the booking has to be - counted to the moment it starts, not to
 * the end of the day it falls on - and, for a car, the service hours.
 *
 * (Car fields 2-5 are the start and end date and time, 9 and 10 the supply of an in-unit food booking.)
 */
class BookingRulesOnEditTest extends ManagementTestCase
{
    private const SERIAL = 810000001;

    private const CAR = 1;
    private const CAR_START_DATE = '2';
    private const CAR_START_TIME = '3';
    private const CAR_END_DATE = '4';
    private const CAR_END_TIME = '5';

    private const IN_UNIT_FOOD = 11;
    private const FOOD_DATE = '9';
    private const FOOD_TIME = '10';

    protected function setUp(): void
    {
        parent::setUp();

        // A fixed afternoon on the clock the booking is made on, so "72 hours from now" is one exact moment and
        // lands inside the service hours three days later rather than somewhere two hours off.
        $this->travelTo(Carbon::parse('2027-03-10 13:00:00', $this->timezone()));
    }

    /** The clock the dates and times of a booking are on, while the application itself runs in UTC. */
    private function timezone(): string
    {
        return (string) (config('app.export_report.timezone') ?: 'Asia/Jerusalem');
    }

    /** A booking of the type at the approver's stage, with the values the correction will move. */
    private function booking(int $bookingTypeId, array $values): Booking
    {
        $booking = Booking::create([
            'serial_number' => self::SERIAL,
            'unit_id' => 1,
            'booking_type_id' => $bookingTypeId,
            'user_id' => User::where('personal_number', self::PLAIN_USER)->value('id'),
            'status_id' => 15,
            'ext_status_id' => 15,
            'status_source' => 'external',
            'status_changed_at' => now(),
            'version' => 1,
        ]);

        foreach ($values as $fieldId => $value) {
            BookingValue::create(['booking_id' => $booking->id, 'form_field_id' => (int) $fieldId, 'value' => $value]);
        }

        return $booking;
    }

    /** The approver - whose turn it is at status 15 - corrects the booking. */
    private function correct(array $values, int $version = 1)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber(self::APPROVER)
            ->putJson('/api/bookings-approver-management/bookings/' . self::SERIAL . '/values', ['values' => $values, 'version' => $version]);
    }

    /** The advance notice the type asks for, in hours, read where the application reads it. The setting itself is in days. */
    private function advanceHours(int $bookingTypeId, SystemReferenceEnum $reference): int
    {
        return $reference->noticeHours(SystemReferenceEnum::getSystemReferenceValue(
            bookingTypeId: $bookingTypeId,
            systemReferenceId: $reference->getSystemReferenceId(),
        )) ?? 0;
    }

    /** @return array{0: string, 1: string} The hours the cars go out and come back, as "HH:MM". */
    private function carServiceHours(): array
    {
        $hours = SystemReferenceEnum::getSystemReferenceValue(
            bookingTypeId: self::CAR,
            systemReferenceId: SystemReferenceEnum::CAR_SERVICE_HOURS->getSystemReferenceId(),
        );

        return [substr((string) ($hours['start_time'] ?? ''), 0, 5), substr((string) ($hours['end_time'] ?? ''), 0, 5)];
    }

    private function storedValue(int $bookingId, int $fieldId): ?string
    {
        return BookingValue::query()->where('booking_id', $bookingId)->where('form_field_id', $fieldId)->value('value');
    }

    //----------------------------- The advance notice ------------------------//

    public function test_a_car_moved_closer_than_the_rule_allows_is_refused_and_nothing_is_saved(): void
    {
        $hours = $this->advanceHours(self::CAR, SystemReferenceEnum::CAR_RESTRICTIONS);
        [$opens] = $this->carServiceHours();
        $far = now()->addDays(20)->toDateString();
        $booking = $this->booking(self::CAR, [self::CAR_START_DATE => $far, self::CAR_START_TIME => $opens]);

        // Today is not a date that has passed, so the check that has always been here lets it through.
        $this->correct([self::CAR_START_DATE => now()->toDateString()])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'יש להזמין רכב לפחות 2 ימים מראש');

        $this->assertSame($far, $this->storedValue($booking->id, 2), 'the date stayed');
        $this->assertSame(1, Booking::where('serial_number', self::SERIAL)->value('version'), 'and so did the booking');
        $this->assertSame(0, SyncFile::query()->where('kind', SyncFile::KIND_BOOKING_VALUES)->count(), 'nothing went out to the app');
    }

    public function test_the_advance_notice_is_counted_to_the_start_time_and_not_to_the_end_of_the_day(): void
    {
        $hours = $this->advanceHours(self::CAR, SystemReferenceEnum::CAR_RESTRICTIONS);
        [$opens, $closes] = $this->carServiceHours();
        $this->booking(self::CAR, [self::CAR_START_DATE => now()->addDays(20)->toDateString(), self::CAR_START_TIME => $opens]);

        // On the clock the booking is made on, so the date and the hour are the ones a person would pick.
        $earliest = now()->addHours($hours)->setTimezone($this->timezone());
        $day = $earliest->toDateString();
        $tooEarly = $earliest->copy()->subHour()->format('H:i');
        $onTime = $earliest->format('H:i');

        // The day itself is far enough that its end clears the rule: only the hour of the day decides here.
        $this->assertTrue(Carbon::parse("{$day} 23:59", $this->timezone())->greaterThan($earliest), 'the end of that day clears the rule');
        $this->assertTrue($tooEarly >= $opens && $onTime <= $closes, 'both hours are inside the service hours');

        $this->correct([self::CAR_START_DATE => $day, self::CAR_START_TIME => $tooEarly])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'יש להזמין רכב לפחות 2 ימים מראש');

        // An hour later - the moment the rule allows - the very same correction goes through.
        $this->correct([self::CAR_START_DATE => $day, self::CAR_START_TIME => $onTime])->assertOk();
    }

    public function test_an_in_unit_food_supply_moved_closer_than_the_rule_allows_is_refused(): void
    {
        $hours = $this->advanceHours(self::IN_UNIT_FOOD, SystemReferenceEnum::IN_UNIT_FOOD_RESTRICTIONS);
        $this->booking(self::IN_UNIT_FOOD, [self::FOOD_DATE => now()->addDays(20)->toDateString(), self::FOOD_TIME => '09:00']);

        $this->correct([self::FOOD_DATE => now()->toDateString()])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'יש להזמין מראש לפחות 2 ימים');
    }

    //----------------------------- The service hours -------------------------//

    public function test_a_car_time_outside_the_service_hours_is_refused_at_either_end(): void
    {
        [$opens, $closes] = $this->carServiceHours();
        $far = now()->addDays(20)->toDateString();
        $this->booking(self::CAR, [
            self::CAR_START_DATE => $far, self::CAR_START_TIME => $opens,
            self::CAR_END_DATE => $far, self::CAR_END_TIME => $closes,
        ]);

        $message = "שעת ההתחלה/הסיום חייבת להיות בין {$opens} ל-{$closes}";

        $this->correct([self::CAR_START_TIME => Carbon::createFromFormat('H:i', $opens)->subMinute()->format('H:i')])
            ->assertUnprocessable()->assertJsonPath('message', $message);

        $this->correct([self::CAR_END_TIME => Carbon::createFromFormat('H:i', $closes)->addMinute()->format('H:i')])
            ->assertUnprocessable()->assertJsonPath('message', $message);
    }

    public function test_the_edges_of_the_service_hours_are_allowed(): void
    {
        [$opens, $closes] = $this->carServiceHours();
        $far = now()->addDays(20)->toDateString();
        $this->booking(self::CAR, [
            self::CAR_START_DATE => $far, self::CAR_START_TIME => '12:00',
            self::CAR_END_DATE => $far, self::CAR_END_TIME => '12:30',
        ]);

        $this->correct([self::CAR_START_TIME => $opens])->assertOk();
        $this->correct([self::CAR_END_TIME => $closes], version: 2)->assertOk();
    }

    //----------------------------- What must keep working --------------------//

    public function test_a_correction_far_enough_ahead_still_goes_through_and_is_queued_for_the_app(): void
    {
        [$opens] = $this->carServiceHours();
        $booking = $this->booking(self::CAR, [
            self::CAR_START_DATE => now()->addDays(20)->toDateString(),
            self::CAR_START_TIME => $opens,
        ]);

        $newDate = now()->addDays(30)->toDateString();

        $this->correct([self::CAR_START_DATE => $newDate])->assertOk()->assertJsonPath('data.version', 2);

        $this->assertSame($newDate, $this->storedValue($booking->id, 2));
        $this->assertSame(1, SyncFile::query()->where('kind', SyncFile::KIND_BOOKING_VALUES)->count(), 'the app is told about it');
    }

    public function test_a_type_with_no_advance_rule_is_left_alone(): void
    {
        // The transportation booking has editable dates and times, but no advance-notice reference of its own: a
        // correction to today must still go through, or the guard would be reaching types it knows no rule for.
        $booking = $this->booking(8, ['97' => now()->addDays(20)->toDateString(), '98' => '09:00']);

        $this->correct(['97' => now()->toDateString()])->assertOk();

        $this->assertSame(now()->toDateString(), $this->storedValue($booking->id, 97));
    }
}
