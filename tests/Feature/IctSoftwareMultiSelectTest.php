<?php

namespace Tests\Feature;

use App\Enums\FieldTypeEnum;
use App\Enums\RoleEnum;
use App\Enums\UnitEnum;
use App\Models\Booking;
use App\Models\BookingType;
use App\Models\BookingValue;
use App\Models\FormField;
use App\Models\OptionField;
use Database\Seeders\ProdSeeders\IctFormFieldSeeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;

/**
 * 2026-12-07: שם התוכנה of התקנת תוכנה (20) is a multi-select - several programs in one request, each kept as its own
 * booking_values row - and every page of the people who stand over that form keeps working: the super admin, the
 * מפקד תקשוב (admin_ict) who owns it, and the מפקד ביטחון מידע (admin_infosec) who may only open it as a requester.
 */
class IctSoftwareMultiSelectTest extends ManagementTestCase
{
    private const SOFTWARE_INSTALL = 20;
    private const CLEARANCE_GRANT = 14;

    private const BASE = '/api/bookings-approver-management';
    private const ADMIN_BASE = '/api/bookings-admin-management';
    private const SUPER_BASE = '/api/bookings-super-admin-management';

    private const ICT_COMMANDER = '1000040';
    private const INFOSEC_COMMANDER = '1000041';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPerson(self::ICT_COMMANDER, RoleEnum::ADMIN_ICT);
        $this->createPerson(self::INFOSEC_COMMANDER, RoleEnum::ADMIN_INFOSEC);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function field(string $name, int $bookingTypeId = self::SOFTWARE_INSTALL): FormField
    {
        return FormField::query()
            ->where('booking_type_id', $bookingTypeId)
            ->where('unit_id', UnitEnum::H->value)
            ->where('field_name', $name)
            ->firstOrFail();
    }

    private function optionId(string $fieldName, string $optionName): int
    {
        return (int) OptionField::query()
            ->where('form_field_id', $this->field($fieldName)->id)
            ->where('name', $optionName)
            ->value('id');
    }

    /** @param list<string> $names */
    private function programs(array $names): array
    {
        return array_map(fn (string $name): int => $this->optionId('software_name', $name), $names);
    }

    private function submit(string $personalNumber, mixed $software): TestResponse
    {
        return $this->as($personalNumber)->postJson('/api/bookings/' . self::SOFTWARE_INSTALL, ['values' => [
            (string) $this->field('network')->id => $this->optionId('network', 'ARMY'),
            (string) $this->field('computer_name')->id => 'AI0099-1234',
            (string) $this->field('software_name')->id => $software,
        ]]);
    }

    /** The programs a booking shows, read from booking_values exactly as both screens receive them. @return list<string> */
    private function shownPrograms(array $bookingValues): array
    {
        $node = collect($bookingValues)->firstWhere('field_name', 'software_name');
        $this->assertIsArray($node['option_fields'] ?? null, 'a multi-select comes back as a list of options');
        $this->assertTrue(array_is_list($node['option_fields']));

        return array_column($node['option_fields'], 'display_name');
    }

