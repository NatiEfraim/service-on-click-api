<?php

namespace Tests\Feature;

use App\Enums\DepartmentEnum;
use App\Models\Booking;
use App\Models\BookingType;
use App\Models\BookingValue;
use App\Models\FormField;
use App\Models\User;
use App\Services\BookingValueFormatterService;
use App\Services\ImportBookingService;
use App\Services\UsersExportService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * "בחירת רמ"ד תו"ב" on every camp form (his request of 2026-12-31). A person without a department chooses one officer or several of ONE department in the
 * application, and belongs to that department from then on. On the food of outside (106) and the transport (107) the officers come on the option of their
 * department; on the seven other forms (109-115) the names come as the value of the field, and the department on the request. Here the field is only shown.
 */
class OfficerChoiceOnEveryFormTest extends ImportJsonTestCase
{
    private const LABEL = 'בחירת רמ"ד תו"ב';

    private function import(array $bookings, string $file = self::BOOKINGS_FILE): void
    {
        $this->putBookingFile($bookings, $file);
        app(ImportBookingService::class)->importFromBucket(sync: true);
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_31_110000_add_the_officer_choice_to_every_camp_form.php');
    }

    /** @return array<string, array{0: int, 1: int}> the field and the booking type it belongs to */
    public static function fields(): array
    {
        return ['רכב שיתופי' => [109, 1], 'תיאום שינוע רכב' => [110, 2], 'ציוד גברים' => [111, 3], 'ציוד נשים' => [112, 4], 'מספרה' => [113, 5], 'מזון בתוך היחידה' => [114, 11], 'בינוי' => [115, 13]];
    }

    private function valueRows(int $serialNumber): array
    {
        return BookingValue::where('booking_id', Booking::where('serial_number', $serialNumber)->value('id'))->orderBy('form_field_id')->orderBy('option_field_id')->get()
            ->map(fn (BookingValue $value): array => [(int) $value->form_field_id, $value->option_field_id === null ? null : (int) $value->option_field_id, $value->value])->all();
    }

    private function sentOwner(array $attributes = []): User
    {
        $owner = User::factory()->create($attributes + ['personal_id' => self::OWNER, 'phone' => '0501234567', 'unit_id' => 1]);
        $owner->assignRole('user');
        $owner->givePermissionTo('user_1');
        User::query()->whereKey($owner->id)->toBase()->update(['is_exported_role' => true]);

        return $owner->fresh();
    }

    //----------------------------- A request from the application -------------//

    #[DataProvider('fields')]
    public function test_the_names_stay_on_the_request_and_the_person_belongs_to_the_department_from_now_on(int $fieldId, int $typeId): void
    {
        $owner = $this->sentOwner();
        $this->import([$this->bookingRecord(1401, $typeId, [$this->node($fieldId, null, 5, 'לירז עזרא, מיה ונונו')], ['department_id' => 2])]);

        $booking = Booking::where('serial_number', 1401)->sole();
        $this->assertSame([[$fieldId, null, 'לירז עזרא, מיה ונונו']], $this->valueRows(1401));
        $this->assertSame([2, $typeId], [(int) $booking->department_id, (int) $booking->booking_type_id]);

        $shown = collect(app(BookingValueFormatterService::class)->format($booking))->firstWhere('form_field_id', $fieldId);
        $this->assertSame([self::LABEL, 'לירז עזרא, מיה ונונו'], [$shown['field_display_name'], $shown['value']]);

        // And the application hears of it in the next users file, so the form does not ask again.
        $this->assertSame([DepartmentEnum::ECONOMY_AND_HQ->value, false], [(int) $owner->fresh()->department_id, $owner->fresh()->is_exported_role]);
        $this->assertSame(2, collect(app(UsersExportService::class)->payload())->firstWhere('personal_id', self::OWNER)['department_id']);
    }

    public function test_the_department_the_website_gave_is_the_last_word(): void
    {
        $owner = $this->sentOwner(['department_id' => 5]);
        $this->import([$this->bookingRecord(1402, 1, [$this->node(109, null, 5, 'לירז עזרא')], ['department_id' => 2])]);

        $this->assertSame([5, true], [(int) $owner->fresh()->department_id, $owner->fresh()->is_exported_role]);
        $this->assertSame(2, (int) Booking::where('serial_number', 1402)->value('department_id'), 'the request stays with the officers it was sent to');
    }

