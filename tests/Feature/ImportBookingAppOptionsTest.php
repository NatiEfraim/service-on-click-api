<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingValue;
use App\Models\OptionField;
use App\Services\BookingValueFormatterService;
use App\Services\ImportBookingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Since 2026-12-28 the super admin manages the options of the camp forms in the mobile app. No file tells the web about it: a new, renamed or
 * nested option arrives inside the bookings file, with the first booking it was chosen in, and the import keeps this side in line.
 *
 * The bookings here are construction bookings (type 13): 86 "סוג תקלה" > 91 "מיזוג", whose options are 225-228 and אחר (365).
 */
class ImportBookingAppOptionsTest extends ImportJsonTestCase
{
    private const AC_FIELD = 91;
    private const OTHER_AC_FAULT = 365;

    /** The first id the app gives an option it adds: 1-368 are seeded on both sides. */
    private const ADDED_ID = 369;

    /** Imports one file with these bookings; answers with what was counted. */
    private function import(array ...$bookings): array
    {
        return app(ImportBookingService::class)->importChunk($bookings, 0);
    }

    private function namedOption(int $optionId, string $name, ?int $parentOptionId = null, int $formFieldId = self::AC_FIELD): array
    {
        return ['display_name' => $name] + $this->option($optionId, $formFieldId, $parentOptionId);
    }

    /** A construction booking as the app writes it: one chosen option is an object, a path of options is a list. */
    private function faultBooking(int $serialNumber, array $options, array $overrides = []): array
    {
        return $this->bookingRecord($serialNumber, 13, [
            $this->node(85, null, 1, '48'),
            $this->node(87, null, 7, 'המזגן מרעיש, room 12'),
            $this->node(86, null, 5),
            $this->node(self::AC_FIELD, 86, 5, null, $options),
        ], $overrides);
    }

    /** A file made after the options were seeded, so a name in it is newer than the saved one. */
    private function sentIn(int $minutes): array
    {
        return ['updated_at' => (string) now()->addMinutes($minutes)->getTimestamp()];
    }

    private function chosenOptionId(int $serialNumber): ?int
    {
        $id = BookingValue::query()
            ->where('booking_id', Booking::where('serial_number', $serialNumber)->value('id'))
            ->where('form_field_id', self::AC_FIELD)
            ->value('option_field_id');

        return $id === null ? null : (int) $id;
    }

    /** The names the booking page shows for the chosen fault, from the field down to the last option. */
    private function shownFault(int $serialNumber): array
    {
        $fault = collect(app(BookingValueFormatterService::class)->format(Booking::where('serial_number', $serialNumber)->firstOrFail()))->firstWhere('id', 86);
        $names = [];

        for ($node = $fault; $node !== null; $node = $this->firstChild($node)) {
            $names[] = $node['field_display_name'] ?? $node['display_name'];
        }

        return $names;
    }

    private function firstChild(array $node): ?array
    {
        $children = $node['form_fields'] ?? $node['option_fields'] ?? null;

        return $children === null ? null : (array_is_list($children) ? ($children[0] ?? null) : $children);
    }

    public function test_the_other_option_arrives_under_the_id_both_sides_seed(): void
    {
        $stats = $this->import($this->faultBooking(5101, $this->namedOption(self::OTHER_AC_FAULT, 'אחר')));

        $this->assertSame([1, 0], [$stats['created'], $stats['values_skipped']]);
        $this->assertSame(self::OTHER_AC_FAULT, $this->chosenOptionId(5101));
        $this->assertSame(['סוג תקלה', 'מיזוג', 'אחר'], $this->shownFault(5101));
        $this->assertSame('"המזגן מרעיש, room 12"', DB::table('booking_values')->where('form_field_id', 87)->value('value'), 'what the requester had to write next to אחר');
    }

