<?php

namespace Tests\Feature;

use App\Enums\BookingTypeEnum;
use App\Models\FormField;
use App\Models\OptionField;

/**
 * The choice-list editor on the admin door (2026-12-01): an admin - or the ICT desk commander - manages the select
 * options of a booking type they administer, in their own unit; the super admin keeps the super-admin door. What is
 * added here appears on the requester form; what is removed disappears from it (archive: the row stays for old
 * bookings). Handler fields (the רמ"ד תו"ב choices - a shared mobile contract) and org-driven fields are edited by
 * NOBODY on this screen.
 */
class SelectOptionsManagementTest extends ManagementTestCase
{
    private const ADMIN_BASE = '/api/bookings-admin-management';
    private const SUPER_BASE = '/api/bookings-super-admin-management';

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function fieldOf(BookingTypeEnum $type, string $fieldName): FormField
    {
        return FormField::query()
            ->where('booking_type_id', $type->getBookingTypeId())
            ->where('field_name', $fieldName)
            ->firstOrFail();
    }

    public function test_an_admin_manages_the_choices_of_a_type_they_administer(): void
    {
        // The in-unit food select: field 7 (option 3) per the production structure.
        $select = FormField::query()->where('booking_type_id', BookingTypeEnum::IN_UNIT_FOOD_BOOKING->getBookingTypeId())
            ->where('field_type_id', \App\Enums\FieldTypeEnum::SELECT->value)
            ->whereNull('form_field_id')
            ->firstOrFail();

        // The listing opens for the admin on the ADMIN door and carries the select.
        $fields = $this->as(self::ADMIN)->getJson(self::ADMIN_BASE . '/index-selects/1/in-unit-food-booking')
            ->assertOk()->json('data.details');
        $this->assertNotNull(collect($fields)->firstWhere('id', $select->id));

        // The admin adds a choice...
        $this->as(self::ADMIN)->putJson(self::ADMIN_BASE . "/update-option/{$select->id}", [
            'form_field_id' => $select->id,
            'option_name' => 'אפשרות חדשה של מנהל',
        ])->assertOk();

        $added = OptionField::query()->where('form_field_id', $select->id)->where('name', 'אפשרות חדשה של מנהל')->first();
        $this->assertNotNull($added);
        $this->assertTrue((bool) $added->is_active);

        // ...and the requester form offers it at once.
        $formField = collect($this->as(self::PLAIN_USER)->getJson('/api/requester/form/' . BookingTypeEnum::IN_UNIT_FOOD_BOOKING->getBookingTypeId())->json('data'))
            ->firstWhere('id', $select->id);
        $this->assertContains('אפשרות חדשה של מנהל', array_column($formField['options'], 'name'));

        // Removing it takes it off the form - but keeps the row (archive, never delete).
        $this->as(self::ADMIN)->deleteJson(self::ADMIN_BASE . "/remove-option/{$select->id}", ['option_id' => $added->id])->assertOk();

        $formField = collect($this->as(self::PLAIN_USER)->getJson('/api/requester/form/' . BookingTypeEnum::IN_UNIT_FOOD_BOOKING->getBookingTypeId())->json('data'))
            ->firstWhere('id', $select->id);
        $this->assertNotContains('אפשרות חדשה של מנהל', array_column($formField['options'] ?? [], 'name'));

        // Off the form either way: an option no booking ever used may be deleted outright; a used one is archived.
        $row = OptionField::query()->find($added->id);
        $this->assertTrue($row === null || !$row->is_active, 'the removed option no longer serves the form');
    }

    public function test_an_admin_is_refused_on_a_type_they_do_not_administer(): void
    {
        // The ICT types carry admin_ict, not admin: the camp admin manages none of them.
        $ictSelect = $this->fieldOf(BookingTypeEnum::SOFTWARE_INSTALL_BOOKING, 'software_name');

        $this->as(self::ADMIN)->getJson(self::ADMIN_BASE . '/index-selects/1/software-install')->assertForbidden();
        $this->as(self::ADMIN)->putJson(self::ADMIN_BASE . "/update-option/{$ictSelect->id}", [
            'form_field_id' => $ictSelect->id,
            'option_name' => 'ניסיון',
        ])->assertForbidden();

        // The super admin manages everything - on the super-admin door as before.
        $this->as(self::SUPER_ADMIN)->getJson(self::SUPER_BASE . '/index-selects/1/software-install')->assertOk();

        // An approver never enters the admin door at all.
        $this->as(self::APPROVER)->getJson(self::ADMIN_BASE . '/index-selects/1/in-unit-food-booking')->assertForbidden();
    }

    public function test_nobody_edits_a_handler_fields_choices_or_an_org_driven_field(): void
    {
        // The רמ"ד תו"ב choice of out-unit food (field 106): its options are a shared contract with the mobile app.
        $handler = FormField::query()->findOrFail(106);

        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER_BASE . "/update-option/{$handler->id}", [
            'form_field_id' => $handler->id,
            'option_name' => 'מחלקה חדשה',
        ])->assertForbidden();

        $option = OptionField::query()->where('form_field_id', $handler->id)->orderBy('id')->firstOrFail();
        $this->as(self::SUPER_ADMIN)->deleteJson(self::SUPER_BASE . "/remove-option/{$handler->id}", ['option_id' => $option->id])->assertForbidden();
        $this->assertTrue((bool) $option->fresh()->is_active, 'nothing was touched');

        // The org-driven unit field of פתיחת משתמש has no option rows to edit.
        $unitField = $this->fieldOf(BookingTypeEnum::USER_OPEN_BOOKING, 'unit');
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER_BASE . "/update-option/{$unitField->id}", [
            'form_field_id' => $unitField->id,
            'option_name' => 'יחידה',
        ])->assertForbidden();

        // And neither shows up in the editor's listing.
        $listed = collect($this->as(self::SUPER_ADMIN)->getJson(self::SUPER_BASE . '/index-selects/1/out-unit-food-booking')->assertOk()->json('data.details'))->pluck('id');
        $this->assertNotContains(106, $listed->all());

        $listedOpen = collect($this->as(self::SUPER_ADMIN)->getJson(self::SUPER_BASE . '/index-selects/1/user-open')->assertOk()->json('data.details'))->pluck('id');
        $this->assertNotContains((int) $unitField->id, $listedOpen->all());
        $this->assertNotContains((int) $this->fieldOf(BookingTypeEnum::USER_OPEN_BOOKING, 'department')->id, $listedOpen->all());
    }

    public function test_the_username_prefix_options_are_manageable_like_any_select(): void
    {
        $prefix = $this->fieldOf(BookingTypeEnum::USER_RENAME_BOOKING, 'username_prefix');

        // The ICT desk's choices are the super admin's to manage (the camp admin holds no admin_{23}).
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER_BASE . "/update-option/{$prefix->id}", [
            'form_field_id' => $prefix->id,
            'option_name' => 'קידומת שלישית',
        ])->assertOk();

        $field = collect($this->as(self::PLAIN_USER)->getJson('/api/requester/form/' . BookingTypeEnum::USER_RENAME_BOOKING->getBookingTypeId())->json('data'))
            ->firstWhere('field_name', 'username_prefix');

        $this->assertContains('קידומת שלישית', array_column($field['options'], 'name'));
    }
}
