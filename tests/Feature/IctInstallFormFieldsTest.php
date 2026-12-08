<?php

namespace Tests\Feature;

use App\Enums\SystemDomainEnum;
use App\Enums\UnitEnum;
use App\Models\Booking;
use App\Models\BookingValue;
use App\Models\FormField;
use App\Models\OptionField;
use App\Support\FieldValueValidator;
use Database\Seeders\ProdSeeders\IctFormFieldSeeder;

/**
 * 2026-12-07: the two installation forms (20 התקנת תוכנה, 21 התקנת מדפסת) take the computer's name in the desk's naming
 * scheme OR its IPv4 address, in one checked field, and end with an optional הערות. The email-fault form (22) keeps its
 * plain computer name.
 */
class IctInstallFormFieldsTest extends ManagementTestCase
{
    private const SOFTWARE_INSTALL = 20;
    private const PRINTER_INSTALL = 21;
    private const EMAIL_FAULT = 22;

    private const NAME_OR_IP_ERROR = 'שם המחשב חייב להתחיל ב-AI0099, AI0099a, AI0058, AI5095 או AI5000, ואחריו מקף ו-4 עד 7 אותיות באנגלית או ספרות - או כתובת IP תקינה';

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function field(int $bookingTypeId, string $name): FormField
    {
        return FormField::query()
            ->where('booking_type_id', $bookingTypeId)
            ->where('unit_id', UnitEnum::H->value)
            ->where('field_name', $name)
            ->firstOrFail();
    }

    private function optionId(int $bookingTypeId, string $fieldName, string $optionName): int
    {
        return (int) OptionField::query()
            ->where('form_field_id', $this->field($bookingTypeId, $fieldName)->id)
            ->where('name', $optionName)
            ->value('id');
    }

    /** A valid התקנת תוכנה plus whatever the test adds, keyed by field id as the screen sends it. @return array{values: array<string, mixed>} */
    private function softwareInstall(array $extra = []): array
    {
        return ['values' => [
            (string) $this->field(self::SOFTWARE_INSTALL, 'network')->id => $this->optionId(self::SOFTWARE_INSTALL, 'network', 'ARMY'),
            (string) $this->field(self::SOFTWARE_INSTALL, 'computer_name')->id => 'AI0099-1234',
            (string) $this->field(self::SOFTWARE_INSTALL, 'software_name')->id => [$this->optionId(self::SOFTWARE_INSTALL, 'software_name', '7-Zip')],
        ] + $extra];
    }

    private function valueOf(string $uuid, FormField $field): ?BookingValue
    {
        return BookingValue::query()
            ->where('booking_id', Booking::where('uuid', $uuid)->value('id'))
            ->where('form_field_id', $field->id)
            ->first();
    }

    //----------------------------- The form ------------------------------------//

    public function test_both_installation_forms_ask_for_a_computer_name_or_ip_and_end_with_optional_notes(): void
    {
        foreach ([self::SOFTWARE_INSTALL, self::PRINTER_INSTALL] as $bookingTypeId) {
            $fields = collect($this->as(self::PLAIN_USER)->getJson("/api/requester/form/{$bookingTypeId}")->assertOk()->json('data'))
                ->keyBy('field_name');

            $computer = $fields['computer_name'];
            $this->assertSame('שם המחשב או כתובת IP', $computer['field_display_name'], "type {$bookingTypeId}");
            $this->assertTrue($computer['is_required']);
            $this->assertSame('text', $computer['field_type']['name']);
            $this->assertSame('למשל AI0099-1234, או כתובת IP כמו 10.0.0.1', $computer['hint']);
            $this->assertSame('יש להזין שם מחשב או כתובת IP', $computer['validations']['required']);
            $this->assertSame('ניתן להזין עד 15 תווים', $computer['validations']['max:15']);
            $this->assertSame([self::NAME_OR_IP_ERROR], array_values(array_filter(
                $computer['validations'],
                fn (string $rule): bool => str_starts_with($rule, 'regex:'),
                ARRAY_FILTER_USE_KEY,
            )), 'one pattern, with its own message');

            $notes = $fields['notes'];
            $this->assertSame('הערות', $notes['field_display_name']);
            $this->assertFalse($notes['is_required']);
            $this->assertSame('text_area', $notes['field_type']['name']);
            $this->assertSame(1, $notes['col_span'], 'the screen widens a text area by itself; a wider span would switch the whole form to four columns');
            $this->assertSame(['string' => 'פורמט אינו תקין', 'max:2000' => 'ניתן להזין עד 2000 תווים'], $notes['validations']);
            $this->assertSame('notes', $fields->sortBy('position')->last()['field_name'], "type {$bookingTypeId}: the last field");
        }

        $fault = $this->field(self::EMAIL_FAULT, 'computer_name');
        $this->assertSame('שם מחשב', $fault->field_display_name, 'the email-fault form is not part of this change');
        $this->assertArrayNotHasKey('max:15', $fault->normalizedValidations());
        $this->assertFalse(FormField::query()->where('booking_type_id', self::EMAIL_FAULT)->where('field_name', 'notes')->exists());
    }

