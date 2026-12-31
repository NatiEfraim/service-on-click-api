<?php

namespace Tests\Feature;

use App\Enums\FieldTypeEnum;
use App\Enums\SystemReferenceEnum;
use App\Http\Resources\FormFieldResource;
use App\Http\Resources\GetSystemReferencesResource;
use App\Models\BookingRestrictionDate;
use App\Models\FormField;
use App\Models\SystemReference;
use App\Services\SystemReferencesExportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

/**
 * How long before its day a request has to be opened, on every camp type that asks for a day: typed, saved and sent in whole DAYS, 0 to 99, always under
 * the key "bookings_limit_time". The car booking and both food bookings since his request of 2026-12-30 (5 days were 120 hours, and the schema of the file
 * stops at 100); the barber (from hours), the transport (from a key of its own) and the car maintenance (a new setting) since his request of 2026-12-31.
 */
class BookingNoticeInDaysTest extends ManagementTestCase
{
    private const FIRST_MIGRATION = 'migrations/2026_12_30_140000_booking_notice_from_hours_to_days.php';

    private const SECOND_MIGRATION = 'migrations/2026_12_31_120000_one_order_ahead_limit_in_days.php';

    private const BARBER = 'advance_time_restrictions_barber_booking';

    private const TRANSPORT = 'minimum_advance_days_transportation_booking';

    private const CAR_MAINTENANCE = 'restrictions_car_maintenance_booking';

    private const SINCE_THE_FIRST = ['restrictions_car_booking', 'restrictions_in_unit_food_booking', 'restrictions_out_unit_food_booking'];

    /** The setting and the booking type it belongs to. */
    private const TYPES = [
        'restrictions_car_booking' => 1,
        self::CAR_MAINTENANCE => 2,
        self::BARBER => 5,
        self::TRANSPORT => 8,
        'restrictions_out_unit_food_booking' => 10,
        'restrictions_in_unit_food_booking' => 11,
    ];

