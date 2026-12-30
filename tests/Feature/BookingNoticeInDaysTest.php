<?php

namespace Tests\Feature;

use App\Enums\SystemReferenceEnum;
use App\Http\Resources\FormFieldResource;
use App\Http\Resources\GetSystemReferencesResource;
use App\Models\FormField;
use App\Models\SystemReference;
use App\Services\SystemReferencesExportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

/**
 * "הגבלת זמני הזמנות" of the car booking and of both food bookings is typed, saved and sent in whole DAYS, 0 to 99
 * (his request of 2026-12-30: 5 days were 120 hours, and the schema of the file stops at 100). The key, the columns and
 * the schema are as before. The barber stays in hours. The rules and the form go on working in hours: days x 24.
 */
class BookingNoticeInDaysTest extends ManagementTestCase
{
    private const MIGRATION = 'migrations/2026_12_30_140000_booking_notice_from_hours_to_days.php';

    private const BARBER = 'advance_time_restrictions_barber_booking';

    /** The setting and the booking type it belongs to. */
    private const IN_DAYS = [
        'restrictions_car_booking' => 1,
        'restrictions_in_unit_food_booking' => 11,
        'restrictions_out_unit_food_booking' => 10,
    ];

    private function save(string $name, int $bookingTypeId, mixed $limit): TestResponse
    {
        return $this->actingAsPersonalNumber(self::SUPER_ADMIN)->putJson('/api/bookings-approver-management/system-references', [
            'booking_type_id' => $bookingTypeId,
            'details_values' => [$this->reference($name)->id => ['bookings_limit_time' => $limit]],
        ]);
    }

    private function reference(string $name): SystemReference
    {
        return SystemReference::query()->where('name', $name)->where('unit_id', 1)->sole();
    }

    private function row(string $name): object
    {
        return DB::table('system_references')->where('name', $name)->sole();
    }

    private function write(string $name, string $json): void
    {
        DB::table('system_references')->where('name', $name)->update(['value' => $json, 'is_exported' => true]);
    }

    //----------------------------- The settings screen -----------------------//

    public function test_the_days_are_saved_as_they_were_typed_and_go_out_in_the_next_file(): void
    {
        DB::table('system_references')->update(['is_exported' => true]);

        foreach (array_keys(self::IN_DAYS) as $index => $name) {
            $this->save($name, self::IN_DAYS[$name], [3, 5, 99][$index])->assertOk();
        }

        $sent = collect(app(SystemReferencesExportService::class)->payload())->keyBy('name');

        $this->assertEqualsCanonicalizing(array_keys(self::IN_DAYS), $sent->keys()->all(), 'only what was changed goes out');

        foreach (array_keys(self::IN_DAYS) as $index => $name) {
            $this->assertStringContainsString('"bookings_limit_time":' . [3, 5, 99][$index], str_replace(['\\', ' '], '', json_encode($sent[$name])), $name);
        }
    }

    /** @return array<string, array{0: mixed}> */
    public static function notWholeDays(): array
    {
        return [
            'one hundred' => [100],
            'the hours of five days' => [120],
            'half a day more' => [2.5],
            'below zero' => [-1],
            'text' => ['5'],
            'empty' => [''],
            'nothing' => [null],
        ];
    }

    #[DataProvider('notWholeDays')]
    public function test_anything_but_a_whole_number_up_to_99_is_refused_and_nothing_is_saved(mixed $limit): void
    {
        foreach ([...self::IN_DAYS, self::BARBER => 5] as $name => $bookingTypeId) {
            $before = $this->row($name);

            $this->save($name, $bookingTypeId, $limit)->assertUnprocessable();

            $this->assertEquals($before, $this->row($name), $name);
        }
    }

    public function test_the_settings_say_what_the_number_counts(): void
    {
        foreach ([...array_fill_keys(array_keys(self::IN_DAYS), 'מספר ימים שלא ניתן להזמין מראש'), self::BARBER => 'מספר שעות'] as $name => $label) {
            $reference = $this->reference($name);
            $shown = (new ReflectionMethod(GetSystemReferencesResource::class, 'formatSystemReference'))
                ->invoke(new GetSystemReferencesResource([]), $reference, (int) $reference->booking_type_id);

            $this->assertSame($label, $shown['details'][0]['label'], $name);
        }

        $this->assertStringContainsString('אפשר להזין עד 99 ימים', $this->reference('restrictions_car_booking')->description);
    }

