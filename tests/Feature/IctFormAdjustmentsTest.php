<?php

namespace Tests\Feature;

use App\Enums\BookingTypeEnum;
use App\Enums\DepartmentEnum;
use App\Models\Booking;
use App\Models\FormField;
use App\Models\OptionField;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The testers' notes on the תקשוב forms (2026-11-30): no attachments on any ICT type, מחלקה is a choice of the six
 * shared departments, the rank comes from Vatican as the rank object's name (null tells the screen to ask for it),
 * the infosec checkbox opens a real (placeholder) PDF, and the user-move acknowledgment speaks in first person.
 * 2026-12-01: the person lookup is keyed by the PERSONAL NUMBER, straight against Vatican.
 */
class IctFormAdjustmentsTest extends ManagementTestCase
{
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

    private function optionIdOf(BookingTypeEnum $type, string $fieldName, string $optionName): int
    {
        return (int) OptionField::query()
            ->where('form_field_id', $this->fieldOf($type, $fieldName)->id)
            ->where('name', $optionName)
            ->value('id');
    }

    /** A valid התקנת תוכנה submission (type 20): network, computer name, software - and whatever the test adds. @return array<string, mixed> */
    private function softwareInstallPayload(): array
    {
        return ['values' => [
            (string) $this->fieldOf(BookingTypeEnum::SOFTWARE_INSTALL_BOOKING, 'network')->id => $this->optionIdOf(BookingTypeEnum::SOFTWARE_INSTALL_BOOKING, 'network', 'ARMY'),
            (string) $this->fieldOf(BookingTypeEnum::SOFTWARE_INSTALL_BOOKING, 'computer_name')->id => 'AI0099-1234',
            (string) $this->fieldOf(BookingTypeEnum::SOFTWARE_INSTALL_BOOKING, 'software_name')->id => $this->optionIdOf(BookingTypeEnum::SOFTWARE_INSTALL_BOOKING, 'software_name', '7-Zip'),
        ]];
    }

    //----------------------------- No attachments on the תקשוב types ------------------------------------//