    public function test_the_computer_field_takes_the_five_naming_schemes_or_an_ipv4_address_and_nothing_else(): void
    {
        $accepted = [
            'AI0099-1234', 'AI0099a-1234', 'AI0058-ABCD', 'AI5095-abc1234', 'AI5000-12AB', 'ai0099-x1y2', 'AI0099A-1234',
            '10.0.0.1', '192.168.1.254', '255.255.255.255', '0.0.0.0',
        ];
        $refused = [
            'PC-001', 'AI0099-123', 'AI0099-12345678', 'AI0099_1234', 'AI00991234', 'AI0100-1234', 'AI0099b-1234', 'AI0058a-1234',
            'AI0099-12 34', 'AI0099-12.4', 'AI0099-123א', 'XAI0099-1234',
            '256.1.1.1', '10.0.0', '10.0.0.1.5', '010.0.0.1', '10.0.0.1/24', '10.0.0.1:80', 'fe80::1',
        ];

        foreach ([self::SOFTWARE_INSTALL, self::PRINTER_INSTALL] as $bookingTypeId) {
            $field = $this->field($bookingTypeId, 'computer_name');

            foreach ($accepted as $value) {
                $this->assertSame([], FieldValueValidator::errorsFor($field, $value), "type {$bookingTypeId}: '{$value}' is accepted");
            }

            foreach ($refused as $value) {
                $this->assertContains(self::NAME_OR_IP_ERROR, FieldValueValidator::errorsFor($field, $value), "type {$bookingTypeId}: '{$value}' is refused");
            }
        }
    }

    //----------------------------- The submission ------------------------------//