    //----------------------------- The rules and the form --------------------//

    public function test_the_rules_go_on_counting_in_hours(): void
    {
        $this->assertSame(48, SystemReferenceEnum::CAR_RESTRICTIONS->noticeHours(['bookings_limit_time' => 2]));
        $this->assertSame(120, SystemReferenceEnum::OUT_UNIT_FOOD_RESTRICTIONS->noticeHours(['bookings_limit_time' => 5]));
        $this->assertSame(24, SystemReferenceEnum::BARBER_ADVANCE_TIME->noticeHours(['bookings_limit_time' => 24]));
        $this->assertSame(0, SystemReferenceEnum::CAR_RESTRICTIONS->noticeHours(['bookings_limit_time' => 0]));
        $this->assertNull(SystemReferenceEnum::CAR_RESTRICTIONS->noticeHours([]));
        $this->assertNull(SystemReferenceEnum::CAR_RESTRICTIONS->noticeHours(null));
    }

    public function test_the_form_still_gets_hours(): void
    {
        $this->save('restrictions_in_unit_food_booking', 11, 5)->assertOk();

        $supplyDate = FormField::query()->with('systemReferences')->where('booking_type_id', 11)->whereHas('systemReferences', fn ($query) => $query->where('name', 'restrictions_in_unit_food_booking'))->firstOrFail();

        $this->assertStringContainsString('"not_permitted_hours":120', json_encode((new FormFieldResource($supplyDate))->resolveFieldRestrictions()));
    }

    public function test_the_message_speaks_of_days_and_of_hours_at_the_barber(): void
    {
        $this->assertSame('5 ימים', SystemReferenceEnum::CAR_RESTRICTIONS->noticeText(120));
        $this->assertSame('יום אחד', SystemReferenceEnum::IN_UNIT_FOOD_RESTRICTIONS->noticeText(24));
        $this->assertSame('24 שעות', SystemReferenceEnum::BARBER_ADVANCE_TIME->noticeText(24));
    }

    //----------------------------- The migration -----------------------------//

    public function test_the_migration_turns_the_hours_into_days_and_keeps_everything_else(): void
    {
        $barber = $this->row(self::BARBER);
        $this->write('restrictions_car_booking', json_encode(['bookings_limit_time' => 49, 'contact_phone' => null]));
        $this->write('restrictions_in_unit_food_booking', json_encode(json_encode(['bookings_limit_time' => 120])));
        $this->write('restrictions_out_unit_food_booking', json_encode(['bookings_limit_time' => 5000]));

        $migration = require database_path(self::MIGRATION);
        $migration->up();

        $this->assertSame(['bookings_limit_time' => 3, 'contact_phone' => null], json_decode($this->row('restrictions_car_booking')->value, true), 'a part of a day counts as a day');
        $this->assertSame('{"bookings_limit_time":5}', json_decode($this->row('restrictions_in_unit_food_booking')->value, true), 'a value kept as text stays text');
        $this->assertSame(['bookings_limit_time' => 99], json_decode($this->row('restrictions_out_unit_food_booking')->value, true), 'never above the limit');

        foreach (array_keys(self::IN_DAYS) as $name) {
            $this->assertEquals(0, $this->row($name)->is_exported, "{$name} goes out again");
            $this->assertStringContainsString('99 ימים', $this->row($name)->description);
        }

        $this->assertEquals($barber, $this->row(self::BARBER), 'the barber is not touched');

        $migration->down();

        $this->assertSame('{"bookings_limit_time":120}', json_decode($this->row('restrictions_in_unit_food_booking')->value, true));
        $this->assertStringContainsString('כמות השעות', $this->row('restrictions_car_booking')->description);
    }

    public function test_a_new_database_holds_what_the_migration_makes_of_an_old_one(): void
    {
        $rows = fn (): array => DB::table('system_references')->whereIn('name', array_keys(self::IN_DAYS))->orderBy('id')->get(['name', 'value', 'description'])->toArray();
        $seeded = $rows();
        $migration = require database_path(self::MIGRATION);

        $migration->down();
        $this->assertSame(48, $this->reference('restrictions_car_booking')->decodedValue()['bookings_limit_time']);

        $migration->up();
        $this->assertEquals($seeded, $rows());
        $this->assertSame(2, $this->reference('restrictions_car_booking')->decodedValue()['bookings_limit_time']);
    }
}
