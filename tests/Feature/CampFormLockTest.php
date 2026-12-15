<?php

namespace Tests\Feature;

use App\Enums\BookingTypeEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\RoleEnum;
use App\Enums\UnitEnum;
use App\Models\FormField;
use App\Models\OptionField;
use App\Models\SyncFile;

/** The nine camp forms belong to the mobile app: nobody edits their labels, "required" flags or options from the web. */
class CampFormLockTest extends ManagementTestCase
{
    private const ADMIN_BASE = '/api/bookings-admin-management';
    private const SUPER_BASE = '/api/bookings-super-admin-management';

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    /** A field of the camp commander's own unit that the old rules let them rename - only the camp rule refuses it now. */
    private function campField(BookingTypeEnum $type): FormField
    {
        return FormField::query()
            ->where('booking_type_id', $type->getBookingTypeId())
            ->where('unit_id', UnitEnum::H->value)
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->first(fn (FormField $field): bool => !$field->isMobileOwned())
            ?? $this->fail("no editable field on the {$type->name} form");
    }

    /** A plain choice list of a camp form in the commander's unit - one the option editor used to take. */
    private function campChoiceField(): FormField
    {
        return FormField::query()
            ->whereIn('booking_type_id', BookingTypeEnum::mobileSyncedIds())
            ->where('unit_id', UnitEnum::H->value)
            ->whereIn('field_type_id', FieldTypeEnum::choiceListTypeIds())
            ->whereNull('options_source')
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->first(fn (FormField $field): bool => !$field->isMobileOwned() && !$field->isHandlerField())
            ?? $this->fail('no plain choice list on a camp form');
    }

    private function configQueued(): int
    {
        return SyncFile::query()->where('kind', SyncFile::KIND_SYSTEM_CONFIG)->count();
    }

    public function test_the_camp_commander_cannot_rename_a_field_of_a_camp_form_or_make_it_required(): void
    {
        $field = $this->campField(BookingTypeEnum::CAR_BOOKING);
        $label = (string) $field->field_display_name;
        $required = (bool) $field->is_required;

        $this->as(self::ADMIN)->putJson(self::ADMIN_BASE . "/update-field-label/{$field->id}", [
            'field_display_name' => 'שם חדש לשדה', 'is_required' => !$required,
        ])->assertForbidden();

        $field->refresh();
        $this->assertSame($label, (string) $field->field_display_name);
        $this->assertSame($required, (bool) $field->is_required);
    }

    public function test_not_even_the_super_admin_edits_a_camp_form(): void
    {
        $field = $this->campField(BookingTypeEnum::CONSTRUCTION_BOOKING);
        $label = (string) $field->field_display_name;

        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER_BASE . "/update-field-label/{$field->id}", [
            'field_display_name' => 'שם חדש לשדה',
        ])->assertForbidden();

        $this->assertSame($label, (string) $field->refresh()->field_display_name);
    }

    public function test_the_options_of_a_camp_form_are_not_edited_from_the_web_and_the_app_hears_nothing(): void
    {
        $field = $this->campChoiceField();
        $queued = $this->configQueued();

        $this->as(self::ADMIN)->putJson(self::ADMIN_BASE . "/update-option/{$field->id}", ['option_name' => 'אפשרות חדשה'])
            ->assertForbidden();
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER_BASE . "/update-option/{$field->id}", ['option_name' => 'אפשרות חדשה'])
            ->assertForbidden();

        $this->assertFalse(OptionField::query()->where('form_field_id', $field->id)->where('name', 'אפשרות חדשה')->exists());

        $existing = OptionField::query()->where('form_field_id', $field->id)->where('is_active', true)->first();

        if ($existing !== null) {
            $this->as(self::ADMIN)->deleteJson(self::ADMIN_BASE . "/remove-option/{$field->id}", ['option_id' => $existing->id])
                ->assertForbidden();
            $this->assertTrue((bool) $existing->refresh()->is_active, 'the option is still offered');
        }

        $this->assertSame($queued, $this->configQueued(), 'nothing is queued for the app');
    }

    public function test_the_settings_of_a_camp_type_offer_no_edit_at_all(): void
    {
        $typeId = BookingTypeEnum::CAR_BOOKING->getBookingTypeId();

        $settings = $this->as(self::ADMIN)
            ->getJson('/api/bookings-approver-management/settings/' . UnitEnum::H->value . "/{$typeId}")
            ->assertOk()
            ->json('data');

        $this->assertNotEmpty($settings['form_fields']);

        foreach ($settings['form_fields'] as $field) {
            $this->assertFalse($field['can_rename'], "field {$field['id']} offers no rename");
            $this->assertFalse($field['can_edit_required'], "field {$field['id']} offers no required flag");
            $this->assertFalse($field['can_manage_options'], "field {$field['id']} offers no options");
        }

        $this->assertFalse($settings['can_edit_attachments_required']);
    }

    public function test_an_infosec_form_is_still_edited_by_its_commander(): void
    {
        $this->createPerson('1000070', RoleEnum::ADMIN_INFOSEC);

        $branch = FormField::query()
            ->where('booking_type_id', BookingTypeEnum::CLEARANCE_GRANT_BOOKING->getBookingTypeId())
            ->where('field_name', 'branch')
            ->firstOrFail();

        $this->as('1000070')->putJson(self::ADMIN_BASE . "/update-field-label/{$branch->id}", [
            'field_display_name' => 'ענף מטה',
        ])->assertOk()->assertJsonPath('data.field_display_name', 'ענף מטה');

        $shown = collect($this->as('1000070')
            ->getJson('/api/bookings-approver-management/settings/' . UnitEnum::H->value . '/' . BookingTypeEnum::CLEARANCE_GRANT_BOOKING->getBookingTypeId())
            ->assertOk()
            ->json('data.form_fields'))->firstWhere('id', $branch->id);

        $this->assertTrue($shown['can_rename']);
        $this->assertTrue($shown['can_edit_required']);
    }
}
