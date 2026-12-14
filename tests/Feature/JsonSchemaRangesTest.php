<?php

namespace Tests\Feature;

use App\Domain\Org\OrgRules;
use App\Enums\ActionTypeEnum;
use App\Models\ApplicationLog;
use App\Models\Booking;
use App\Models\BookingType;
use App\Models\Department;
use App\Models\Unit;
use App\Services\ImportApplicationLogService;
use App\Services\ImportBookingService;
use App\Support\JsonTimestamp;
use Carbon\Carbon;
use DateTimeZone;
use Illuminate\Support\Facades\Log;

/**
 * The ranges of the b2r and r2b schemas of 2026-12-14, on this side: a created_at / updated_at comes as unix seconds or
 * as "YYYY-MM-DD HH:MM:SS" Israel time, a serial number grows up to 999,999,999, and an id - application_id included -
 * is 1 to 9,999.
 */
class JsonSchemaRangesTest extends ImportJsonTestCase
{
    private const SUPER = '/api/bookings-super-admin-management';

    private const ID_RANGE_MESSAGE = 'המזהה באפליקציה חייב להיות מספר שלם בין 1 ל-9999';

    private function importBookings(): void
    {
        app(ImportBookingService::class)->importFromBucket(sync: true);
    }

    /** importFromBucket answers nothing since the summary-array refactor (as in ImportBookingJsonTest): the tests assert the database. */
    private function importLogs(): void
    {
        app(ImportApplicationLogService::class)->importFromBucket(sync: true);
    }

    /** created_at of the logs of a booking, as this database keeps it (UTC). */
    private function logTimes(int $serialNumber): array
    {
        return ApplicationLog::where('booking_id', $this->booking($serialNumber)->id)->orderBy('id')->get()->map(fn (ApplicationLog $log) => $log->getRawOriginal('created_at'))->all();
    }

    private function booking(int $serialNumber): Booking
    {
        return Booking::where('serial_number', $serialNumber)->firstOrFail();
    }

    /** The time a value names, in UTC as this database keeps it - null when it names none. */
    private function utc(mixed $value): ?string
    {
        return JsonTimestamp::parse($value)?->copy()->setTimezone('UTC')->format('Y-m-d H:i:s');
    }

    //----------------------------- created_at / updated_at ------------------------//

    public function test_a_time_of_a_file_is_unix_seconds_or_an_israel_date_and_time(): void
    {
        $this->assertSame('2026-10-29 07:06:11', $this->utc('1793257571'), 'unix seconds as a string - what both systems send today');
        $this->assertSame('2026-10-29 07:06:11', $this->utc(1793257571), 'and as a number, as this import always took it');
        $this->assertSame('2026-10-29 07:06:11', $this->utc('2026-10-29 09:06:11'), 'a date and time is Israel time - winter, UTC+2');
        $this->assertSame('2026-07-01 09:00:00', $this->utc('2026-07-01 12:00:00'), 'summer, UTC+3');
        $this->assertSame('UTC', JsonTimestamp::parse('2026-07-01 12:00:00')->getTimezone()->getName(), 'handed over in the app timezone');

        // An hour the clock skips in spring (02:00-02:59 on the day summer time starts) is no time of a file.
        $spring = collect((new DateTimeZone('Asia/Jerusalem'))->getTransitions(strtotime('2027-03-01'), strtotime('2027-04-30')))->firstWhere('isdst', true);
        $skipped = Carbon::createFromTimestamp($spring['ts'], '+02:00')->addMinutes(30)->format('Y-m-d H:i:s');

        foreach (['2026-02-31 10:00:00', $skipped, '2026-10-29T09:06:11', '2026-10-29 09:06', '2026-10-29 9:06:11', '29/10/2026 09:06:11', '', '0', 'abc', null, [], true] as $value) {
            $this->assertNull(JsonTimestamp::parse($value), json_encode($value) . ' is not a time of a file');
        }
    }