    private function save(string $name, mixed $limit, string $key = 'bookings_limit_time'): TestResponse
    {
        return $this->actingAsPersonalNumber(self::SUPER_ADMIN)->putJson('/api/bookings-approver-management/system-references', [
            'booking_type_id' => self::TYPES[$name],
            'details_values' => [$this->reference($name)->id => [$key => $limit]],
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

    /** The rows of the six settings as they are stored. @return array<int, array<string, mixed>> */
    private function stored(): array
    {
        return DB::table('system_references')->whereIn('name', array_keys(self::TYPES))->orderBy('id')
            ->get(['id', 'booking_type_id', 'unit_id', 'name', 'title', 'description', 'field_type_id', 'value', 'limit'])
            ->map(fn (object $row): array => (array) $row)->all();
    }

    /** What the order form is told about the day it asks for. */
    private function restrictionsOfTheDay(string $name): array
    {
        $date = FormField::query()->with('systemReferences')->where('booking_type_id', self::TYPES[$name])
            ->whereHas('systemReferences', fn ($query) => $query->where('name', $name))
            ->where('field_type_id', FieldTypeEnum::DATE->value)->orderBy('id')->firstOrFail();

        return (new FormFieldResource($date))->resolveFieldRestrictions() ?? [];
    }

    //----------------------------- The settings screen -----------------------//

    public function test_the_days_are_saved_as_they_were_typed_and_go_out_in_the_next_file(): void
    {
        DB::table('system_references')->update(['is_exported' => true]);
        $typed = array_combine(array_keys(self::TYPES), [3, 4, 2, 21, 99, 0]);

        foreach ($typed as $name => $days) {
            $this->save($name, $days)->assertOk();
        }

        $sent = collect(app(SystemReferencesExportService::class)->payload())->keyBy('name');

        $this->assertEqualsCanonicalizing(array_keys(self::TYPES), $sent->keys()->all(), 'only what was changed goes out');

        foreach ($typed as $name => $days) {
            $this->assertSame(['bookings_limit_time' => $days], $this->reference($name)->decodedValue(), $name);
            $this->assertStringContainsString("\"bookings_limit_time\":{$days}", str_replace(['\\', ' '], '', json_encode($sent[$name])), $name);
            $this->assertSame(self::TYPES[$name], $sent[$name]['booking_type_id'], $name);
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
        foreach (array_keys(self::TYPES) as $name) {
            $before = $this->row($name);

            $this->save($name, $limit)->assertUnprocessable();

            $this->assertEquals($before, $this->row($name), $name);
        }
    }

    public function test_the_transport_setting_no_longer_takes_the_key_it_had(): void
    {
        $before = $this->row(self::TRANSPORT);

        $this->save(self::TRANSPORT, 7, 'minimum_advance_days')->assertUnprocessable();

        $this->assertEquals($before, $this->row(self::TRANSPORT));
    }

    public function test_the_settings_say_what_the_number_counts(): void
    {
        foreach (array_keys(self::TYPES) as $name) {
            $reference = $this->reference($name);
            $shown = (new ReflectionMethod(GetSystemReferencesResource::class, 'formatSystemReference'))
                ->invoke(new GetSystemReferencesResource([]), $reference, (int) $reference->booking_type_id);

            $this->assertSame('מספר ימים שלא ניתן להזמין מראש', $shown['details'][0]['label'], $name);
            $this->assertStringContainsString('אפשר להזין עד 99 ימים', $reference->description, $name);
        }
    }

    //----------------------------- The rules and the form --------------------//

    public function test_the_rules_go_on_counting_in_hours(): void
    {
        $this->assertSame(48, SystemReferenceEnum::noticeHours(['bookings_limit_time' => 2]));
        $this->assertSame(24, SystemReferenceEnum::noticeHours(['bookings_limit_time' => 1]), 'the barber too');
        $this->assertSame(0, SystemReferenceEnum::noticeHours(['bookings_limit_time' => 0]));
        $this->assertNull(SystemReferenceEnum::noticeHours([]));
        $this->assertNull(SystemReferenceEnum::noticeHours(null));
        $this->assertSame(14, SystemReferenceEnum::noticeDays(['bookings_limit_time' => 14]));
        $this->assertNull(SystemReferenceEnum::noticeDays(['minimum_advance_days' => 14]), 'the old key means nothing any more');
    }

    public function test_the_form_gets_the_hours_and_the_transport_form_its_days(): void
    {
        foreach (array_keys(self::TYPES) as $name) {
            $this->save($name, 5)->assertOk();
            $told = $this->restrictionsOfTheDay($name);

            $this->assertSame($name === self::TRANSPORT ? 5 : 120, $told[$name === self::TRANSPORT ? 'minimum_advance_days' : 'not_permitted_hours'], $name);
        }
    }

    public function test_the_car_maintenance_form_is_told_both_the_limit_and_the_blocked_days(): void
    {
        BookingRestrictionDate::query()->create(['booking_type_id' => 2, 'date' => '2027-02-01', 'unit_id' => 1]);
        $told = $this->restrictionsOfTheDay(self::CAR_MAINTENANCE);

        $this->assertSame(0, $told['not_permitted_hours'], 'nothing is limited until somebody sets a number');
        $this->assertContains('2027-02-01', array_map(fn (mixed $date): string => substr((string) $date, 0, 10), $told['blocked_dates']));
    }

    public function test_the_message_speaks_of_days(): void
    {
        $this->assertSame('5 ימים', SystemReferenceEnum::noticeText(5));
        $this->assertSame('יום אחד', SystemReferenceEnum::noticeText(1));
    }

    //----------------------------- The first migration -----------------------//

    public function test_the_migration_turns_the_hours_into_days_and_keeps_everything_else(): void
    {
        $others = [$this->row(self::BARBER), $this->row(self::TRANSPORT)];
        $this->write('restrictions_car_booking', json_encode(['bookings_limit_time' => 49, 'contact_phone' => null]));
        $this->write('restrictions_in_unit_food_booking', json_encode(json_encode(['bookings_limit_time' => 120])));
        $this->write('restrictions_out_unit_food_booking', json_encode(['bookings_limit_time' => 5000]));

        $migration = require database_path(self::FIRST_MIGRATION);
        $migration->up();

        $this->assertSame(['bookings_limit_time' => 3, 'contact_phone' => null], json_decode($this->row('restrictions_car_booking')->value, true), 'a part of a day counts as a day');
        $this->assertSame('{"bookings_limit_time":5}', json_decode($this->row('restrictions_in_unit_food_booking')->value, true), 'a value kept as text stays text');
        $this->assertSame(['bookings_limit_time' => 99], json_decode($this->row('restrictions_out_unit_food_booking')->value, true), 'never above the limit');

        foreach (self::SINCE_THE_FIRST as $name) {
            $this->assertEquals(0, $this->row($name)->is_exported, "{$name} goes out again");
            $this->assertStringContainsString('99 ימים', $this->row($name)->description);
        }

        $this->assertEquals($others, [$this->row(self::BARBER), $this->row(self::TRANSPORT)], 'the others are not touched');

        $migration->down();

        $this->assertSame('{"bookings_limit_time":120}', json_decode($this->row('restrictions_in_unit_food_booking')->value, true));
        $this->assertStringContainsString('כמות השעות', $this->row('restrictions_car_booking')->description);
    }

    //----------------------------- The second migration ----------------------//

    public function test_the_second_migration_gives_the_three_others_the_same_key_and_the_same_unit(): void
    {
        $migration = require database_path(self::SECOND_MIGRATION);
        $migration->down();
        DB::table('system_references')->update(['is_exported' => true]);
        $this->write(self::BARBER, json_encode(['bookings_limit_time' => 25]));
        $this->write(self::TRANSPORT, json_encode(json_encode(['minimum_advance_days' => 21])));
        $untouched = DB::table('system_references')->whereNotIn('name', [self::BARBER, self::TRANSPORT])->orderBy('id')->get()->all();

        $migration->up();

        $this->assertSame(['bookings_limit_time' => 2], json_decode($this->row(self::BARBER)->value, true), 'a part of a day counts as a day');
        $this->assertSame('{"bookings_limit_time":21}', json_decode($this->row(self::TRANSPORT)->value, true), 'a value kept as text stays text');
        $this->assertSame(['bookings_limit_time' => 0], $this->reference(self::CAR_MAINTENANCE)->decodedValue(), 'nothing changes for who coordinates a car today');

        foreach ([self::BARBER, self::TRANSPORT, self::CAR_MAINTENANCE] as $name) {
            $this->assertEquals(0, $this->row($name)->is_exported, "{$name} goes out in the next file");
        }

        $this->assertEquals($untouched, DB::table('system_references')->whereNotIn('name', array_keys(self::TYPES))->orWhereIn('name', self::SINCE_THE_FIRST)->orderBy('id')->get()->all(), 'every other setting stays as it was, and as sent');

        $once = [$this->stored(), DB::table('system_reference_has_form_fields')->count()];
        $migration->up();
        $this->assertSame(1, DB::table('system_references')->where('name', self::CAR_MAINTENANCE)->count(), 'a second run adds nothing');
        $this->assertSame($once[1], DB::table('system_reference_has_form_fields')->count());
    }

    public function test_the_limit_of_the_car_maintenance_stands_on_the_day_that_already_had_the_blocked_days(): void
    {
        $migration = require database_path(self::SECOND_MIGRATION);
        $migration->down();
        $this->assertDatabaseMissing('system_references', ['name' => self::CAR_MAINTENANCE]);
        DB::table('system_references')->insert(['booking_type_id' => 2, 'unit_id' => 2, 'name' => 'restriction_dates_car_maintenance_booking', 'title' => 'x', 'description' => 'x', 'field_type_id' => 3, 'value' => null, 'limit' => true, 'created_at' => now(), 'updated_at' => now()]);

        $migration->up();

        $fieldsOf = fn (string $name): array => DB::table('system_reference_has_form_fields')->whereIn('system_reference_id', DB::table('system_references')->where('name', $name)->where('unit_id', 1)->pluck('id'))->pluck('form_field_id')->all();
        $this->assertSame($fieldsOf('restriction_dates_car_maintenance_booking'), $fieldsOf(self::CAR_MAINTENANCE));
        $this->assertNotSame([], $fieldsOf(self::CAR_MAINTENANCE));
        $this->assertSame([1, 2], DB::table('system_references')->where('name', self::CAR_MAINTENANCE)->orderBy('unit_id')->pluck('unit_id')->map(fn ($id): int => (int) $id)->all(), 'every unit that has the type gets a row of its own');
    }

    public function test_a_new_database_holds_what_the_migrations_make_of_an_old_one(): void
    {
        $seeded = $this->stored();
        $links = DB::table('system_reference_has_form_fields')->count();
        $first = require database_path(self::FIRST_MIGRATION);
        $second = require database_path(self::SECOND_MIGRATION);

        $second->down();
        $first->down();
        $this->assertSame(48, $this->reference('restrictions_car_booking')->decodedValue()['bookings_limit_time']);
        $this->assertSame(['bookings_limit_time' => 24], $this->reference(self::BARBER)->decodedValue());
        $this->assertSame(['minimum_advance_days' => 14], $this->reference(self::TRANSPORT)->decodedValue());
        $this->assertDatabaseMissing('system_references', ['name' => self::CAR_MAINTENANCE]);

        $first->up();
        $second->up();

        $withoutIds = fn (array $rows): array => array_map(fn (array $row): array => array_diff_key($row, ['id' => true]), $rows);
        $this->assertEquals($withoutIds($seeded), $withoutIds($this->stored()));
        $this->assertSame($links, DB::table('system_reference_has_form_fields')->count());
    }

    /** The settings already in use keep the ids they have; the new one comes after them, as the migration puts it. */
    public function test_the_new_setting_is_the_last_one_of_a_new_database(): void
    {
        $this->assertSame((int) DB::table('system_references')->max('id'), (int) $this->row(self::CAR_MAINTENANCE)->id);
    }

    public function test_the_migration_waits_for_the_seeders_on_an_empty_database(): void
    {
        DB::table('system_reference_has_form_fields')->delete();
        DB::table('system_references')->delete();

        (require database_path(self::SECOND_MIGRATION))->up();

        $this->assertSame(0, DB::table('system_references')->count());
    }
}