    public function test_a_department_without_an_officer_sends_the_department_alone(): void
    {
        $this->import([$this->bookingRecord(1403, 13, [], ['department_id' => 4]), $this->bookingRecord(1404, 2, [])]);

        $this->assertSame([4, null], [(int) Booking::where('serial_number', 1403)->value('department_id'), Booking::where('serial_number', 1404)->value('department_id')]);
        $this->assertSame([], $this->valueRows(1403));
    }

    public function test_the_officer_of_the_department_sees_the_request(): void
    {
        $this->import([
            $this->bookingRecord(1405, 1, [$this->node(109, null, 5, 'לירז עזרא')], ['department_id' => 2]),
            $this->bookingRecord(1406, 1, [$this->node(109, null, 5, 'רוני יעקובי')], ['department_id' => 6]),
        ]);
        $officer = User::factory()->create(['personal_number' => '1000040', 'unit_id' => 1, 'department_id' => 2]);
        $officer->assignRole('control_officer');
        $officer->givePermissionTo('control_officer_1');

        $seen = $this->actingAsPersonalNumber('1000040')->getJson('/api/bookings-approver-management/bookings')->assertOk()->json('data');
        $this->assertSame([1405], array_map('intval', array_column($seen, 'serial_number')));
    }

    //----------------------------- Several officers on 106 and 107 -------------//

    /** One option for each officer, all of the same department: {"option_id": 357, "display_name": "לירז עזרא"}, {"option_id": 357, "display_name": "מיה ונונו"}. */
    public function test_several_officers_on_the_option_of_their_department_are_all_kept(): void
    {
        $options = fn (int $fieldId, int $optionId, string ...$names): array => array_map(fn (string $name): array => ['display_name' => $name] + $this->option($optionId, $fieldId), $names);

        $this->import([
            $this->bookingRecord(1411, 8, [$this->node(107, null, 5, null, $options(107, 357, 'לירז עזרא', 'מיה ונונו', 'לירז עזרא'))], ['department_id' => 2]),
            $this->bookingRecord(1412, 10, [$this->node(106, null, 5, null, $options(106, 351, 'משקים ומטה', 'מיה ונונו'))], ['department_id' => 2]),
            $this->bookingRecord(1413, 8, [$this->node(107, null, 5, null, $options(107, 357, 'לירז עזרא, רוני יעקובי')[0])], ['department_id' => 2]),
            $this->bookingRecord(1414, 8, [$this->node(107, null, 5, null, $options(107, 357, 'משקים ומטה'))], ['department_id' => 2]),
        ]);

        $this->assertSame([[107, 357, 'לירז עזרא, מיה ונונו']], $this->valueRows(1411), 'each one once');
        $this->assertSame([[106, 351, 'מיה ונונו']], $this->valueRows(1412), 'the name of the department is not the name of a person');
        $this->assertSame([[107, 357, 'לירז עזרא, רוני יעקובי']], $this->valueRows(1413), 'the one option of today');
        $this->assertSame([[107, 357, null]], $this->valueRows(1414));
        $this->assertSame([2, 2, 2, 2], Booking::query()->orderBy('serial_number')->pluck('department_id')->map(fn ($id): int => (int) $id)->all());
    }

    //----------------------------- The website only shows the field ------------//

    #[DataProvider('fields')]
    public function test_nobody_is_asked_for_it_here_and_nobody_changes_it_here(int $fieldId, int $typeId): void
    {
        $field = FormField::query()->findOrFail($fieldId);
        $this->assertTrue($field->isMobileOwned());
        $this->assertFalse((bool) $field->is_active);

        $asked = $this->actingAsPersonalNumber(self::PLAIN_USER)->getJson("/api/requester/form/{$typeId}")->json('data') ?? [];
        $this->assertNotContains($fieldId, array_column($asked, 'id'));

        $this->app['auth']->forgetGuards();
        $settings = $this->actingAsPersonalNumber(self::SUPER_ADMIN)->getJson("/api/bookings-approver-management/settings/1/{$typeId}")->assertOk()->json('data');
        $this->assertStringNotContainsString($field->field_name, json_encode($settings));

        $this->putJson("/api/bookings-super-admin-management/update-field-label/{$fieldId}", ['field_display_name' => 'שם אחר', 'version' => (int) $field->version])->assertClientError();
        $this->assertSame(self::LABEL, $field->fresh()->field_display_name);
    }