    public function test_a_booking_dated_by_date_and_time_is_saved_at_the_moment_its_unix_twin_names(): void
    {
        $this->putBookingFile([
            $this->foodBooking(7001),
            $this->foodBooking(7002, ['created_at' => '2026-10-29 09:06:11', 'updated_at' => '2026-10-29 10:06:11']),
            $this->foodBooking(7003, ['created_at' => '2026-07-01 12:00:00', 'updated_at' => '2026-07-01 12:00:00']),
        ]);

        $this->importBookings();

        $this->assertSame('2026-10-29 07:06:11', $this->booking(7001)->getRawOriginal('created_at'), 'unix seconds, as before');
        $this->assertSame('2026-10-29 07:06:11', $this->booking(7002)->getRawOriginal('created_at'), 'the same moment, written as Israel time');
        $this->assertSame('2026-10-29 08:06:11', $this->booking(7002)->getRawOriginal('updated_at'));
        $this->assertSame('2026-07-01 09:00:00', $this->booking(7003)->getRawOriginal('created_at'), 'summer time');
    }

    public function test_a_booking_time_in_neither_form_is_logged_and_read_as_missing(): void
    {
        Log::spy();

        $this->putBookingFile([$this->foodBooking(7004, ['created_at' => '2026-10-29T09:06:11', 'updated_at' => (string) (self::CREATED_AT + 60)])]);

        $this->importBookings();

        $this->assertSame('2026-10-29 07:07:11', $this->booking(7004)->getRawOriginal('created_at'), 'the booking is saved; created_at falls back to updated_at, as a missing one always did');
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => str_contains($message, 'booking 7004: created_at "2026-10-29T09:06:11" is neither unix seconds nor'))
            ->once();
    }

    public function test_a_log_dated_by_date_and_time_is_saved_at_that_moment_and_one_in_neither_form_is_skipped(): void
    {
        $this->putBookingFile([$this->foodBooking(1001)]);
        $this->importBookings();

        $this->putLogFile([
            array_merge($this->logRecord(1001, ActionTypeEnum::STORE_BOOKING->value, self::OWNER), ['created_at' => '2026-10-29 09:06:11']),
            array_merge($this->logRecord(1001, ActionTypeEnum::APPROVE_BOOKING->value, self::ACTOR, statusId: 3), ['created_at' => '2026-10-29T09:07:11']),
        ]);

        $this->importLogs();

        $this->assertSame(['2026-10-29 07:06:11'], $this->logTimes(1001), 'the date and time is saved as that moment; the log in neither form is skipped');
    }

    public function test_reading_the_same_log_again_in_the_other_form_saves_nothing_twice(): void
    {
        $this->putBookingFile([$this->foodBooking(1001)]);
        $this->importBookings();

        $this->putLogFile([$this->logRecord(1001, ActionTypeEnum::STORE_BOOKING->value, self::OWNER)]);
        $this->importLogs();

        Log::spy();

        $this->putLogFile([array_merge($this->logRecord(1001, ActionTypeEnum::STORE_BOOKING->value, self::OWNER), ['created_at' => '2026-10-29 09:06:11'])], 'SrvOnClick_b2r_application_logs_2026-10-30.json');
        $this->importLogs();

        $this->assertSame(['2026-10-29 07:06:11'], $this->logTimes(1001), 'one moment, whichever way it is written: saved once');
        Log::shouldHaveReceived('info')
            ->withArgs(fn (string $message): bool => str_contains($message, '1 rows: 0 created, 1 already saved, 0 skipped'))
            ->once();
    }

    //----------------------------- serial_number ------------------------//

    public function test_seven_and_nine_digit_serial_numbers_are_saved_and_their_logs_attach(): void
    {
        // 1231000: what the mobile app gives booking 1,000 (three random digits, then the id). 999999999: the top of the
        // range. Nothing here needed a change (bookings.serial_number is a bigint): this test keeps it that way.
        $this->putBookingFile([$this->foodBooking(1231000), $this->foodBooking(999999999)]);
        $this->importBookings();

        $this->assertSame([1231000, 999999999], Booking::orderBy('serial_number')->pluck('serial_number')->map(fn ($serial): int => (int) $serial)->all());

        $this->putLogFile([
            $this->logRecord(1231000, ActionTypeEnum::STORE_BOOKING->value, self::OWNER),
            $this->logRecord(999999999, ActionTypeEnum::STORE_BOOKING->value, self::OWNER),
        ]);

        $this->importLogs();

        $this->assertSame(['2026-10-29 07:06:11'], $this->logTimes(1231000));
        $this->assertSame(['2026-10-29 07:06:11'], $this->logTimes(999999999));
    }

    //----------------------------- application_id ------------------------//

    public function test_an_application_id_is_1_to_9999(): void
    {
        $this->assertSame(9999, OrgRules::APPLICATION_ID_MAX);
        $this->assertNull(OrgRules::validateApplicationFields(['application_id' => 9999]));
        $this->assertNull(OrgRules::validateApplicationFields(['application_id' => '1']));

        foreach ([10000, '10000', 999999999, 0, -1, 'x'] as $applicationId) {
            $this->assertSame(self::ID_RANGE_MESSAGE, OrgRules::validateApplicationFields(['application_id' => $applicationId]), json_encode($applicationId));
        }
    }

    public function test_the_organization_screen_refuses_an_application_id_above_9999(): void
    {
        $unitId = (int) Unit::where('name', 'N')->value('id');
        $departmentId = (int) Department::query()->value('id');

        $this->actingAsPersonalNumber(self::SUPER_ADMIN)
            ->putJson(self::SUPER . "/org/units/{$unitId}", ['code' => 'N', 'name' => 'נשר', 'application_id' => 10000])
            ->assertUnprocessable()
            ->assertJsonPath('message', self::ID_RANGE_MESSAGE);

        $this->app['auth']->forgetGuards();
        $this->actingAsPersonalNumber(self::SUPER_ADMIN)
            ->putJson(self::SUPER . "/org/departments/{$departmentId}", ['application_id' => 10000])
            ->assertUnprocessable()
            ->assertJsonPath('message', self::ID_RANGE_MESSAGE);

        $this->assertNotSame(10000, (int) Unit::whereKey($unitId)->value('application_id'));
        $this->assertNotSame(10000, (int) Department::whereKey($departmentId)->value('application_id'));

        $this->app['auth']->forgetGuards();
        $this->actingAsPersonalNumber(self::SUPER_ADMIN)
            ->putJson(self::SUPER . "/org/units/{$unitId}", ['code' => 'N', 'name' => 'נשר', 'application_id' => 9999])
            ->assertOk()
            ->assertJsonPath('data.application_id', 9999);
    }

    public function test_a_row_whose_own_number_is_taken_never_gets_one_above_9999(): void
    {
        [$last, $previous] = BookingType::orderByDesc('id')->take(2)->get()->all();

        // The type before the last answers to 9999, the last one to the number of the type before it: that type's own
        // number is taken, and the first number above everything in use would be 10000.
        BookingType::whereKey($previous->id)->toBase()->update(['application_id' => 9999]);
        BookingType::whereKey($last->id)->toBase()->update(['application_id' => $previous->id]);

        $taken = BookingType::whereKeyNot($previous->id)->get()->map(fn (BookingType $type): int => (int) ($type->application_id ?? $type->id))->all();
        $lowestFree = 1;

        while (in_array($lowestFree, $taken, true)) {
            $lowestFree++;
        }

        $this->assertSame($lowestFree, BookingType::freeApplicationId((int) $previous->id), 'the lowest number nobody answers to');
        $this->assertLessThanOrEqual(9999, $lowestFree);
    }

    public function test_a_unit_taken_from_far_down_vaticans_list_gets_a_number_within_range(): void
    {
        // Vatican's list lives in `units` too (in_system false), and a unit picked from it keeps its row - whose id is
        // past 9,999 once the list is long. This one came after twelve thousand others.
        $vaticanId = $this->vaticanUnit('יחידה מרשימת Vatican');
        Unit::withVatican()->where('vatican_id', $vaticanId)->toBase()->update(['id' => 12000]);

        // What the units of this system answer to; a unit only on Vatican's list answers to nothing.
        $taken = array_merge(
            Unit::withVatican()->whereNotNull('application_id')->pluck('application_id')->map(fn ($id): int => (int) $id)->all(),
            Unit::query()->whereNull('application_id')->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        );
        $lowestFree = 1;

        while (in_array($lowestFree, $taken, true)) {
            $lowestFree++;
        }

        $this->actingAsPersonalNumber(self::SUPER_ADMIN)
            ->postJson(self::SUPER . '/org/units', ['code' => 'Q', 'vatican_id' => $vaticanId])
            ->assertCreated()
            ->assertJsonPath('data.application_id', $lowestFree);

        $this->assertLessThanOrEqual(9999, $lowestFree);
        $this->assertSame($lowestFree, (int) Unit::whereKey(12000)->value('application_id'), 'kept on the row, which is now a unit of this system');
    }
}
