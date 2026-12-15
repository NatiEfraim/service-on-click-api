<?php

namespace Tests\Feature;

use App\Enums\BookingTypeEnum;
use App\Enums\RoleEnum;
use App\Models\AuditLog;
use App\Models\FormField;
use App\Models\SyncFile;
use Tests\Feature\ManagementTestCase;

/**
 * The two things the commander of a form decides about each of its fields: what the person filling it in reads,
 * and whether they have to fill it. Both are set from the settings card of their own booking type, and neither
 * reaches a field the mobile app owns.
 *
 * "Required" is the rule the web form is held to. It is not sent to the app, which keeps its own.
 */
class FormFieldSettingsTest extends ManagementTestCase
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

    /** The field as the settings card of its own type shows it. */
    private function asSettingsShows(string $personalNumber, int $bookingTypeId, int $fieldId): array
    {
        $fields = $this->as($personalNumber)
            ->getJson("/api/bookings-approver-management/settings/1/{$bookingTypeId}")
            ->assertOk()
            ->json('data.form_fields');

        return collect($fields)->firstWhere('id', $fieldId) ?? [];
    }

    /** The same field as the person filling the form sees it. */
    private function asTheFormShows(string $personalNumber, int $bookingTypeId, int $fieldId): array
    {
        $fields = $this->as($personalNumber)->getJson("/api/requester/form/{$bookingTypeId}")->assertOk()->json('data');

        return collect($fields)->firstWhere('id', $fieldId) ?? [];
    }

    //----------------------------- Setting the flag -------------------------//

    public function test_the_infosec_commander_makes_a_field_of_their_form_required_and_the_form_says_so(): void
    {
        $this->createPerson('1000060', RoleEnum::ADMIN_INFOSEC);
        // The clearance grant is opened by the קב"ט, not by a plain user.
        $this->createDomainPeople();

        $branch = $this->fieldOf(BookingTypeEnum::CLEARANCE_GRANT_BOOKING, 'branch');
        $typeId = BookingTypeEnum::CLEARANCE_GRANT_BOOKING->getBookingTypeId();

        $this->assertFalse((bool) $branch->is_required, 'it starts optional');
        $this->assertFalse($this->asTheFormShows(self::SECURITY_OFFICER, $typeId, (int) $branch->id)['is_required']);

        $this->as('1000060')->putJson(self::ADMIN_BASE . "/update-field-label/{$branch->id}", [
            'field_display_name' => (string) $branch->field_display_name,
            'is_required' => true,
        ])->assertOk()->assertJsonPath('data.is_required', true);

        $this->assertTrue((bool) $branch->refresh()->is_required, 'the database holds it');

        $shown = $this->asSettingsShows('1000060', $typeId, (int) $branch->id);
        $this->assertTrue($shown['is_required'], 'the settings card holds it');
        $this->assertTrue($shown['can_edit_required'], 'and says the commander may change it');

        $this->assertTrue($this->asTheFormShows(self::SECURITY_OFFICER, $typeId, (int) $branch->id)['is_required'], 'and so does the form itself');
    }

    public function test_the_label_and_the_flag_change_together_in_one_call(): void
    {
        $this->createPerson('1000061', RoleEnum::ADMIN_INFOSEC);

        $branch = $this->fieldOf(BookingTypeEnum::CLEARANCE_GRANT_BOOKING, 'branch');

        $this->as('1000061')->putJson(self::ADMIN_BASE . "/update-field-label/{$branch->id}", [
            'field_display_name' => 'ענף מטה',
            'is_required' => true,
        ])->assertOk()
            ->assertJsonPath('data.field_display_name', 'ענף מטה')
            ->assertJsonPath('data.is_required', true);

        $branch->refresh();
        $this->assertSame('ענף מטה', $branch->field_display_name);
        $this->assertTrue((bool) $branch->is_required);
    }

    public function test_saying_nothing_about_the_flag_leaves_it_as_it_was(): void
    {
        $this->createPerson('1000062', RoleEnum::ADMIN_INFOSEC);

        $level = $this->fieldOf(BookingTypeEnum::CLEARANCE_GRANT_BOOKING, 'requested_level');
        $was = (bool) $level->is_required;

        $this->as('1000062')->putJson(self::ADMIN_BASE . "/update-field-label/{$level->id}", [
            'field_display_name' => 'רמת סיווג',
        ])->assertOk()->assertJsonPath('data.is_required', $was);

        $this->assertSame($was, (bool) $level->refresh()->is_required, 'untouched');
    }

    public function test_a_field_can_be_made_optional_again(): void
    {
        $this->createPerson('1000063', RoleEnum::ADMIN_INFOSEC);

        $level = $this->fieldOf(BookingTypeEnum::CLEARANCE_GRANT_BOOKING, 'requested_level');
        $this->assertTrue((bool) $level->is_required, 'it starts required');

        $this->as('1000063')->putJson(self::ADMIN_BASE . "/update-field-label/{$level->id}", [
            'field_display_name' => (string) $level->field_display_name,
            'is_required' => false,
        ])->assertOk()->assertJsonPath('data.is_required', false);

        $this->assertFalse((bool) $level->refresh()->is_required);
    }

    //----------------------------- The flag has teeth -----------------------//

    public function test_a_field_turned_required_is_then_demanded_of_whoever_fills_the_form(): void
    {
        $this->createPerson('1000064', RoleEnum::ADMIN_INFOSEC);
        $this->createDomainPeople();

        $typeId = BookingTypeEnum::CLEARANCE_GRANT_BOOKING->getBookingTypeId();
        $branch = $this->fieldOf(BookingTypeEnum::CLEARANCE_GRANT_BOOKING, 'branch');

        // Submitting nothing at all names every field that must be filled: not this one yet.
        $before = $this->as(self::SECURITY_OFFICER)->postJson("/api/bookings/{$typeId}", ['values' => []])
            ->assertUnprocessable()->json('errors');

        $this->assertArrayNotHasKey("values.{$branch->id}", (array) $before, 'nobody is asked for it while it is optional');

        $this->as('1000064')->putJson(self::ADMIN_BASE . "/update-field-label/{$branch->id}", [
            'field_display_name' => (string) $branch->field_display_name,
            'is_required' => true,
        ])->assertOk();

        $after = $this->as(self::SECURITY_OFFICER)->postJson("/api/bookings/{$typeId}", ['values' => []])
            ->assertUnprocessable()->json('errors');

        $this->assertArrayHasKey("values.{$branch->id}", (array) $after, 'now it is demanded');
    }

    //----------------------------- Where it stops ---------------------------//

    public function test_a_field_the_mobile_app_owns_refuses_both_changes(): void
    {
        $owned = FormField::query()->where('field_name', 'like', FormField::MOBILE_OWNED_PREFIX . '%')->first();

        if ($owned === null) {
            $this->markTestSkipped('this installation has no mobile-owned field');
        }

        // Even the super admin: the shape of that field is what both sides agreed on.
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER_BASE . "/update-field-label/{$owned->id}", [
            'field_display_name' => 'שם אחר', 'is_required' => true,
        ])->assertForbidden();

        $this->assertSame((bool) $owned->is_required, (bool) $owned->refresh()->is_required, 'nothing moved');
        $this->assertFalse($owned->isMobileOwned() && $owned->is_active, 'these fields are not on a form today anyway');
    }

    public function test_a_commander_cannot_reach_another_systems_form(): void
    {
        $this->createPerson('1000065', RoleEnum::ADMIN_INFOSEC);
        $this->createPerson('1000066', RoleEnum::ADMIN_ICT);

        $infosecField = $this->fieldOf(BookingTypeEnum::CLEARANCE_GRANT_BOOKING, 'branch');
        $ictField = $this->fieldOf(BookingTypeEnum::SOFTWARE_INSTALL_BOOKING, 'software_name');

        // The ICT commander does their own and is refused the other's, and the other way round.
        $this->as('1000066')->putJson(self::ADMIN_BASE . "/update-field-label/{$ictField->id}", [
            'field_display_name' => (string) $ictField->field_display_name, 'is_required' => true,
        ])->assertOk();

        $this->as('1000066')->putJson(self::ADMIN_BASE . "/update-field-label/{$infosecField->id}", [
            'field_display_name' => (string) $infosecField->field_display_name, 'is_required' => true,
        ])->assertForbidden();

        $this->as('1000065')->putJson(self::ADMIN_BASE . "/update-field-label/{$ictField->id}", [
            'field_display_name' => (string) $ictField->field_display_name, 'is_required' => false,
        ])->assertForbidden();
    }

    //----------------------------- What the app hears -----------------------//

    public function test_a_camp_form_is_not_edited_from_the_web_so_the_app_hears_nothing(): void
    {
        // A camp type: its form belongs to the mobile app, so not even its own commander renames a field here.
        $field = $this->fieldOf(BookingTypeEnum::IN_UNIT_FOOD_BOOKING, 'event_name_in_unit_food_booking');
        $label = (string) $field->field_display_name;
        $required = (bool) $field->is_required;
        $queued = SyncFile::query()->where('kind', SyncFile::KIND_SYSTEM_CONFIG)->count();

        $this->as(self::ADMIN)->putJson(self::ADMIN_BASE . "/update-field-label/{$field->id}", [
            'field_display_name' => 'שם אחר לאירוע', 'is_required' => !$required,
        ])->assertForbidden();

        $this->assertSame($label, (string) $field->refresh()->field_display_name, 'the label stays');
        $this->assertSame($required, (bool) $field->is_required, 'and so does the flag');
        $this->assertSame($queued, SyncFile::query()->where('kind', SyncFile::KIND_SYSTEM_CONFIG)->count(), 'nothing is queued for the app');
    }

    public function test_both_changes_are_written_down_separately_in_the_audit(): void
    {
        $this->createPerson('1000067', RoleEnum::ADMIN_INFOSEC);

        $branch = $this->fieldOf(BookingTypeEnum::CLEARANCE_GRANT_BOOKING, 'branch');

        $this->as('1000067')->putJson(self::ADMIN_BASE . "/update-field-label/{$branch->id}", [
            'field_display_name' => 'ענף מטה', 'is_required' => true,
        ])->assertOk();

        $this->assertSame(1, AuditLog::where('action', 'config.field.rename')->count());

        $flag = AuditLog::where('action', 'config.field.required')->firstOrFail();
        $this->assertSame(['is_required' => false], $flag->before);
        $this->assertSame(['is_required' => true], $flag->after);
    }
}