    //----------------------------- A server that is already running ------------//

    private function stored(): array
    {
        return DB::table('form_fields')->where('field_name', 'like', FormField::MOBILE_OWNED_PREFIX . '%')->orderBy('id')->get()
            ->map(fn (object $row): array => array_diff_key((array) $row, array_flip(['uuid', 'created_at', 'updated_at', 'version'])))->all();
    }

    public function test_the_migration_adds_what_the_seeder_adds_and_takes_it_back(): void
    {
        $seeded = $this->stored();
        $others = DB::table('form_fields')->whereNotBetween('id', [109, 115])->orderBy('id')->get()->all();
        $this->assertSame([106, 107, 109, 110, 111, 112, 113, 114, 115], array_map(fn (array $row): int => (int) $row['id'], $seeded));

        $this->migration()->down();
        $this->assertSame([106, 107], array_map(fn (array $row): int => (int) $row['id'], $this->stored()));

        $this->migration()->up();
        $this->assertSame($seeded, $this->stored());
        $this->assertCount(9, array_unique(DB::table('form_fields')->where('field_name', 'like', FormField::MOBILE_OWNED_PREFIX . '%')->pluck('uuid')->all()));

        $uuids = DB::table('form_fields')->orderBy('id')->pluck('uuid', 'id')->all();
        $this->migration()->up();
        $this->assertSame($uuids, DB::table('form_fields')->orderBy('id')->pluck('uuid', 'id')->all(), 'a second run changes nothing');
        $this->assertEquals($others, DB::table('form_fields')->whereNotBetween('id', [109, 115])->orderBy('id')->get()->all(), 'and no other field is touched');
    }

    public function test_the_migration_never_takes_the_place_of_another_field(): void
    {
        $this->migration()->down();
        DB::table('form_fields')->where('id', 6)->update(['id' => 111]);

        try {
            $this->migration()->up();
            $this->fail('it should have stopped');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('form field id 111', $e->getMessage());
        }

        $this->assertNotSame('vice_approver_handler_equipment_booking_male', DB::table('form_fields')->where('id', 111)->value('field_name'));
    }

    public function test_the_migration_adds_only_to_the_types_the_server_has_and_waits_for_the_seeder_on_an_empty_one(): void
    {
        $this->migration()->down();
        Schema::disableForeignKeyConstraints();
        BookingType::query()->whereKey(5)->toBase()->delete();
        Schema::enableForeignKeyConstraints();
        $this->migration()->up();
        $this->assertSame([109, 110, 111, 112, 114, 115], DB::table('form_fields')->whereBetween('id', [109, 115])->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all());

        $this->migration()->down();
        DB::table('form_fields')->where('field_name', 'vice_approver_handler_out_unit_food_booking')->update(['field_name' => 'x']);
        $this->migration()->up();
        $this->assertSame(0, DB::table('form_fields')->whereBetween('id', [109, 115])->count());
    }

    /** Branch dev-nati-export-import-json gives every field a unique application_id, for the camp forms the id itself: each row takes its own. */
    public function test_the_migration_also_runs_where_every_field_has_a_number_of_its_own(): void
    {
        $this->migration()->down();
        Schema::table('form_fields', fn (Blueprint $table) => $table->unsignedBigInteger('application_id')->nullable()->unique());
        DB::table('form_fields')->where('id', '<=', 1000)->update(['application_id' => DB::raw('id')]);

        $this->migration()->up();

        $this->assertSame(range(109, 115), DB::table('form_fields')->whereBetween('id', [109, 115])->orderBy('id')->pluck('application_id')->map(fn ($id): int => (int) $id)->all());
    }
}
