<?php

namespace Tests\Feature;

use App\Enums\BookingTypeEnum;
use App\Enums\RoleEnum;
use App\Enums\UnitEnum;
use App\Models\AuditLog;
use App\Models\BookingType;
use App\Models\FormField;
use App\Models\OptionField;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** "Attachments required": switched per booking type from its settings card, read by the requester's form, enforced on submit. */
class AttachmentsRequiredTest extends ManagementTestCase
{
    private const TYPE = 14;
    private const ADMIN_BASE = '/api/bookings-admin-management';
    private const SUPER_BASE = '/api/bookings-super-admin-management';
    private const INFOSEC_COMMANDER = '1000080';
    private const ICT_COMMANDER = '1000081';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('minio');
        $this->createDomainPeople();
        \App\Models\Department::query()->firstOrCreate(['unit_id' => 1, 'name' => 'מחלקת מבצעים'], ['is_active' => true]);
        $this->createPerson(self::INFOSEC_COMMANDER, RoleEnum::ADMIN_INFOSEC);
        $this->createPerson(self::ICT_COMMANDER, RoleEnum::ADMIN_ICT);
    }

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function setRequired(bool $isRequired, int $bookingTypeId = self::TYPE, string $as = self::INFOSEC_COMMANDER, string $base = self::ADMIN_BASE)
    {
        return $this->as($as)->putJson("{$base}/update-attachments/{$bookingTypeId}", ['is_required' => $isRequired]);
    }

    private function requesterForm(): array
    {
        return $this->as(self::SECURITY_OFFICER)->getJson('/api/requester/form/' . self::TYPE)->assertOk()->json();
    }

    private function settings(string $as, int $bookingTypeId): array
    {
        return $this->as($as)
            ->getJson('/api/bookings-approver-management/settings/' . UnitEnum::H->value . "/{$bookingTypeId}")
            ->assertOk()
            ->json('data');
    }

    private function column(int $bookingTypeId): bool
    {
        return (bool) BookingType::query()->whereKey($bookingTypeId)->value('requires_attachment');
    }

    /** A complete, valid clearance grant form by field id (the same values ClearanceGrantFormTest submits). */
    private function validValues(): array
    {
        $fields = FormField::query()
            ->where('booking_type_id', self::TYPE)
            ->where('unit_id', UnitEnum::H->value)
            ->where('is_active', true)
            ->get()
            ->keyBy('field_name');

        $option = fn (string $fieldName, string $code): int => (int) OptionField::query()
            ->where('form_field_id', $fields[$fieldName]->id)
            ->where('code', $code)
            ->value('id');

        $byName = [
            'personal_id' => '300000199',
            'personal_number' => '7654321',
            'first_name' => 'ישראל',
            'last_name' => 'ישראלי',
            'phone' => '0521234567',
            'unit' => 'מרכז 7149',
            'department' => 'מחלקת מבצעים',
            'branch' => 'ענף תכנון',
            'rank' => 'סרן',
            'service_type' => $option('service_type', 'career'),
            'commander_name' => 'דני דין',
            'commander_phone' => '0529876543',
            'requested_level' => $option('requested_level', 'secret'),
            'preferred_interview_location' => $option('preferred_interview_location', 'bahadim_city'),
            'candidate_role' => 'קצין מבצעים',
            'role_characteristics' => 'חשיפה למידע מסווג',
            'notes' => 'אין הערות',
        ];

        $values = [];

        foreach ($byName as $name => $value) {
            $values[$fields[$name]->id] = $value;
        }

        return $values;
    }

    private function submit(array $files = [])
    {
        return $this->as(self::SECURITY_OFFICER)->post('/api/bookings/' . self::TYPE,
            ['values' => $this->validValues()] + ($files === [] ? [] : ['files' => $files]),
            ['Accept' => 'application/json']);
    }

    public function test_it_is_off_by_default_and_both_answers_say_so_as_a_real_boolean(): void
    {
        $form = $this->requesterForm();
        $this->assertFalse($form['attachments_required']);
        $this->assertTrue($form['allows_attachments']);

        $settings = $this->settings(self::INFOSEC_COMMANDER, self::TYPE);
        $this->assertTrue($settings['allows_attachments']);
        $this->assertFalse($settings['attachments_required']);
        $this->assertTrue($settings['can_edit_attachments_required']);
    }

    public function test_once_switched_on_the_requester_must_attach_a_file(): void
    {
        $this->setRequired(true)->assertOk()->assertJsonPath('message', 'ההגדרה נשמרה.');

        $this->assertTrue($this->column(self::TYPE));
        $this->assertTrue($this->requesterForm()['attachments_required']);
        $this->assertTrue($this->settings(self::INFOSEC_COMMANDER, self::TYPE)['attachments_required']);

        $this->submit()->assertUnprocessable()->assertJsonPath('errors.files.0', 'יש לצרף לפחות קובץ אחד');

        $this->submit([UploadedFile::fake()->create('questionnaire.pdf', 40, 'application/pdf')])->assertCreated();
    }

    public function test_switched_off_again_a_submission_without_files_goes_through(): void
    {
        $this->setRequired(true)->assertOk();
        $this->setRequired(false)->assertOk();

        $this->assertFalse($this->requesterForm()['attachments_required']);
        $this->submit()->assertCreated();
    }

    public function test_a_change_is_written_in_the_audit_once_and_repeating_it_writes_nothing(): void
    {
        $this->setRequired(true)->assertOk();
        $this->setRequired(true)->assertOk();

        $audits = AuditLog::query()->where('action', 'config.attachments.required')->get();

        $this->assertCount(1, $audits);
        $this->assertSame(['requires_attachment' => false], $audits->first()->before);
        $this->assertSame(['requires_attachment' => true], $audits->first()->after);
        $this->assertSame((string) self::TYPE, (string) $audits->first()->entity_id);
    }

    public function test_only_who_may_replace_the_blank_form_may_switch_it(): void
    {
        // The approver is stopped by the route's role list; the commanders of other systems by the route itself.
        $this->setRequired(true, self::TYPE, self::APPROVER)->assertForbidden();
        $this->setRequired(true, self::TYPE, self::ADMIN)->assertForbidden();
        $this->setRequired(true, self::TYPE, self::ICT_COMMANDER)->assertForbidden()->assertJsonPath('message', 'אין לך הרשאה לשנות את ההגדרה הזו');
        $this->assertFalse($this->column(self::TYPE));

        $this->setRequired(true, self::TYPE, self::INFOSEC_OFFICER)->assertOk();
        $this->setRequired(false, self::TYPE, self::SUPER_ADMIN, self::SUPER_BASE)->assertOk();
        $this->assertFalse($this->column(self::TYPE));
    }

    public function test_a_camp_type_is_refused_even_for_the_super_admin(): void
    {
        $camp = BookingTypeEnum::CAR_BOOKING->getBookingTypeId();

        $this->setRequired(true, $camp, self::ADMIN)->assertForbidden();
        $this->setRequired(true, $camp, self::SUPER_ADMIN, self::SUPER_BASE)->assertForbidden();

        $this->assertFalse($this->column($camp));
        $this->assertFalse($this->settings(self::ADMIN, $camp)['can_edit_attachments_required']);
    }

    public function test_an_ict_type_takes_no_attachments_so_it_cannot_be_made_required(): void
    {
        $ict = BookingTypeEnum::SOFTWARE_INSTALL_BOOKING->getBookingTypeId();

        $this->setRequired(true, $ict, self::ICT_COMMANDER)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'בתחום הזה לא ניתן לצרף קבצים לקריאה.');

        $this->assertFalse($this->column($ict));

        $settings = $this->settings(self::ICT_COMMANDER, $ict);
        $this->assertFalse($settings['allows_attachments']);
        $this->assertFalse($settings['attachments_required']);
        $this->assertFalse($settings['can_edit_attachments_required']);
    }

    public function test_an_unknown_type_is_not_found_and_the_body_must_say_yes_or_no(): void
    {
        $this->setRequired(true, 999, self::SUPER_ADMIN, self::SUPER_BASE)->assertNotFound();

        $this->as(self::INFOSEC_COMMANDER)->putJson(self::ADMIN_BASE . '/update-attachments/' . self::TYPE, [])
            ->assertUnprocessable()->assertJsonValidationErrors('is_required');
        $this->as(self::INFOSEC_COMMANDER)->putJson(self::ADMIN_BASE . '/update-attachments/' . self::TYPE, ['is_required' => 'maybe'])
            ->assertUnprocessable()->assertJsonValidationErrors('is_required');

        $this->assertFalse($this->column(self::TYPE));
    }
}
