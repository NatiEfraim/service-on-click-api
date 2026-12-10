<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Booking;
use App\Models\BookingValue;
use App\Models\FormField;
use App\Models\OptionField;
use App\Models\SyncFile;
use App\Models\User;

/**
 * The form of a booking type is frozen: no field is added, removed, retyped or reordered through the API.
 * On a web-only form an admin or a super admin may rename a field's label and manage the options of a choice field,
 * and what a booking already holds is never lost - an option a booking chose is archived, not deleted.
 * A camp form belongs to the mobile app and is not edited from the web at all.
 */
class FormStructureTest extends ImportJsonTestCase
{
    private const SUPER = '/api/bookings-super-admin-management';
    private const ADMIN_BASE = '/api/bookings-admin-management';
    private const BASE = '/api/bookings-approver-management';

    /** In-unit food booking (type 11) of unit H: fields 6 name, 7 select, 8 amount, 9 date, 10 time. */
    private const FORM = '1/11';

    /** מתן סיווג ביטחוני (14) of unit H: a web-only form, the kind the web still edits. */
    private const WEB_TYPE = 14;
    private const WEB_FORM = '1/14';
    private const INFOSEC_COMMANDER = '1000090';

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    /** @return array<string, mixed> */
    private function settings(string $form = self::FORM): array
    {
        return $this->as(self::SUPER_ADMIN)->getJson(self::BASE . '/settings/' . $form)->assertOk()->json('data');
    }

    private function webField(string $fieldName): FormField
    {
        return FormField::query()
            ->where('booking_type_id', self::WEB_TYPE)
            ->where('unit_id', 1)
            ->where('field_name', $fieldName)
            ->firstOrFail();
    }

    /** @return array<int, array<string, mixed>> the changes queued for the mobile app, oldest first */
    private function queued(): array
    {
        return SyncFile::where('kind', SyncFile::KIND_SYSTEM_CONFIG)->orderBy('id')->get()
            ->flatMap(fn (SyncFile $file): array => json_decode($file->payload, true)['changes'])
            ->all();
    }

    /** A request on the web form, at the start of its route, holding one value. */
    private function bookingHolding(int $formFieldId, ?int $optionId = null): Booking
    {
        $booking = Booking::create([
            'serial_number' => 880000001,
            'unit_id' => 1,
            'booking_type_id' => self::WEB_TYPE,
            'user_id' => User::where('personal_number', self::PLAIN_USER)->value('id'),
            'status_id' => 101,
            'status_source' => 'web',
            'status_changed_at' => now(),
            'version' => 1,
            'is_status_exported' => true,
        ]);

        BookingValue::create(['booking_id' => $booking->id, 'form_field_id' => $formFieldId, 'option_field_id' => $optionId, 'value' => json_encode('x')]);

        return $booking;
    }

    //----------------------------- The structure is frozen ----------------------------//

    public function test_no_field_is_added_removed_retyped_or_reordered_through_the_api(): void
    {
        $before = FormField::query()->where('booking_type_id', 11)->pluck('field_type_id', 'id')->all();

        $gone = [
            ['postJson', self::SUPER . '/form-fields/' . self::FORM, ['field_display_name' => 'שדה חדש', 'field_type_id' => 2]],
            ['deleteJson', self::SUPER . '/form-fields/6', []],
            ['putJson', self::SUPER . '/form-fields/6', ['version' => 1, 'field_type_id' => 6]],
            ['putJson', self::SUPER . '/form-fields/6/editable', ['version' => 1, 'editable' => true]],
            ['putJson', self::SUPER . '/form-fields/' . self::FORM . '/order', ['ids' => [7, 6]]],
        ];

        foreach ($gone as [$method, $url, $body]) {
            $status = $this->as(self::SUPER_ADMIN)->{$method}($url, $body)->status();
            $this->assertContains($status, [404, 405], "{$method} {$url} is still routed");
        }

        $this->assertSame($before, FormField::query()->where('booking_type_id', 11)->pluck('field_type_id', 'id')->all());
        $this->assertSame(0, SyncFile::count(), 'nothing was sent to the app');
    }