    public function test_the_server_refuses_a_free_form_name_and_keeps_an_ip_as_typed(): void
    {
        $computer = $this->field(self::PRINTER_INSTALL, 'computer_name');
        $printer = [
            (string) $this->field(self::PRINTER_INSTALL, 'network')->id => $this->optionId(self::PRINTER_INSTALL, 'network', 'ARMY'),
            (string) $this->field(self::PRINTER_INSTALL, 'printer_model')->id => (int) OptionField::query()->where('form_field_id', $this->field(self::PRINTER_INSTALL, 'printer_model')->id)->value('id'),
            (string) $this->field(self::PRINTER_INSTALL, 'install_type')->id => $this->optionId(self::PRINTER_INSTALL, 'install_type', 'מדפסת חדשה'),
        ];

        $before = Booking::count();

        $this->as(self::PLAIN_USER)
            ->postJson('/api/bookings/' . self::PRINTER_INSTALL, ['values' => $printer + [(string) $computer->id => 'PC-001']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(["values.{$computer->id}" => self::NAME_OR_IP_ERROR]);

        $this->assertSame($before, Booking::count(), 'a refused submission creates nothing');

        $uuid = $this->as(self::PLAIN_USER)
            ->postJson('/api/bookings/' . self::PRINTER_INSTALL, ['values' => $printer + [(string) $computer->id => '10.20.30.40']])
            ->assertCreated()
            ->json('data.uuid');

        $this->assertSame('10.20.30.40', $this->valueOf($uuid, $computer)?->value);
    }

    public function test_the_notes_are_optional_and_the_desk_reads_them_when_written(): void
    {
        $notes = $this->field(self::SOFTWARE_INSTALL, 'notes');

        $quiet = $this->as(self::PLAIN_USER)
            ->postJson('/api/bookings/' . self::SOFTWARE_INSTALL, $this->softwareInstall())
            ->assertCreated()
            ->json('data.uuid');
        $this->assertNull($this->valueOf($quiet, $notes), 'no note, no row');

        $text = "נא להתקין גם את חבילת השפה העברית.\nזמין בטלפון 03-1234567 (אחרי 14:00)";
        $uuid = $this->as(self::PLAIN_USER)
            ->postJson('/api/bookings/' . self::SOFTWARE_INSTALL, $this->softwareInstall([(string) $notes->id => $text]))
            ->assertCreated()
            ->json('data.uuid');

        $mine = collect($this->as(self::PLAIN_USER)->getJson("/api/bookings/{$uuid}")->assertOk()->json('data.booking_values'))
            ->firstWhere('form_field_id', $notes->id);
        $this->assertSame('הערות', $mine['field_display_name']);
        $this->assertSame($text, $mine['value']);

        $desk = collect($this->as(self::VICE_APPROVER)->getJson("/api/bookings-approver-management/bookings/{$uuid}")->assertOk()->json('data.booking_values'))
            ->firstWhere('form_field_id', $notes->id);
        $this->assertSame($text, $desk['value'], 'the desk sees the note on the request');

        $this->as(self::PLAIN_USER)
            ->postJson('/api/bookings/' . self::SOFTWARE_INSTALL, $this->softwareInstall([(string) $notes->id => str_repeat('א', 2001)]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(["values.{$notes->id}" => 'ניתן להזין עד 2000 תווים']);
    }

    //----------------------------- The upgrade ---------------------------------//

    public function test_reseeding_a_live_database_upgrades_the_field_in_place_and_adds_the_notes_inside_the_ict_block(): void
    {
        $computer = $this->field(self::SOFTWARE_INSTALL, 'computer_name');

        // What the live databases hold before this change: a plain computer name and no notes.
        $computer->forceFill([
            'field_display_name' => 'שם מחשב',
            'field_validations' => ['required' => 'יש להזין שם מחשב', 'string' => 'פורמט אינו תקין', 'max:255' => 'ניתן להזין עד 255 תווים'],
            'hint' => null,
        ])->save();
        $oldNotes = FormField::query()->whereIn('booking_type_id', [self::SOFTWARE_INSTALL, self::PRINTER_INSTALL])->where('field_name', 'notes')->pluck('id');
        BookingValue::query()->whereIn('form_field_id', $oldNotes)->delete();
        FormField::query()->whereKey($oldNotes)->delete();

        $this->seed(IctFormFieldSeeder::class);

        $upgraded = $this->field(self::SOFTWARE_INSTALL, 'computer_name');
        $this->assertSame((int) $computer->id, (int) $upgraded->id, 'the same row, so earlier requests keep pointing at it');
        $this->assertSame('שם המחשב או כתובת IP', $upgraded->field_display_name);
        $this->assertSame('ניתן להזין עד 15 תווים', $upgraded->normalizedValidations()['max:15'] ?? null);
        $this->assertArrayNotHasKey('max:255', $upgraded->normalizedValidations());

        [$floor, $ceiling] = SystemDomainEnum::ICT->fieldRange();
        $ictIds = FormField::query()->whereBetween('id', [$floor, $ceiling])->pluck('id')->map(fn ($id): int => (int) $id);

        foreach ([self::SOFTWARE_INSTALL, self::PRINTER_INSTALL] as $bookingTypeId) {
            $notes = $this->field($bookingTypeId, 'notes');
            $this->assertGreaterThanOrEqual($floor, (int) $notes->id);
            $this->assertLessThanOrEqual($ceiling, (int) $notes->id);
        }

        $this->assertSame(
            [(int) $this->field(self::SOFTWARE_INSTALL, 'notes')->id, (int) $this->field(self::PRINTER_INSTALL, 'notes')->id],
            $ictIds->sort()->values()->slice(-2)->values()->all(),
            'the notes take the next free ids; every older field keeps its own'
        );
    }
}
