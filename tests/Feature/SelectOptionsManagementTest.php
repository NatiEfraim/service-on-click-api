<?php

namespace Tests\Feature;

use App\Enums\BookingTypeEnum;
use App\Enums\RoleEnum;
use App\Models\FormField;
use App\Models\OptionField;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The choice-list editor on the admin door (2026-12-01): the commander of a web-only form manages the select options
 * of a booking type they administer, in their own unit (a camp form belongs to the mobile app and is locked, 2026-12-08);
 * the super admin keeps the super-admin door. What is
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

    public function test_a_commander_manages_the_choices_of_their_own_form_and_the_requester_form_follows(): void
    {
        $this->createPerson('1000043', RoleEnum::ADMIN_ICT);
        $typeId = BookingTypeEnum::SOFTWARE_INSTALL_BOOKING->getBookingTypeId();
        $select = $this->fieldOf(BookingTypeEnum::SOFTWARE_INSTALL_BOOKING, 'software_name');

        $offered = fn (): array => array_column(
            collect($this->as(self::SUPER_ADMIN)->getJson("/api/requester/form/{$typeId}")->assertOk()->json('data'))
                ->firstWhere('id', $select->id)['options'] ?? [],
            'name'
        );

        // The commander adds a choice...
        $this->as('1000043')->putJson(self::ADMIN_BASE . "/update-option/{$select->id}", [
            'form_field_id' => $select->id,
            'option_name' => 'אפשרות חדשה של מפקד',
        ])->assertOk();

        $added = OptionField::query()->where('form_field_id', $select->id)->where('name', 'אפשרות חדשה של מפקד')->firstOrFail();
        $this->assertTrue((bool) $added->is_active);

        // ...and the requester form offers it at once.
        $this->assertContains('אפשרות חדשה של מפקד', $offered());

        // Removing it takes it off the form: an option no booking used may be deleted outright, a used one is archived.
        $this->as('1000043')->deleteJson(self::ADMIN_BASE . "/remove-option/{$select->id}", ['option_id' => $added->id])->assertOk();
        $this->assertNotContains('אפשרות חדשה של מפקד', $offered());

        $row = OptionField::query()->find($added->id);
        $this->assertTrue($row === null || !$row->is_active, 'the removed option no longer serves the form');

        // The camp admin's own select belongs to the mobile app: nothing is added to it from the web.
        $food = FormField::query()->where('booking_type_id', BookingTypeEnum::IN_UNIT_FOOD_BOOKING->getBookingTypeId())
            ->where('field_type_id', \App\Enums\FieldTypeEnum::SELECT->value)
            ->whereNull('form_field_id')
            ->firstOrFail();

        $this->as(self::ADMIN)->putJson(self::ADMIN_BASE . "/update-option/{$food->id}", [
            'form_field_id' => $food->id,
            'option_name' => 'אפשרות חדשה של מנהל',
        ])->assertForbidden();

        $this->assertFalse(OptionField::query()->where('form_field_id', $food->id)->where('name', 'אפשרות חדשה של מנהל')->exists());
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

    public function test_options_land_only_on_fields_defined_as_choice_lists(): void
    {
        // The declaration CHECKBOX of פתיחת משתמש is binary - "choices" under it are nonsense the form never shows.
        $checkbox = $this->fieldOf(BookingTypeEnum::USER_OPEN_BOOKING, 'security_declaration');
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER_BASE . "/update-option/{$checkbox->id}", [
            'form_field_id' => $checkbox->id,
            'option_name' => 'אפשרות על תיבת סימון',
        ])->assertForbidden()->assertJsonPath('message', 'אפשרויות של שדה זה אינן ניתנות לעריכה במסך זה');

        // A typed field (ענף) all the more so: a field not DEFINED as a choice list can never gain options.
        $text = $this->fieldOf(BookingTypeEnum::USER_OPEN_BOOKING, 'branch');
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER_BASE . "/update-option/{$text->id}", [
            'form_field_id' => $text->id,
            'option_name' => 'אפשרות על שדה טקסט',
        ])->assertForbidden();

        $this->assertSame(0, OptionField::query()->whereIn('form_field_id', [$checkbox->id, $text->id])->count());

        // And the editor's listing offers neither - only the real choice lists.
        $listed = collect($this->as(self::SUPER_ADMIN)->getJson(self::SUPER_BASE . '/index-selects/1/user-open')->assertOk()->json('data.details'))->pluck('id');
        $this->assertNotContains((int) $checkbox->id, $listed->all());
        $this->assertNotContains((int) $text->id, $listed->all());
        $this->assertContains((int) $this->fieldOf(BookingTypeEnum::USER_OPEN_BOOKING, 'network')->id, $listed->all(), 'the real choice list stays');
    }

    public function test_the_infosec_commander_manages_the_clearance_choices_on_the_admin_door(): void
    {
        $this->createDomainPeople();

        $level = $this->fieldOf(BookingTypeEnum::CLEARANCE_GRANT_BOOKING, 'requested_level');

        $this->as(self::INFOSEC_OFFICER)->putJson(self::ADMIN_BASE . "/update-option/{$level->id}", [
            'form_field_id' => $level->id,
            'option_name' => 'סודי במיוחד',
            'code' => 'extra_secret',
        ])->assertOk();

        $this->assertNotNull(OptionField::query()->where('form_field_id', $level->id)->where('name', 'סודי במיוחד')->first());

        // Their writ ends at their own domain: an ICT list refuses them, and the camp admin never touches 14.
        $ict = $this->fieldOf(BookingTypeEnum::SOFTWARE_INSTALL_BOOKING, 'software_name');
        $this->as(self::INFOSEC_OFFICER)->putJson(self::ADMIN_BASE . "/update-option/{$ict->id}", [
            'form_field_id' => $ict->id, 'option_name' => 'ניסיון',
        ])->assertForbidden();
        $this->as(self::ADMIN)->putJson(self::ADMIN_BASE . "/update-option/{$level->id}", [
            'form_field_id' => $level->id, 'option_name' => 'ניסיון',
        ])->assertForbidden();
    }

    /**
     * The commander of a system, not only its officer: on the admin door they add and remove the choices of their
     * own forms exactly as the super admin does, and are turned away from every other system's.
     */
    public function test_the_two_system_commanders_manage_the_choices_of_their_own_forms(): void
    {
        $this->createPerson('1000040', RoleEnum::ADMIN_INFOSEC);
        $this->createPerson('1000041', RoleEnum::ADMIN_ICT);

        $level = $this->fieldOf(BookingTypeEnum::CLEARANCE_GRANT_BOOKING, 'requested_level');
        $software = $this->fieldOf(BookingTypeEnum::SOFTWARE_INSTALL_BOOKING, 'software_name');

        // Each adds a choice to a select of their own domain.
        $this->as('1000040')->putJson(self::ADMIN_BASE . "/update-option/{$level->id}", [
            'form_field_id' => $level->id, 'option_name' => 'סודי ביותר קהילייה', 'code' => 'community',
        ])->assertOk();

        $this->as('1000041')->putJson(self::ADMIN_BASE . "/update-option/{$software->id}", [
            'form_field_id' => $software->id, 'option_name' => 'עורך גרפי',
        ])->assertOk();

        $added = OptionField::query()->where('form_field_id', $level->id)->where('name', 'סודי ביותר קהילייה')->firstOrFail();

        // And removes it again.
        $this->as('1000040')->deleteJson(self::ADMIN_BASE . "/remove-option/{$level->id}", ['option_id' => $added->id])->assertOk();

        // Neither reaches into the other's system, nor into the camp's.
        $this->as('1000040')->putJson(self::ADMIN_BASE . "/update-option/{$software->id}", [
            'form_field_id' => $software->id, 'option_name' => 'ניסיון',
        ])->assertForbidden();

        $this->as('1000041')->putJson(self::ADMIN_BASE . "/update-option/{$level->id}", [
            'form_field_id' => $level->id, 'option_name' => 'ניסיון',
        ])->assertForbidden();

        $food = $this->fieldOf(BookingTypeEnum::IN_UNIT_FOOD_BOOKING, 'refreshments_in_unit_food_booking');
        $this->as('1000040')->putJson(self::ADMIN_BASE . "/update-option/{$food->id}", [
            'form_field_id' => $food->id, 'option_name' => 'ניסיון',
        ])->assertForbidden();
    }

    /**
     * The whole life of a nested choice, done by the commander of the system rather than by the super admin: a
     * category, a child under it, a rename, and removing each in turn. The ICT and ביטחון מידע forms start with no
     * nested choices at all, so this is the path their commanders need and the one nothing may stand in the way of.
     */
    public function test_a_commander_builds_and_takes_apart_a_nested_choice_of_their_own_form(): void
    {
        $this->createPerson('1000042', RoleEnum::ADMIN_INFOSEC);

        $level = $this->fieldOf(BookingTypeEnum::CLEARANCE_GRANT_BOOKING, 'requested_level');
        $url = self::ADMIN_BASE . "/update-option/{$level->id}";

        // A choice that holds others beneath it. The root choices of this field carry codes, so a new root needs one.
        $parentId = $this->as('1000042')->putJson($url, [
            'form_field_id' => $level->id, 'option_name' => 'מסווג מיוחד', 'has_category' => true, 'code' => 'special',
        ])->assertOk()->json('data.option_id');

        $this->assertNotNull($parentId, 'the new choice comes back with its id, so a child can be hung on it');

        // And a child hung on it. A child needs no code of its own: the rule asks it of the root choices only.
        $childId = $this->as('1000042')->putJson($url, [
            'form_field_id' => $level->id, 'option_name' => 'קהילייה', 'parent_option_id' => $parentId, 'has_category' => false,
        ])->assertOk()->json('data.option_id');

        $child = OptionField::query()->findOrFail($childId);
        $this->assertSame((int) $parentId, (int) $child->option_field_id, 'the child really hangs on the category');

        // The child is renamed.
        $this->as('1000042')->putJson($url, [
            'form_field_id' => $level->id, 'option_id' => $childId, 'option_name' => 'קהילייה מורחבת',
            'parent_option_id' => $parentId, 'has_category' => false,
        ])->assertOk();

        $this->assertSame('קהילייה מורחבת', OptionField::query()->findOrFail($childId)->name);

        // The children of a choice are readable by their parent, and the scope lets the commander in by option id.
        $this->as('1000042')->getJson(self::ADMIN_BASE . "/get-siblings-options/{$childId}")->assertOk();

        // The child goes, then the category.
        $this->as('1000042')->deleteJson(self::ADMIN_BASE . "/remove-option/{$level->id}", ['option_id' => $childId])->assertOk();
        $this->as('1000042')->deleteJson(self::ADMIN_BASE . "/remove-option/{$level->id}", ['option_id' => $parentId])->assertOk();

        foreach ([$childId, $parentId] as $goneId) {
            $gone = OptionField::query()->find($goneId);
            $this->assertTrue($gone === null || !$gone->is_active, 'it is out of the form');
        }
    }

    /**
     * The very call the commander was making by hand. It is not the backend that turns them away - it is the door:
     * these same endpoints live under the super admin's prefix as well, and that one is his alone.
     */
    public function test_the_same_call_on_the_super_admins_door_is_the_one_that_refuses_them(): void
    {
        $this->createPerson('1000043', RoleEnum::ADMIN_INFOSEC);

        $level = $this->fieldOf(BookingTypeEnum::CLEARANCE_GRANT_BOOKING, 'requested_level');
        $option = OptionField::query()->where('form_field_id', $level->id)->firstOrFail();

        $this->as('1000043')->deleteJson(self::SUPER_BASE . "/remove-option/{$level->id}", ['option_id' => $option->id])
            ->assertForbidden();

        // The same thing on their own door goes through.
        $this->as('1000043')->deleteJson(self::ADMIN_BASE . "/remove-option/{$level->id}", ['option_id' => $option->id])
            ->assertOk();
    }

    public function test_the_hebrew_label_is_renamable_but_never_the_mobile_contracts(): void
    {
        $this->createPerson('1000032', RoleEnum::ADMIN_ICT);

        // The ICT commander renames a Vatican-locked field and the declaration checkbox of פתיחת משתמש.
        $rank = $this->fieldOf(BookingTypeEnum::USER_OPEN_BOOKING, 'rank');
        $this->as('1000032')->putJson(self::ADMIN_BASE . "/update-field-label/{$rank->id}", ['field_display_name' => 'דרגה צבאית'])
            ->assertOk()->assertJsonPath('data.field_display_name', 'דרגה צבאית');

        $checkbox = $this->fieldOf(BookingTypeEnum::USER_OPEN_BOOKING, 'security_declaration');
        $this->as('1000032')->putJson(self::ADMIN_BASE . "/update-field-label/{$checkbox->id}", [
            'field_display_name' => 'קראתי את נוהל אבטחת המידע ואני מאשר/ת',
        ])->assertOk();

        $byName = collect($this->as(self::PLAIN_USER)->getJson('/api/requester/form/' . BookingTypeEnum::USER_OPEN_BOOKING->getBookingTypeId())->json('data'))->keyBy('field_name');
        $this->assertSame('דרגה צבאית', $byName['rank']['field_display_name']);
        $this->assertSame('קראתי את נוהל אבטחת המידע ואני מאשר/ת', $byName['security_declaration']['field_display_name']);

        // The shared mobile contract keeps its names, even from the super admin; and a blank label is refused.
        $this->as(self::SUPER_ADMIN)->putJson(self::SUPER_BASE . '/update-field-label/106', ['field_display_name' => 'שם אחר'])
            ->assertForbidden();
        $this->as('1000032')->putJson(self::ADMIN_BASE . "/update-field-label/{$rank->id}", ['field_display_name' => ''])->assertUnprocessable();

        // The camp admin holds no admin_{user-open}: the ICT labels are not theirs.
        $this->as(self::ADMIN)->putJson(self::ADMIN_BASE . "/update-field-label/{$rank->id}", ['field_display_name' => 'ניסיון'])->assertForbidden();
    }

    public function test_the_commanders_upload_the_real_guidelines_pdf(): void
    {
        Storage::fake(config('filesystems.storage_service'));
        $this->createPerson('1000033', RoleEnum::ADMIN_ICT);
        $this->createDomainPeople();

        $pdf = UploadedFile::fake()->createWithContent('הנחיות אמיתיות.pdf', "%PDF-1.7\nREAL REGULATIONS BODY\n%%EOF");

        // 2026-12-02: the camp admin updates the guidelines too, beside the two domain commanders - and from that
        // moment every requester reads the upload.
        $this->as(self::ADMIN)->post(self::ADMIN_BASE . '/infosec-guidelines', ['file' => $pdf], ['Accept' => 'application/json'])->assertOk();
        $this->as(self::INFOSEC_OFFICER)->post(self::ADMIN_BASE . '/infosec-guidelines', ['file' => $pdf], ['Accept' => 'application/json'])->assertOk();
        $this->as('1000033')->post(self::ADMIN_BASE . '/infosec-guidelines', ['file' => $pdf], ['Accept' => 'application/json'])->assertOk();

        $served = $this->as(self::PLAIN_USER)->get('/api/requester/infosec-guidelines');
        $served->assertOk();
        $this->assertStringContainsString('REAL REGULATIONS BODY', (string) $served->getContent());
        $this->assertSame('application/pdf', $served->headers->get('Content-Type'));

        // A non-PDF is refused; a plain user never reaches the upload at all (the door's roles).
        $this->as('1000033')->post(self::ADMIN_BASE . '/infosec-guidelines', [
            'file' => UploadedFile::fake()->createWithContent('לא-מסמך.txt', 'סתם טקסט'),
        ], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->as(self::PLAIN_USER)->post(self::ADMIN_BASE . '/infosec-guidelines', ['file' => $pdf], ['Accept' => 'application/json'])->assertForbidden();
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