    public function test_the_settings_screen_offers_renaming_and_options_but_never_adding_a_field(): void
    {
        $data = $this->settings(self::WEB_FORM);

        $this->assertArrayNotHasKey('field_types', $data, 'the "add a field" type list is gone');

        $byName = collect($data['form_fields'])->keyBy('field_name');

        foreach ($data['form_fields'] as $field) {
            $this->assertArrayNotHasKey('can_change_type', $field);
            $this->assertArrayNotHasKey('can_remove', $field);
            $this->assertArrayHasKey('can_rename', $field);
            $this->assertArrayHasKey('can_manage_options', $field);
        }

        $this->assertTrue($byName['branch']['can_rename'], 'a plain field is renamable');
        $this->assertFalse($byName['branch']['can_manage_options'], 'and holds no options');
        $this->assertTrue($byName['preferred_interview_location']['can_manage_options'], 'the select carries its options');

        $camp = collect($this->settings()['form_fields'])->keyBy('id');
        $this->assertFalse($camp[6]['can_rename'], 'a camp form offers no renaming');
        $this->assertFalse($camp[7]['can_manage_options'], 'and no options');
    }

    public function test_the_settings_screen_says_who_may_replace_the_guidelines_pdf(): void
    {
        $this->assertTrue($this->settings()['can_edit_guidelines'], 'the super admin may');

        $forAdmin = $this->as(self::ADMIN)->getJson(self::BASE . '/settings/' . self::FORM)->assertOk()->json('data');
        $this->assertTrue($forAdmin['can_edit_guidelines'], 'and so may the admin');

        $forApprover = $this->as(self::APPROVER)->getJson(self::BASE . '/settings/' . self::FORM)->assertOk()->json('data');
        $this->assertFalse($forApprover['can_edit_guidelines'], 'an approver may not');
    }

    //----------------------------- Renaming -------------------------------------------//

    public function test_a_label_is_renamed_by_the_super_admin_and_a_web_form_never_reaches_the_app(): void
    {
        $branch = $this->webField('branch');

        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/update-field-label/{$branch->id}", ['field_display_name' => 'ענף מטה'])
            ->assertOk()->assertJsonPath('data.field_display_name', 'ענף מטה');

        $this->assertSame('ענף מטה', $branch->refresh()->field_display_name);
        $this->assertDatabaseHas('audit_log', ['action' => 'config.field.rename', 'entity_id' => (string) $branch->id]);
        $this->assertSame([], $this->queued(), 'a web-only form is never sent to the app');
    }

    public function test_the_admin_renames_a_field_of_a_type_they_administer(): void
    {
        $this->createPerson(self::INFOSEC_COMMANDER, RoleEnum::ADMIN_INFOSEC);
        $branch = $this->webField('branch');

        $this->as(self::INFOSEC_COMMANDER)->putJson(self::ADMIN_BASE . "/update-field-label/{$branch->id}", ['field_display_name' => 'ענף המועמד'])
            ->assertOk()->assertJsonPath('data.field_display_name', 'ענף המועמד');

        $this->assertSame('ענף המועמד', $branch->refresh()->field_display_name);

        // The camp commander's own form belongs to the mobile app.
        $this->as(self::ADMIN)->putJson(self::ADMIN_BASE . '/update-field-label/6', ['field_display_name' => 'שם המזמין'])
            ->assertForbidden();
    }

    public function test_a_label_that_breaks_the_rules_is_refused_and_changes_nothing(): void
    {
        $branch = $this->webField('branch');
        $taken = (string) $this->webField('department')->field_display_name;

        $cases = [
            'a name the form already has' => [$taken, 'כבר קיים שדה בשם זה'],
            'too short' => ['א', 'בין 2 ל-50'],
            'characters that are not allowed' => ['שם <עם> תגית', 'סימני פיסוק'],
        ];

        foreach ($cases as [$label, $message]) {
            $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/update-field-label/{$branch->id}", ['field_display_name' => $label])
                ->assertUnprocessable()
                ->assertJsonPath('message', fn (string $text): bool => str_contains($text, $message));
        }

        $this->assertNotSame($taken, $branch->refresh()->field_display_name);
        $this->assertSame(0, SyncFile::count(), 'and nothing was sent');
    }