    public function test_an_option_added_in_the_app_is_added_here_with_its_id(): void
    {
        $stats = $this->import($this->faultBooking(5102, $this->namedOption(self::ADDED_ID, 'רעש חזק')));

        $this->assertSame([1, 0], [$stats['created'], $stats['values_skipped']], 'the choice is not lost');

        $added = OptionField::findOrFail(self::ADDED_ID);
        $sibling = OptionField::findOrFail(225);

        $this->assertSame(['רעש חזק', self::AC_FIELD, null, true], [$added->name, (int) $added->form_field_id, $added->option_field_id, $added->is_active]);
        $this->assertSame([(int) $sibling->field_type_id, $sibling->payload_section_id, (int) $sibling->gender], [(int) $added->field_type_id, $added->payload_section_id, (int) $added->gender]);
        $this->assertNotEmpty($added->uuid);
        $this->assertSame(self::ADDED_ID, $this->chosenOptionId(5102));
        $this->assertSame(['סוג תקלה', 'מיזוג', 'רעש חזק'], $this->shownFault(5102));

        $options = OptionField::count();
        $this->import($this->faultBooking(5103, $this->namedOption(self::ADDED_ID, 'רעש חזק')));

        $this->assertSame([$options, self::ADDED_ID], [OptionField::count(), $this->chosenOptionId(5103)], 'the next booking finds it');
    }

    public function test_an_option_renamed_in_the_app_is_renamed_here_and_an_older_file_does_not_take_the_name_back(): void
    {
        $this->import($this->faultBooking(5104, $this->namedOption(226, 'אין חימום'), $this->sentIn(10)));

        $this->assertSame('אין חימום', OptionField::findOrFail(226)->name);
        $this->assertSame(['סוג תקלה', 'מיזוג', 'אין חימום'], $this->shownFault(5104));

        $this->import($this->faultBooking(5105, $this->namedOption(226, 'מזגן לא מחמם'), $this->sentIn(5)));

        $this->assertSame(['אין חימום', 226], [OptionField::findOrFail(226)->name, $this->chosenOptionId(5105)], 'the older file only brings its booking');

        $this->import($this->faultBooking(5106, $this->namedOption(226, 'חימום תקול'), $this->sentIn(20)));

        $this->assertSame('חימום תקול', OptionField::findOrFail(226)->name);
    }

    /** The web reads a file minutes after the app wrote it, so its own clock says nothing about which name is the newest. */
    public function test_a_rename_is_followed_also_when_the_web_reads_both_files_later(): void
    {
        $names = fn (): array => OptionField::whereIn('id', [226, self::ADDED_ID, 370])->orderBy('id')->pluck('name')->all();
        $this->travel(2)->hours();

        $this->import(
            $this->faultBooking(5116, $this->namedOption(self::ADDED_ID, 'רעש חזק'), $this->sentIn(-60)),
            $this->faultBooking(5117, [$this->namedOption(226, 'מזגן לא מחמם'), $this->namedOption(370, 'במצב אוטומטי', 226)], $this->sentIn(-60)),
        );
        $this->import(
            $this->faultBooking(5118, $this->namedOption(self::ADDED_ID, 'רעש ורטט'), $this->sentIn(-50)),
            $this->faultBooking(5119, [$this->namedOption(226, 'אין חימום'), $this->namedOption(370, 'במצב חורף', 226)], $this->sentIn(-50)),
        );

        $this->assertSame(['אין חימום', 'רעש ורטט', 'במצב חורף'], $names(), 'an added option, a parent that just got a sub-option, and the sub-option');

        $this->import($this->faultBooking(5118, $this->namedOption(self::ADDED_ID, 'רעש'), $this->sentIn(-50)));
        $this->import($this->faultBooking(5120, $this->namedOption(self::ADDED_ID, 'רעש חזק'), $this->sentIn(-55)));

        $this->assertSame(['אין חימום', 'רעש', 'במצב חורף'], $names(), 'renamed again with no newer booking in the file, and an older file after it');

        $this->import($this->faultBooking(5121, $this->namedOption(self::ADDED_ID, 'רעש מהמדחס'), $this->sentIn(-40)));

        $this->assertSame(['אין חימום', 'רעש מהמדחס', 'במצב חורף'], $names());
    }

