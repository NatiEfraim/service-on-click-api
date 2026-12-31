<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingValue;
use App\Models\FormField;
use App\Services\ImportBookingService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "כתובת אספקה" of the in-unit food booking (type 11), the same field the out-unit food booking (type 10) has. Its id, 108, is shared with the mobile
 * application (2026-12-30): the bookings file names the field by its id. The seeder makes it on an empty database, the migration on one that is in use.
 */
class InUnitFoodSupplyAddressTest extends ImportJsonTestCase
{
    private const ADDRESS_ID = 108;

    private const ORDER_OF_THE_FORM = ['שם אירוע', 'כיבוד', 'כמות אנשים', 'תאריך אספקה', 'שעת אספקה', 'כתובת אספקה', 'שם איש קשר', 'טלפון איש קשר', 'שם איש קשר נוסף', 'טלפון איש קשר נוסף', 'הערות'];

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_30_110000_add_the_supply_address_to_the_in_unit_food_booking.php');
    }

    /** The row without what makes it a row of its own. */
    private function definition(string $fieldName): array
    {
        $row = (array) DB::table('form_fields')->where('field_name', $fieldName)->sole();

        return array_diff_key($row, array_flip(['id', 'uuid', 'booking_type_id', 'field_name', 'position', 'created_at', 'updated_at']));
    }

    private function orderOfTheForm(): array
    {
        return FormField::query()->where('booking_type_id', 11)->where('is_active', true)->orderBy('position')->orderBy('id')->pluck('field_display_name')->all();
    }

    /** A database from before this field: no row 108 and, as every server has it, no positions on this form. */
    private function goBackToBefore(): void
    {
        DB::table('form_fields')->where('id', self::ADDRESS_ID)->delete();
        DB::table('form_fields')->where('booking_type_id', 11)->update(['position' => 0]);
    }

    public function test_the_field_is_the_same_as_on_the_out_unit_food_booking(): void
    {
        $this->assertSame([self::ADDRESS_ID, 11], array_values((array) DB::table('form_fields')->where('field_name', 'supply_address_in_unit_food_booking')->sole(['id', 'booking_type_id'])));
        $this->assertSame($this->definition('supply_address_out_unit_food_booking'), $this->definition('supply_address_in_unit_food_booking'));
        $this->assertSame(self::ORDER_OF_THE_FORM, $this->orderOfTheForm());
    }

    public function test_the_order_form_asks_for_it_after_the_time_and_does_not_go_without_it(): void
    {
        $form = $this->actingAsPersonalNumber(self::PLAIN_USER)->getJson('/api/requester/form/11')->assertOk()->json('data');

        $this->assertSame(self::ORDER_OF_THE_FORM, array_column($form, 'field_display_name'));
        $this->assertTrue($form[5]['is_required']);

        $this->postJson('/api/bookings/11', ['values' => [6 => 'ישיבת עבודה']])
            ->assertStatus(422)
            ->assertJsonPath('errors', fn (array $errors): bool => $errors['values.' . self::ADDRESS_ID] === ['יש לספק כתובת אספקה']);
    }

    public function test_the_migration_adds_the_very_same_row_to_a_database_in_use(): void
    {
        $seeded = $this->definition('supply_address_in_unit_food_booking');
        $this->goBackToBefore();
        $others = DB::table('form_fields')->where('booking_type_id', 11)->orderBy('id')->get(['id', 'version', 'updated_at'])->all();

        $this->migration()->up();

        $this->assertSame(self::ADDRESS_ID, (int) DB::table('form_fields')->where('field_name', 'supply_address_in_unit_food_booking')->value('id'));
        $this->assertSame($seeded, $this->definition('supply_address_in_unit_food_booking'));
        $this->assertSame(self::ORDER_OF_THE_FORM, $this->orderOfTheForm());
        $this->assertEquals($others, DB::table('form_fields')->where('booking_type_id', 11)->where('id', '!=', self::ADDRESS_ID)->orderBy('id')->get(['id', 'version', 'updated_at'])->all(), 'the other fields only get a place');

        $uuid = DB::table('form_fields')->where('id', self::ADDRESS_ID)->value('uuid');
        $this->migration()->up();
        $this->assertSame($uuid, DB::table('form_fields')->where('id', self::ADDRESS_ID)->value('uuid'), 'a second run changes nothing');

        $this->migration()->down();
        $this->assertFalse(DB::table('form_fields')->where('id', self::ADDRESS_ID)->exists());
    }

    /** Branch dev-nati-export-import-json gives every field a unique application_id, for the camp forms the id itself: the copied row takes its own. */
    public function test_the_migration_also_runs_where_every_field_has_a_number_of_its_own(): void
    {
        $this->goBackToBefore();
        Schema::table('form_fields', fn (Blueprint $table) => $table->unsignedBigInteger('application_id')->nullable()->unique());
        DB::table('form_fields')->where('id', '<=', 1000)->update(['application_id' => DB::raw('id')]);

        $this->migration()->up();

        $this->assertSame(self::ADDRESS_ID, (int) DB::table('form_fields')->where('id', self::ADDRESS_ID)->value('application_id'));
        $this->assertSame(22, (int) DB::table('form_fields')->where('id', 22)->value('application_id'));
    }

    public function test_the_migration_waits_for_the_seeder_on_an_empty_database_and_never_takes_the_place_of_another_field(): void
    {
        $this->goBackToBefore();
        $time = DB::table('form_fields')->where('id', 10)->first();
        DB::table('form_fields')->where('id', 10)->delete();

        $this->migration()->up();
        $this->assertFalse(DB::table('form_fields')->where('id', self::ADDRESS_ID)->exists());

        DB::table('form_fields')->insert((array) $time);
        DB::table('form_fields')->insert(['id' => self::ADDRESS_ID, 'uuid' => 'another-field', 'booking_type_id' => 1, 'field_name' => 'another_field'] + (array) $time);

        $this->expectExceptionMessage("it is taken by 'another_field'");
        $this->migration()->up();
    }

    public function test_the_address_of_the_bookings_file_is_saved_and_shown_in_its_place(): void
    {
        $values = $this->foodValues();
        array_splice($values, 3, 0, [$this->node(self::ADDRESS_ID, null, 2, 'בניין 7, חדר ישיבות')]);
        $this->putBookingFile([$this->bookingRecord(1501, 11, $values), $this->foodBooking(1502)]);

        app(ImportBookingService::class)->importFromBucket(sync: true);

        $with = Booking::query()->where('serial_number', 1501)->sole();
        $this->assertSame('בניין 7, חדר ישיבות', BookingValue::query()->where('booking_id', $with->id)->where('form_field_id', self::ADDRESS_ID)->sole()->value);

        $shown = $this->actingAsPersonalNumber(self::SUPER_ADMIN)->getJson("/api/bookings-approver-management/bookings/{$with->uuid}")->assertOk()->json('data.booking_values');
        $this->assertSame(['שם אירוע', 'תאריך אספקה', 'שעת אספקה', 'כתובת אספקה', 'כמות אנשים', 'כיבוד'], array_column($shown, 'field_display_name'));
        $this->assertSame('בניין 7, חדר ישיבות', $shown[3]['value']);

        $this->assertSame(0, BookingValue::query()->where('form_field_id', self::ADDRESS_ID)->where('booking_id', Booking::query()->where('serial_number', 1502)->value('id'))->count(), 'a request from before the field has no address');
    }
}