    public function test_an_ict_submission_with_a_file_is_refused_and_nothing_is_stored(): void
    {
        Storage::fake('minio');
        config(['filesystems.storage_service' => 'minio']);

        $bookingsBefore = Booking::count();

        $this->as(self::PLAIN_USER)
            ->post('/api/bookings/' . BookingTypeEnum::SOFTWARE_INSTALL_BOOKING->getBookingTypeId(),
                $this->softwareInstallPayload() + ['files' => [UploadedFile::fake()->image('screen.png')]],
                ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('files')
            ->assertJsonFragment(['files' => ['לקריאות תקשוב לא ניתן לצרף קבצים']]);

        $this->assertSame($bookingsBefore, Booking::count(), 'a refused submission creates nothing');
        $this->assertSame(0, (int) DB::table('booking_has_files')->count());
        $this->assertSame([], Storage::disk('minio')->allFiles(), 'no bytes reached the bucket');
    }

    public function test_the_same_ict_submission_without_a_file_goes_through(): void
    {
        $before = Booking::count();

        $this->as(self::PLAIN_USER)
            ->postJson('/api/bookings/' . BookingTypeEnum::SOFTWARE_INSTALL_BOOKING->getBookingTypeId(), $this->softwareInstallPayload())
            ->assertCreated();

        $this->assertSame($before + 1, Booking::count());
    }

    public function test_every_ict_type_refuses_files_and_the_regular_types_still_take_them(): void
    {
        foreach (BookingTypeEnum::ictCases() as $case) {
            $this->assertFalse(BookingTypeEnum::allowsRequesterAttachments((int) $case->getBookingTypeId()), $case->name);
        }

        $this->assertTrue(BookingTypeEnum::allowsRequesterAttachments((int) BookingTypeEnum::IN_UNIT_FOOD_BOOKING->getBookingTypeId()));
        $this->assertTrue(BookingTypeEnum::allowsRequesterAttachments((int) BookingTypeEnum::CLEARANCE_GRANT_BOOKING->getBookingTypeId()), 'infosec keeps its attachments');
    }

    public function test_the_form_says_whether_attachments_are_allowed(): void
    {
        $this->as(self::PLAIN_USER)
            ->getJson('/api/requester/form/' . BookingTypeEnum::SOFTWARE_INSTALL_BOOKING->getBookingTypeId())
            ->assertOk()
            ->assertJsonPath('allows_attachments', false);

        $this->as(self::PLAIN_USER)
            ->getJson('/api/requester/form/' . BookingTypeEnum::IN_UNIT_FOOD_BOOKING->getBookingTypeId())
            ->assertOk()
            ->assertJsonPath('allows_attachments', true);
    }

    //----------------------------- The מחלקה choice ------------------------------------//

    public function test_what_the_super_admin_creates_on_the_org_screen_reaches_the_request_form_at_once(): void
    {
        $typeId = (int) BookingTypeEnum::USER_OPEN_BOOKING->getBookingTypeId();

        // The super admin builds the relation on the org screen: a new unit, and a department under it...
        $unitId = (int) $this->as(self::SUPER_ADMIN)
            ->postJson('/api/bookings-super-admin-management/org/units', ['code' => 'K', 'vatican_id' => $this->vaticanUnit('כנף בדיקה')])
            ->assertCreated()->json('data.id');

        $this->as(self::SUPER_ADMIN)
            ->postJson("/api/bookings-super-admin-management/org/units/{$unitId}/departments", ['name' => 'מחלקת ניסוי', 'application_name' => 'מחלקת ניסוי'])
            ->assertCreated();

        // ...and a department under חט"ל too.
        $this->as(self::SUPER_ADMIN)
            ->postJson('/api/bookings-super-admin-management/org/units/1/departments', ['name' => 'מחלקה חדשה', 'application_name' => 'מחלקה חדשה'])
            ->assertCreated();

        // FULL SYNC with the wiring: before the unit is wired to this booking type, the form does not offer it.
        $before = collect($this->as(self::PLAIN_USER)
            ->getJson('/api/requester/form/' . $typeId)->assertOk()->json('data'));
        $this->assertNotContains('כנף בדיקה', array_column($before->firstWhere('field_name', 'unit')['options'], 'name'));

        $this->as(self::SUPER_ADMIN)
            ->putJson("/api/bookings-super-admin-management/org/units/{$unitId}/booking-types", ['booking_type_ids' => [$typeId]])
            ->assertOk();

        // Wired - the requester's פתיחת משתמש form offers all of it on the very next load. No reseed, no cache.
        $fields = collect($this->as(self::PLAIN_USER)
            ->getJson('/api/requester/form/' . $typeId)
            ->assertOk()->json('data'));

        $this->assertContains('כנף בדיקה', array_column($fields->firstWhere('field_name', 'unit')['options'], 'name'));

        $departments = collect($fields->firstWhere('field_name', 'department')['options']);
        $this->assertSame('כנף בדיקה', $departments->firstWhere('name', 'מחלקת ניסוי')['unit_name']);
        $this->assertSame('חט"ל', $departments->firstWhere('name', 'מחלקה חדשה')['unit_name']);

        // And a submission that picks the new pair goes through - the relation is enforced, not decorative.
        $open = BookingTypeEnum::USER_OPEN_BOOKING;
        $this->as(self::PLAIN_USER)->postJson('/api/bookings/' . $open->getBookingTypeId(), ['values' => [
            (string) $this->fieldOf($open, 'personal_id')->id => '315552810',
            (string) $this->fieldOf($open, 'personal_number')->id => '8000123',
            (string) $this->fieldOf($open, 'first_name')->id => 'ישראל',
            (string) $this->fieldOf($open, 'last_name')->id => 'ישראלי',
            (string) $this->fieldOf($open, 'rank')->id => 'סמל',
            (string) $this->fieldOf($open, 'service_type')->id => $this->optionIdOf($open, 'service_type', 'קבע'),
            (string) $this->fieldOf($open, 'phone')->id => '0501234567',
            (string) $this->fieldOf($open, 'unit')->id => 'כנף בדיקה',
            (string) $this->fieldOf($open, 'department')->id => 'מחלקת ניסוי',
            (string) $this->fieldOf($open, 'branch')->id => 'ענף א',
            (string) $this->fieldOf($open, 'section')->id => 'מדור ב',
            (string) $this->fieldOf($open, 'role')->id => 'בודק',
            (string) $this->fieldOf($open, 'network')->id => $this->optionIdOf($open, 'network', 'ARMY'),
            (string) $this->fieldOf($open, 'security_declaration')->id => 1,
        ]])->assertCreated();
    }

    public function test_the_unit_and_department_lists_follow_the_org_wiring(): void
    {
        $typeId = (int) BookingTypeEnum::USER_OPEN_BOOKING->getBookingTypeId();

        // The seeder wires only unit H to the booking types: the form offers it - and ONLY it.
        $fields = collect($this->as(self::PLAIN_USER)
            ->getJson('/api/requester/form/' . $typeId)->assertOk()->json('data'));

        $unit = $fields->firstWhere('field_name', 'unit');
        $this->assertSame('units', $unit['options_source']);
        $this->assertSame(['חט"ל'], array_column($unit['options'], 'name'), 'unwired units (מקטנא"ר, N, R) are not offered');
        $this->assertSame(array_column($unit['options'], 'id'), array_column($unit['options'], 'name'), 'the option id IS the name');

        // The super admin wires מקטנא"ר (unit 3) to this type on the org screen...
        $keep = \App\Models\UnitHasBookingType::query()->where('unit_id', 3)->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->push($typeId)->unique()->values()->all();
        $this->as(self::SUPER_ADMIN)
            ->putJson('/api/bookings-super-admin-management/org/units/3/booking-types', ['booking_type_ids' => $keep])
            ->assertOk();

        // ...and the form follows at once: both units, and the departments of both.
        $fields = collect($this->as(self::PLAIN_USER)
            ->getJson('/api/requester/form/' . $typeId)->assertOk()->json('data'));

        $unit = $fields->firstWhere('field_name', 'unit');
        $department = $fields->firstWhere('field_name', 'department');

        $this->assertEqualsCanonicalizing(['חט"ל', 'מקטנא"ר'], array_column($unit['options'], 'name'));
        $this->assertSame('unit_departments', $department['options_source']);
        $this->assertSame('unit', $department['depends_on']['field'] ?? null);

        $byName = collect($department['options'])->keyBy('name');
        $this->assertSame('חט"ל', $byName['נס"א']['unit_name'], 'a seeded internal department of H');
        $this->assertSame('חט"ל', $byName[DepartmentEnum::BORDERS_AND_EXPOSURE->displayName()]['unit_name'], 'the shared six are there too');
        $this->assertSame('מקטנא"ר', $byName['תוא"ם']['unit_name'], 'and the מקטנא"ר departments, once the unit is wired');
    }

    public function test_a_seeded_unit_wired_later_appears_in_the_unit_choice(): void
    {
        $typeId = (int) BookingTypeEnum::USER_OPEN_BOOKING->getBookingTypeId();

        // R (unit 4) is seeded with no name and no wiring: the form does not offer it...
        $unitOptions = fn (): array => array_column(collect($this->as(self::PLAIN_USER)
            ->getJson('/api/requester/form/' . $typeId)->assertOk()->json('data'))
            ->firstWhere('field_name', 'unit')['options'], 'name');

        $this->assertNotContains('R', $unitOptions());

        // ...until the super admin ticks this booking type for it in the סוגי קריאות dialog.
        $this->as(self::SUPER_ADMIN)
            ->putJson('/api/bookings-super-admin-management/org/units/4/booking-types', ['booking_type_ids' => [$typeId]])
            ->assertOk();

        $this->assertContains('R', $unitOptions(), 'a nameless unit shows its letter');
    }

    public function test_a_department_wired_to_other_types_only_leaves_this_form(): void
    {
        $typeId = (int) BookingTypeEnum::USER_OPEN_BOOKING->getBookingTypeId();
        $otherTypeId = (int) BookingTypeEnum::SOFTWARE_INSTALL_BOOKING->getBookingTypeId();
        $department = \App\Models\Department::query()->where('unit_id', 1)->where('name', 'נס"א')->firstOrFail();

        // The super admin wires נס"א explicitly to התקנת תוכנה alone: it follows its wiring, not its unit, from now on.
        $this->as(self::SUPER_ADMIN)
            ->putJson("/api/bookings-super-admin-management/org/departments/{$department->id}/booking-types", ['booking_type_ids' => [$otherTypeId]])
            ->assertOk();

        $options = collect($this->as(self::PLAIN_USER)
            ->getJson('/api/requester/form/' . $typeId)->assertOk()->json('data'))
            ->firstWhere('field_name', 'department')['options'];

        $this->assertNotContains('נס"א', array_column($options, 'name'), 'wired elsewhere - not offered here');
        $this->assertContains('לשכת רחט"ל', array_column($options, 'name'), 'an unwired department still follows its unit');

        // And a submission naming it is refused with the department message.
        $open = BookingTypeEnum::USER_OPEN_BOOKING;
        $this->as(self::PLAIN_USER)->postJson('/api/bookings/' . $typeId, ['values' => [
            (string) $this->fieldOf($open, 'personal_id')->id => '315552810',
            (string) $this->fieldOf($open, 'personal_number')->id => '8000123',
            (string) $this->fieldOf($open, 'first_name')->id => 'ישראל',
            (string) $this->fieldOf($open, 'last_name')->id => 'ישראלי',
            (string) $this->fieldOf($open, 'rank')->id => 'סמל',
            (string) $this->fieldOf($open, 'service_type')->id => $this->optionIdOf($open, 'service_type', 'קבע'),
            (string) $this->fieldOf($open, 'phone')->id => '0501234567',
            (string) $this->fieldOf($open, 'unit')->id => 'חט"ל',
            (string) $this->fieldOf($open, 'department')->id => 'נס"א',
            (string) $this->fieldOf($open, 'branch')->id => 'ענף א',
            (string) $this->fieldOf($open, 'section')->id => 'מדור ב',
            (string) $this->fieldOf($open, 'role')->id => 'בודק',
            (string) $this->fieldOf($open, 'network')->id => $this->optionIdOf($open, 'network', 'ARMY'),
            (string) $this->fieldOf($open, 'security_declaration')->id => 1,
        ]])->assertUnprocessable()
            ->assertJsonFragment(['values.' . $this->fieldOf($open, 'department')->id => ['יש לבחור מחלקה מהרשימה של היחידה שנבחרה']]);
    }

    public function test_a_user_open_submission_stores_the_chosen_unit_and_its_department(): void
    {
        $open = BookingTypeEnum::USER_OPEN_BOOKING;
        $values = [
            (string) $this->fieldOf($open, 'personal_id')->id => '315552810',
            (string) $this->fieldOf($open, 'personal_number')->id => '8000123',
            (string) $this->fieldOf($open, 'first_name')->id => 'ישראל',
            (string) $this->fieldOf($open, 'last_name')->id => 'ישראלי',
            (string) $this->fieldOf($open, 'rank')->id => 'סמל',
            (string) $this->fieldOf($open, 'service_type')->id => $this->optionIdOf($open, 'service_type', 'קבע'),
            (string) $this->fieldOf($open, 'phone')->id => '0501234567',
            (string) $this->fieldOf($open, 'unit')->id => 'חט"ל',
            (string) $this->fieldOf($open, 'department')->id => 'נס"א',
            (string) $this->fieldOf($open, 'branch')->id => 'ענף א',
            (string) $this->fieldOf($open, 'section')->id => 'מדור ב',
            (string) $this->fieldOf($open, 'role')->id => 'בודק',
            (string) $this->fieldOf($open, 'network')->id => $this->optionIdOf($open, 'network', 'ARMY'),
            (string) $this->fieldOf($open, 'security_declaration')->id => 1,
        ];

        $this->as(self::PLAIN_USER)
            ->postJson('/api/bookings/' . $open->getBookingTypeId(), ['values' => $values])
            ->assertCreated();

        // A department of ANOTHER unit is refused - the relation the super admin manages is the rule.
        $values[(string) $this->fieldOf($open, 'department')->id] = 'תוא"ם';
        $this->as(self::PLAIN_USER)
            ->postJson('/api/bookings/' . $open->getBookingTypeId(), ['values' => $values])
            ->assertUnprocessable()
            ->assertJsonFragment(['values.' . $this->fieldOf($open, 'department')->id => ['יש לבחור מחלקה מהרשימה של היחידה שנבחרה']]);

        // Free text where a choice is demanded is refused; so is a unit nobody defined.
        $values[(string) $this->fieldOf($open, 'department')->id] = 'מחלקה כלשהי';
        $this->as(self::PLAIN_USER)->postJson('/api/bookings/' . $open->getBookingTypeId(), ['values' => $values])->assertUnprocessable();

        $values[(string) $this->fieldOf($open, 'unit')->id] = 'יחידה שאינה קיימת';
        $this->as(self::PLAIN_USER)->postJson('/api/bookings/' . $open->getBookingTypeId(), ['values' => $values])->assertUnprocessable();
    }

    public function test_the_username_prefix_is_a_choice_of_two(): void
    {
        $rename = BookingTypeEnum::USER_RENAME_BOOKING;

        $field = collect($this->as(self::PLAIN_USER)
            ->getJson('/api/requester/form/' . $rename->getBookingTypeId())
            ->assertOk()->json('data'))->firstWhere('field_name', 'username_prefix');

        $this->assertSame('select', strtolower((string) $field['field_type']['name']));
        $this->assertEqualsCanonicalizing(['ז"י/אט"ל/החטיבה הטכנולוגית', 'מקטנא"ר'], array_column($field['options'], 'name'));

        // Chosen, the submission passes; without it, the form is refused.
        $values = [
            (string) $this->fieldOf($rename, 'username_prefix')->id => $this->optionIdOf($rename, 'username_prefix', 'מקטנא"ר'),
            (string) $this->fieldOf($rename, 'new_username')->id => 'מדור תקשורת/ישראל ישראלי',
        ];

        $this->as(self::PLAIN_USER)->postJson('/api/bookings/' . $rename->getBookingTypeId(), ['values' => $values])->assertCreated();

        unset($values[(string) $this->fieldOf($rename, 'username_prefix')->id]);
        $this->as(self::PLAIN_USER)->postJson('/api/bookings/' . $rename->getBookingTypeId(), ['values' => $values])
            ->assertUnprocessable()
            ->assertJsonFragment(['values.' . $this->fieldOf($rename, 'username_prefix')->id => ['יש לבחור קידומת']]);
    }

    //----------------------------- The rank, מותיקן ------------------------------------//

    public function test_the_lookup_finds_the_person_in_the_users_table_when_vatican_is_not_configured(): void
    {
        User::factory()->create(['personal_id' => '315552810', 'full_name' => 'ישראל ישראלי', 'personal_number' => '8000123', 'unit_id' => 1]);

        $this->as(self::PLAIN_USER)
            ->getJson('/api/requester/person-lookup?booking_type_id=' . BookingTypeEnum::USER_OPEN_BOOKING->getBookingTypeId() . '&personal_number=8000123')
            ->assertOk()
            ->assertJsonPath('data.found', true)
            ->assertJsonPath('data.person.personal_id', '315552810')
            // Only Vatican holds ranks; the screen then asks the person to type it.
            ->assertJsonPath('data.person.rank', null);
    }

    public function test_the_rank_arrives_from_vatican_as_the_rank_objects_name(): void
    {
        config([
            'services.vatican.url' => 'http://vatican.test',
            'services.vatican.token' => 'vatican-secret',
        ]);

        Http::fake([
            'vatican.test/api/systems/login' => Http::response(['access_token' => 'vatican-token']),
            'vatican.test/api/users/*' => Http::response([[
                'personal_id' => '315552810',
                'first_name' => 'ישראל',
                'surname' => 'ישראלי',
                'phone_number' => '0501234567',
                // The rank, population and the org placement are OBJECTS; the display name sits in "name" (seen live, 2026-12-02).
                'rank' => ['id' => 7, 'name' => 'סרן'],
                'population' => ['id' => 2, 'name' => 'קבע'],
                'unit' => ['id' => 60, 'name' => 'מפ י"פ'],
                'division' => ['id' => 20, 'name' => 'מחלקת תקשוב'],
                'branch' => ['id' => 17, 'name' => 'ענף מערכות'],
                'section' => ['id' => 12, 'name' => 'מדור תמיכה'],
            ]]),
        ]);

        // NOBODY in the users table: Vatican is keyed by the personal number, so the person is found anyway.
        $this->as(self::PLAIN_USER)
            ->getJson('/api/requester/person-lookup?booking_type_id=' . BookingTypeEnum::USER_OPEN_BOOKING->getBookingTypeId() . '&personal_number=8000123')
            ->assertOk()
            ->assertJsonPath('data.found', true)
            ->assertJsonPath('data.person.rank', 'סרן')
            ->assertJsonPath('data.person.first_name', 'ישראל')
            ->assertJsonPath('data.person.personal_id', '315552810')
            ->assertJsonPath('data.person.phone', '0501234567')
            // The org placement comes through by name (division -> department); the FE fills/locks the matching field.
            ->assertJsonPath('data.person.service_type', 'קבע')
            ->assertJsonPath('data.person.unit', 'מפ י"פ')
            ->assertJsonPath('data.person.department', 'מחלקת תקשוב')
            ->assertJsonPath('data.person.branch', 'ענף מערכות')
            ->assertJsonPath('data.person.section', 'מדור תמיכה');

        // One fixed column list on every lookup - classification is NOT asked for (the token lacks its scope).
        $lookup = Http::recorded()[1][0];
        $this->assertStringStartsWith('http://vatican.test/api/users/8000123?', $lookup->url());
        parse_str((string) parse_url($lookup->url(), PHP_URL_QUERY), $query);
        $this->assertSame('firstName,surname,personalId,phoneNumber,population,rank,unit,division,branch,section', $query['columns']);
        $this->assertStringNotContainsString('classification', $query['columns']);
    }

    //----------------------------- The guidelines PDF ------------------------------------//

    public function test_the_infosec_checkbox_links_to_the_guidelines_endpoint(): void
    {
        $response = $this->as(self::PLAIN_USER)
            ->getJson('/api/requester/form/' . BookingTypeEnum::USER_OPEN_BOOKING->getBookingTypeId())
            ->assertOk();

        $checkbox = collect($response->json('data'))->firstWhere('field_name', 'security_declaration');

        $this->assertSame('/api/requester/infosec-guidelines', $checkbox['help_url']);
    }

    public function test_the_guidelines_endpoint_serves_the_placeholder_pdf(): void
    {
        // Nothing uploaded in the bucket (the commanders' real PDF would win): the placeholder answers.
        Storage::fake(config('filesystems.storage_service'));

        $response = $this->as(self::PLAIN_USER)->get('/api/requester/infosec-guidelines');

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('inline', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $response->streamedContent() ?? (string) $response->getContent());
    }

    public function test_the_guidelines_endpoint_needs_a_login(): void
    {
        $this->getJson('/api/requester/infosec-guidelines')->assertUnauthorized();
    }

    //----------------------------- The user-move wording ------------------------------------//

    public function test_the_user_move_acknowledgment_speaks_in_first_person(): void
    {
        $response = $this->as(self::PLAIN_USER)
            ->getJson('/api/requester/form/' . BookingTypeEnum::USER_MOVE_BOOKING->getBookingTypeId())
            ->assertOk();

        $ack = collect($response->json('data'))->firstWhere('field_name', 'permissions_removal_ack');

        $this->assertSame('אני מאשר/ת - בעת העברת היחידה יוסרו לי ההרשאות הקיימות', $ack['field_display_name']);
    }
}