    public function test_a_sub_option_is_added_under_its_parent_also_when_the_parent_is_new(): void
    {
        $this->import(
            $this->faultBooking(5107, [$this->namedOption(226, 'מזגן לא מחמם'), $this->namedOption(self::ADDED_ID, 'במצב אוטומטי', 226)]),
            $this->faultBooking(5108, [$this->namedOption(372, 'רעש'), $this->namedOption(373, 'צפצוף', 372)]),
        );

        $this->assertSame([self::ADDED_ID, 373], [$this->chosenOptionId(5107), $this->chosenOptionId(5108)], 'only the end of the path is the answer');
        $this->assertSame([226, 372], [(int) OptionField::findOrFail(self::ADDED_ID)->option_field_id, (int) OptionField::findOrFail(373)->option_field_id]);
        $this->assertSame([true, true, false], [OptionField::findOrFail(226)->has_category, OptionField::findOrFail(372)->has_category, OptionField::findOrFail(373)->has_category]);
        $this->assertSame(['סוג תקלה', 'מיזוג', 'מזגן לא מחמם', 'במצב אוטומטי'], $this->shownFault(5107));
        $this->assertSame(['סוג תקלה', 'מיזוג', 'רעש', 'צפצוף'], $this->shownFault(5108));
    }

    public function test_an_option_whose_id_is_taken_here_by_another_field_is_kept_once_under_an_id_of_the_web(): void
    {
        (new OptionField(['name' => 'כיבוד קל', 'form_field_id' => 7, 'field_type_id' => 2]))->forceFill(['id' => self::ADDED_ID])->save();

        $this->import($this->faultBooking(5109, $this->namedOption(self::ADDED_ID, 'רעש חזק')));
        $this->import($this->faultBooking(5110, $this->namedOption(self::ADDED_ID, 'רעש חזק')));

        $id = $this->chosenOptionId(5109);

        $this->assertGreaterThanOrEqual(OptionField::WEB_CREATED_FLOOR, $id);
        $this->assertSame($id, $this->chosenOptionId(5110));
        $this->assertSame(1, OptionField::where('form_field_id', self::AC_FIELD)->where('name', 'רעש חזק')->count());
        $this->assertSame('כיבוד קל', OptionField::findOrFail(self::ADDED_ID)->name, 'the other field keeps its option');
    }

    public function test_a_change_record_brings_a_new_option_too(): void
    {
        $this->import($this->faultBooking(5111, $this->namedOption(225, 'מזגן מטפטף')));
        $this->import($this->changeRecord(5111, 1, self::CREATED_AT + 60, [
            $this->node(self::AC_FIELD, 86, 5, null, $this->namedOption(self::ADDED_ID, 'רעש חזק')),
        ]));

        $this->assertSame('רעש חזק', OptionField::findOrFail(self::ADDED_ID)->name);
        $this->assertTrue(BookingValue::where('option_field_id', self::ADDED_ID)->exists());
    }

    public function test_the_officers_of_a_department_option_are_never_taken_for_its_name(): void
    {
        $this->import(
            $this->bookingRecord(5112, 8, [$this->node(107, null, 5, null, $this->namedOption(359, 'מיה ונונו', null, 107))], ['department_id' => 3] + $this->sentIn(10)),
            $this->bookingRecord(5113, 8, [$this->node(107, null, 5, null, $this->namedOption(9000, 'שיר ביטר', null, 107))], ['department_id' => 5] + $this->sentIn(10)),
        );

        $this->assertSame('תקיפה ואש', OptionField::findOrFail(359)->name);
        $this->assertSame(range(357, 362), OptionField::where('form_field_id', 107)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all());
    }

    public function test_an_unknown_option_without_a_name_is_still_skipped(): void
    {
        $stats = $this->import($this->faultBooking(5114, $this->namedOption(self::ADDED_ID, '  ')));

        $this->assertSame([1, 1], [$stats['created'], $stats['values_skipped']]);
        $this->assertNull($this->chosenOptionId(5114));
        $this->assertFalse(OptionField::whereKey(self::ADDED_ID)->exists());
    }

    public function test_an_option_that_another_job_added_a_moment_before_is_used(): void
    {
        OptionField::creating(function (OptionField $option): void {
            DB::table('option_fields')->insertOrIgnore([
                'id' => $option->id, 'uuid' => (string) Str::uuid(), 'name' => $option->name, 'form_field_id' => $option->form_field_id, 'field_type_id' => $option->field_type_id,
            ]);
        });

        $stats = $this->import($this->faultBooking(5115, $this->namedOption(self::ADDED_ID, 'רעש חזק')));

        $this->assertSame([1, 0, 0], [$stats['created'], $stats['failed'], $stats['values_skipped']]);
        $this->assertSame(self::ADDED_ID, $this->chosenOptionId(5115));
        $this->assertSame(1, OptionField::where('name', 'רעש חזק')->count());
    }
}