    public function test_renaming_to_the_same_label_is_not_a_change(): void
    {
        $branch = $this->webField('branch');

        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER . "/update-field-label/{$branch->id}", ['field_display_name' => $branch->field_display_name])
            ->assertOk();

        $this->assertSame(0, SyncFile::count());
        $this->assertSame(0, \App\Models\AuditLog::where('action', 'config.field.rename')->count());
    }

    //----------------------------- Options that bookings chose ------------------------//

    public function test_an_option_a_booking_chose_is_archived_not_deleted_and_its_values_stay(): void
    {
        $select = $this->webField('preferred_interview_location');
        $option = OptionField::query()->where('form_field_id', $select->id)->where('is_active', true)->whereNull('option_field_id')->orderBy('id')->firstOrFail();
        $booking = $this->bookingHolding($select->id, $option->id);

        $this->as(self::SUPER_ADMIN)->deleteJson(self::SUPER . "/remove-option/{$select->id}", ['option_id' => $option->id])->assertOk();

        $this->assertFalse((bool) $option->refresh()->is_active, 'archived, not deleted');
        $this->assertSame(1, BookingValue::where('booking_id', $booking->id)->where('option_field_id', $option->id)->count(), 'the booking keeps what it chose');

        // Out of the lists the settings screen and the option editor show ...
        $this->assertNotContains($option->id, array_column($this->settings(self::WEB_FORM)['options'], 'id'));
        $this->assertNotContains($option->id, array_column($this->as(self::SUPER_ADMIN)->getJson(self::SUPER . "/get-select-options/{$select->id}")->assertOk()->json('data') ?? [], 'option_id'));

        // ... and still on the booking.
        $detail = $this->as(self::SUPER_ADMIN)->getJson(self::BASE . '/bookings/880000001')->assertOk();
        $this->assertContains($select->id, array_column($detail->json('data.booking_values'), 'form_field_id'));

        $this->assertDatabaseHas('audit_log', ['action' => 'config.options.remove', 'entity_id' => (string) $select->id]);
        $this->assertSame([], $this->queued(), 'a web-only form is never sent to the app');
    }

    public function test_an_option_nobody_chose_is_still_deleted(): void
    {
        $select = $this->webField('preferred_interview_location');

        $optionId = (int) $this->as(self::SUPER_ADMIN)
            ->putJson(self::SUPER . "/update-option/{$select->id}", ['option_name' => 'אפשרות זמנית', 'code' => 'temporary_place', 'has_category' => 0])
            ->assertOk()->json('data.option_id');

        $this->as(self::SUPER_ADMIN)->deleteJson(self::SUPER . "/remove-option/{$select->id}", ['option_id' => $optionId])->assertOk();

        $this->assertNull(OptionField::find($optionId));
        $this->assertSame([], $this->queued(), 'a web-only form is never sent to the app');
    }

    public function test_the_admin_adds_and_renames_an_option_of_a_select_they_administer(): void
    {
        $this->createPerson(self::INFOSEC_COMMANDER, RoleEnum::ADMIN_INFOSEC);
        $select = $this->webField('preferred_interview_location');

        $added = (int) $this->as(self::INFOSEC_COMMANDER)
            ->putJson(self::ADMIN_BASE . "/update-option/{$select->id}", ['option_name' => 'בסיס צפוני', 'code' => 'north_base', 'has_category' => 0])
            ->assertOk()->json('data.option_id');

        $this->as(self::INFOSEC_COMMANDER)
            ->putJson(self::ADMIN_BASE . "/update-option/{$select->id}", ['option_id' => $added, 'option_name' => 'בסיס דרומי', 'has_category' => 0])
            ->assertOk();

        $this->assertSame('בסיס דרומי', OptionField::findOrFail($added)->name);
        $this->assertContains('בסיס דרומי', array_column($this->settings(self::WEB_FORM)['options'], 'name'));

        // The select of the camp commander's own form belongs to the mobile app.
        $this->as(self::ADMIN)->putJson(self::ADMIN_BASE . '/update-option/7', ['option_name' => 'מנה חמה', 'has_category' => 0])
            ->assertForbidden();
    }
}