    /** @return list<int> */
    private function storedOptionIds(string $uuid): array
    {
        return BookingValue::query()
            ->where('booking_id', Booking::where('uuid', $uuid)->value('id'))
            ->where('form_field_id', $this->field('software_name')->id)
            ->orderBy('id')
            ->pluck('option_field_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    private function routeName(int $bookingTypeId): string
    {
        return str_replace('_', '-', (string) BookingType::query()->whereKey($bookingTypeId)->value('name'));
    }

    //----------------------------- The form and the request ------------------------------------//

    public function test_the_form_offers_the_software_as_a_multi_select_of_plain_choices(): void
    {
        $software = collect($this->as(self::PLAIN_USER)->getJson('/api/requester/form/' . self::SOFTWARE_INSTALL)->assertOk()->json('data'))
            ->firstWhere('field_name', 'software_name');

        $this->assertSame(['id' => FieldTypeEnum::MULTI_SELECT->value, 'name' => 'multi_select'], $software['field_type']);
        $this->assertSame('שם התוכנה', $software['field_display_name']);
        $this->assertTrue($software['is_required']);
        $this->assertSame('ניתן לבחור יותר מתוכנה אחת', $software['hint']);
        $this->assertSame(['required' => 'יש לבחור לפחות תוכנה אחת'], $software['validations']);
        $this->assertSame(['Microsoft Office', 'Adobe Acrobat Reader', 'Google Chrome', '7-Zip', 'Notepad++'], array_column($software['options'], 'name'));

        foreach ($software['options'] as $option) {
            $this->assertNull($option['children'], "{$option['name']}: a flat list");
            $this->assertFalse($option['is_input'], "{$option['name']}: nothing to type");
        }
    }

    public function test_several_programs_are_kept_one_row_each_and_shown_by_name_on_both_screens(): void
    {
        $picked = $this->programs(['7-Zip', 'Notepad++']);

        $uuid = $this->submit(self::PLAIN_USER, $picked)->assertCreated()->json('data.uuid');

        $this->assertSame($picked, $this->storedOptionIds($uuid), 'one row per program, the way the mobile import stores a multi-select');
        $this->assertSame(
            [null, null],
            BookingValue::query()->where('booking_id', Booking::where('uuid', $uuid)->value('id'))->where('form_field_id', $this->field('software_name')->id)->pluck('value')->all()
        );

        $this->assertSame(['7-Zip', 'Notepad++'], $this->shownPrograms($this->as(self::PLAIN_USER)->getJson("/api/bookings/{$uuid}")->assertOk()->json('data.booking_values')));
        $this->assertSame(['7-Zip', 'Notepad++'], $this->shownPrograms($this->as(self::VICE_APPROVER)->getJson(self::BASE . "/bookings/{$uuid}")->assertOk()->json('data.booking_values')));
    }

    public function test_the_server_checks_every_program_it_is_sent(): void
    {
        $key = 'values.' . $this->field('software_name')->id;
        $before = Booking::count();

        $this->submit(self::PLAIN_USER, [])->assertUnprocessable()->assertJsonValidationErrors([$key => 'יש לבחור לפחות תוכנה אחת']);
        $this->submit(self::PLAIN_USER, [''])->assertUnprocessable()->assertJsonValidationErrors([$key => 'יש לבחור לפחות תוכנה אחת']);
        $this->submit(self::PLAIN_USER, ['abc'])->assertUnprocessable()->assertJsonValidationErrors([$key => 'ערך לא תקין עבור שדה "שם התוכנה"']);
        $this->submit(self::PLAIN_USER, [[1, 2]])->assertUnprocessable()->assertJsonValidationErrors([$key]);

        // An option of another field (רשת) is not a program.
        $this->submit(self::PLAIN_USER, [$this->optionId('network', 'ARMY')])->assertUnprocessable()->assertJsonValidationErrors([$key]);

        // An archived program refuses the whole request, even next to a good one.
        $chrome = $this->optionId('software_name', 'Google Chrome');
        OptionField::query()->whereKey($chrome)->update(['is_active' => false]);
        $this->submit(self::PLAIN_USER, [...$this->programs(['7-Zip']), $chrome])->assertUnprocessable()->assertJsonValidationErrors([$key]);

        $this->assertSame($before, Booking::count(), 'a refused request creates nothing');
    }

    public function test_the_screens_multipart_form_arrives_as_a_list(): void
    {
        $picked = $this->programs(['Microsoft Office', 'Google Chrome']);

        // What FormData sends: values[3003][]=…, every value a string.
        $uuid = $this->as(self::PLAIN_USER)->post('/api/bookings/' . self::SOFTWARE_INSTALL, ['values' => [
            (string) $this->field('network')->id => (string) $this->optionId('network', 'ARMY'),
            (string) $this->field('computer_name')->id => 'AI0099-1234',
            (string) $this->field('software_name')->id => array_map('strval', $picked),
        ]], ['Accept' => 'application/json'])->assertCreated()->json('data.uuid');

        $this->assertSame($picked, $this->storedOptionIds($uuid));
    }

    public function test_a_program_sent_twice_counts_once_and_a_lone_id_is_a_list_of_one(): void
    {
        [$zip] = $this->programs(['7-Zip']);

        $twice = $this->submit(self::PLAIN_USER, [$zip, (string) $zip])->assertCreated()->json('data.uuid');
        $this->assertSame([$zip], $this->storedOptionIds($twice));

        // The shape the single select used to send - a screen that has not switched yet still gets through.
        $lone = $this->submit(self::PLAIN_USER, (string) $zip)->assertCreated()->json('data.uuid');
        $this->assertSame([$zip], $this->storedOptionIds($lone));
    }

    //----------------------------- Every page, per role ------------------------------------//

    /**
     * The super admin and the מפקד תקשוב own the form: the requester screen, the list and the card of others'
     * requests, the settings card, the choices editor (each on their own door), the label, the report with its export
     * and the dashboards - all of it with the multi-select in place.
     */
    public function test_the_super_admin_and_the_ict_commander_run_every_page_of_the_form(): void
    {
        Storage::fake('minio');
        config([
            'filesystems.storage_service' => 'minio',
            'filesystems.disks.minio.bucket' => 'srvonclick-bucket',
            'app.prod_stage' => true,
        ]);

        $software = $this->field('software_name');
        $route = $this->routeName(self::SOFTWARE_INSTALL);
        $others = $this->submit(self::PLAIN_USER, $this->programs(['Microsoft Office', '7-Zip']))->assertCreated()->json('data.uuid');

        foreach ([self::SUPER_ADMIN => self::SUPER_BASE, self::ICT_COMMANDER => self::ADMIN_BASE] as $person => $door) {
            $person = (string) $person;

            // Their own request, from the requester screen.
            $form = collect($this->as($person)->getJson('/api/requester/form/' . self::SOFTWARE_INSTALL)->assertOk()->json('data'));
            $this->assertSame('multi_select', $form->firstWhere('field_name', 'software_name')['field_type']['name'], $person);

            $own = $this->submit($person, $this->programs(['Google Chrome', 'Notepad++']))->assertCreated()->json('data.uuid');
            $this->assertSame(['Google Chrome', 'Notepad++'], $this->shownPrograms($this->as($person)->getJson("/api/bookings/{$own}")->assertOk()->json('data.booking_values')), $person);
            $this->as($person)->getJson('/api/bookings/my-bookings')->assertOk();

            // The requests of others: the list and the card.
            $listed = collect($this->as($person)->getJson(self::BASE . '/bookings?per_page=100&types=' . self::SOFTWARE_INSTALL)->assertOk()->json('data'))->pluck('uuid');
            $this->assertContains($others, $listed->all(), $person);
            $this->assertSame(['Microsoft Office', '7-Zip'], $this->shownPrograms($this->as($person)->getJson(self::BASE . "/bookings/{$others}")->assertOk()->json('data.booking_values')), $person);

            // The settings card: still a choice list they manage, with its five programs, used by the requests above.
            $settings = $this->as($person)->getJson(self::BASE . '/settings/1/' . self::SOFTWARE_INSTALL)->assertOk()->json('data');
            $row = collect($settings['form_fields'])->firstWhere('field_name', 'software_name');
            $this->assertSame(FieldTypeEnum::MULTI_SELECT->value, $row['field_type_id'], $person);
            $this->assertTrue($row['can_manage_options'], $person);
            $this->assertTrue($row['can_rename'], $person);
            $this->assertGreaterThanOrEqual(2, $row['used_by'], 'counted per request, not per program');
            $this->assertCount(5, collect($settings['options'])->where('form_field_id', $software->id));

            // The choices editor on their own door: listed, loaded, an option added and removed again, the label kept.
            $editor = collect($this->as($person)->getJson("{$door}/index-selects/1/{$route}")->assertOk()->json('data.details'))->pluck('id');
            $this->assertContains((int) $software->id, $editor->map(fn ($id): int => (int) $id)->all(), $person);
            $this->as($person)->getJson("{$door}/get-select-options/{$software->id}")->assertOk();

            $name = "תוכנה חדשה {$person}";
            $this->as($person)->putJson("{$door}/update-option/{$software->id}", ['form_field_id' => $software->id, 'option_name' => $name])->assertOk();
            $added = OptionField::query()->where('form_field_id', $software->id)->where('name', $name)->firstOrFail();
            $this->assertContains($name, array_column(collect($this->as(self::PLAIN_USER)->getJson('/api/requester/form/' . self::SOFTWARE_INSTALL)->json('data'))->firstWhere('field_name', 'software_name')['options'], 'name'));
            $this->as($person)->deleteJson("{$door}/remove-option/{$software->id}", ['option_id' => $added->id])->assertOk();

            $this->as($person)->putJson("{$door}/update-field-label/{$software->id}", ['field_display_name' => 'שם התוכנה', 'is_required' => true])->assertOk();

            // The report, its export and the dashboards.
            $this->as($person)->getJson(self::ADMIN_BASE . '/bookings-report?per_page=100')->assertOk();
            $this->as($person)->postJson(self::ADMIN_BASE . '/bookings-report/export', ['from_created_at' => now()->subDay()->toDateString(), 'to_created_at' => now()->addDay()->toDateString()])->assertOk();
            $this->as($person)->getJson(self::BASE . '/domain-dashboard?types=' . self::SOFTWARE_INSTALL)->assertOk();
            $this->as($person)->getJson(self::BASE . '/overview')->assertOk();
            $this->as($person)->getJson(self::ADMIN_BASE . '/home')->assertOk();
            $this->as($person)->getJson(self::ADMIN_BASE . '/reports?types=' . self::SOFTWARE_INSTALL)->assertOk();
        }
    }

    /**
     * The מפקד ביטחון מידע may open the form for themselves like anyone with a role - but the form and its requests
     * belong to תקשוב, so its management stays closed to them, and their own system's pages are untouched.
     */
    public function test_the_infosec_commander_opens_the_form_as_a_requester_and_keeps_to_their_own_pages(): void
    {
        $software = $this->field('software_name');
        $others = $this->submit(self::PLAIN_USER, $this->programs(['Adobe Acrobat Reader', 'Notepad++']))->assertCreated()->json('data.uuid');

        $form = collect($this->as(self::INFOSEC_COMMANDER)->getJson('/api/requester/form/' . self::SOFTWARE_INSTALL)->assertOk()->json('data'));
        $this->assertSame('multi_select', $form->firstWhere('field_name', 'software_name')['field_type']['name']);

        $own = $this->submit(self::INFOSEC_COMMANDER, $this->programs(['Microsoft Office', 'Google Chrome']))->assertCreated()->json('data.uuid');
        $this->assertSame(['Microsoft Office', 'Google Chrome'], $this->shownPrograms($this->as(self::INFOSEC_COMMANDER)->getJson("/api/bookings/{$own}")->assertOk()->json('data.booking_values')));
        $this->as(self::INFOSEC_COMMANDER)->getJson('/api/bookings/my-bookings')->assertOk();

        // Not theirs to manage: no card, no settings, no choices editor on the תקשוב form.
        $this->as(self::INFOSEC_COMMANDER)->getJson(self::BASE . "/bookings/{$others}")->assertNotFound();
        $this->as(self::INFOSEC_COMMANDER)->getJson(self::BASE . '/settings/1/' . self::SOFTWARE_INSTALL)->assertForbidden();
        $this->as(self::INFOSEC_COMMANDER)->getJson(self::ADMIN_BASE . '/index-selects/1/' . $this->routeName(self::SOFTWARE_INSTALL))->assertForbidden();
        $this->as(self::INFOSEC_COMMANDER)->putJson(self::ADMIN_BASE . "/update-option/{$software->id}", ['form_field_id' => $software->id, 'option_name' => 'ניסיון'])->assertForbidden();

        // Their own system's pages work as before.
        $this->as(self::INFOSEC_COMMANDER)->getJson(self::BASE . '/settings/1/' . self::CLEARANCE_GRANT)->assertOk();
        $this->as(self::INFOSEC_COMMANDER)->getJson(self::ADMIN_BASE . '/index-selects/1/' . $this->routeName(self::CLEARANCE_GRANT))->assertOk();
        $this->as(self::INFOSEC_COMMANDER)->getJson(self::BASE . '/bookings?per_page=100')->assertOk();
        $this->as(self::INFOSEC_COMMANDER)->getJson(self::BASE . '/domain-dashboard?types=' . self::CLEARANCE_GRANT)->assertOk();
        $this->as(self::INFOSEC_COMMANDER)->getJson(self::BASE . '/overview')->assertOk();
        $this->as(self::INFOSEC_COMMANDER)->getJson(self::ADMIN_BASE . '/home')->assertOk();
        $this->as(self::INFOSEC_COMMANDER)->getJson(self::ADMIN_BASE . '/bookings-report?per_page=100')->assertOk();
    }

    //----------------------------- The upgrade ---------------------------------//

    public function test_reseeding_a_live_database_turns_the_select_into_a_multi_select_and_old_requests_still_read(): void
    {
        $software = $this->field('software_name');

        // What the live databases hold before this change: a single select, and requests that chose one program each.
        $software->forceFill(['field_type_id' => FieldTypeEnum::SELECT->value, 'field_validations' => ['required' => 'יש לבחור תוכנה'], 'hint' => null])->save();
        [$zip] = $this->programs(['7-Zip']);
        $old = $this->submit(self::PLAIN_USER, (string) $zip)->assertCreated()->json('data.uuid');

        $this->seed(IctFormFieldSeeder::class);

        $upgraded = $this->field('software_name');
        $this->assertSame((int) $software->id, (int) $upgraded->id, 'the same row: old requests keep pointing at it');
        $this->assertSame(FieldTypeEnum::MULTI_SELECT->value, (int) $upgraded->field_type_id);
        $this->assertSame('ניתן לבחור יותר מתוכנה אחת', $upgraded->hint);

        // The old request reads as a list of one program.
        $this->assertSame(['7-Zip'], $this->shownPrograms($this->as(self::PLAIN_USER)->getJson("/api/bookings/{$old}")->assertOk()->json('data.booking_values')));
    }
}
