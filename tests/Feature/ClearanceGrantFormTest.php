<?php

namespace Tests\Feature;

use App\Domain\Workflow\Routes\ClearanceGrantFields;
use App\Enums\FormSectionEnum;
use App\Enums\UnitEnum;
use App\Models\ApplicationLog;
use App\Models\Booking;
use App\Models\BookingValue;
use App\Models\FormField;
use App\Models\OptionField;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * The clearance grant form (type 14): who may open and submit it, the requester section the portal shows, the server-side rules on the
 * values, the person lookup that fills the candidate's details, and what a submission leaves behind.
 */
class ClearanceGrantFormTest extends ManagementTestCase
{
    private const TYPE = 14;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createDomainPeople();
        // The department is picked from the wired units' departments.
        \App\Models\Department::query()->firstOrCreate(['unit_id' => UnitEnum::H->value, 'name' => 'מחלקת מבצעים'], ['is_active' => true]);
    }

    public function test_a_resend_with_the_same_idempotency_key_returns_the_booking_already_made(): void
    {
        $send = fn (array $overrides = []) => $this->as(self::SECURITY_OFFICER)
            ->postJson('/api/bookings/' . self::TYPE, ['values' => $this->validValues($overrides)], ['Idempotency-Key' => 'key-1']);
        $before = Booking::count();

        $first = $send()->assertCreated()->json('data.uuid');
        $this->assertSame($first, $send()->assertCreated()->json('data.uuid'));
        $send(['branch' => 'ענף אחר'])->assertStatus(422);
        $this->assertSame($before + 1, Booking::count());
    }

    /** Send the next request as another person (the test client keeps the guard of the one before). */
    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    /** The requester fields of the form keyed by name. @return array<string, FormField> */
    private function fields(): array
    {
        return FormField::query()
            ->where('booking_type_id', self::TYPE)
            ->where('unit_id', UnitEnum::H->value)
            ->where('is_active', true)
            ->get()
            ->keyBy('field_name')
            ->all();
    }

    private function optionId(string $fieldName, string $code): int
    {
        return (int) OptionField::query()->where('form_field_id', $this->fields()[$fieldName]->id)->where('code', $code)->value('id');
    }

    /** A complete, valid values map by field id, with overrides by field NAME. @param array<string, mixed> $overrides */
    private function validValues(array $overrides = []): array
    {
        $byName = [
            'personal_id' => '300000199',
            'personal_number' => '7654321',
            'first_name' => 'ישראל',
            'last_name' => 'ישראלי',
            'phone' => '0521234567',
            'department' => 'מחלקת מבצעים',
            'branch' => 'ענף תכנון',
            'rank' => 'סרן',
            'service_type' => $this->optionId('service_type', 'career'),
            'commander_name' => 'דני דין',
            'commander_phone' => '0529876543',
            'requested_level' => $this->optionId('requested_level', 'secret'),
            'preferred_interview_location' => $this->optionId('preferred_interview_location', 'bahadim_city'),
            'candidate_role' => 'קצין מבצעים',
            'role_characteristics' => 'חשיפה למידע מסווג',
            'notes' => 'אין הערות',
        ];

        foreach ($overrides as $name => $value) {
            $byName[$name] = $value;
        }

        $fields = $this->fields();
        $values = [];

        foreach ($byName as $name => $value) {
            if ($value === null) {
                continue;
            }

            $values[$fields[$name]->id] = $value;
        }

        return $values;
    }

    public function test_the_department_is_limited_to_the_unit_of_the_forms_person(): void
    {
        \App\Models\UnitHasBookingType::query()->firstOrCreate(['unit_id' => UnitEnum::M->value, 'booking_type_id' => self::TYPE]);
        \App\Models\Department::query()->firstOrCreate(['unit_id' => UnitEnum::M->value, 'name' => 'מחלקה זרה'], ['is_active' => true]);
        $send = fn (array $overrides) => $this->as(self::SECURITY_OFFICER)->postJson('/api/bookings/' . self::TYPE, ['values' => $this->validValues($overrides)]);

        // No local person and Vatican off: the submitter's own unit (H) decides.
        $send(['department' => 'מחלקה זרה'])->assertStatus(422);
        $send(['department' => 'מחלקת מבצעים'])->assertCreated();

        // A local person of unit M: the department must belong to M.
        User::factory()->create(['personal_number' => '7654399', 'unit_id' => UnitEnum::M->value, 'is_deleted' => false]);
        $send(['personal_number' => '7654399', 'department' => 'מחלקת מבצעים'])->assertStatus(422);
        $send(['personal_number' => '7654399', 'department' => 'מחלקה זרה'])->assertCreated();
    }

    public function test_the_person_lookup_names_the_unit_the_departments_are_limited_to(): void
    {
        User::factory()->create(['personal_number' => '7654398', 'unit_id' => UnitEnum::M->value, 'is_deleted' => false]);

        $this->as(self::SECURITY_OFFICER)
            ->getJson('/api/requester/person-lookup?booking_type_id=' . self::TYPE . '&personal_number=7654398')
            ->assertOk()
            ->assertJsonPath('data.person.unit_id', UnitEnum::M->value);
    }

    public function test_the_portal_form_is_the_requester_section_in_order_with_the_lookup_and_the_rules(): void
    {
        $fields = $this->as(self::SECURITY_OFFICER)->getJson('/api/requester/form/' . self::TYPE)->assertOk()->json('data');

        $this->assertSame([
            'personal_number', 'personal_id', 'first_name', 'last_name', 'phone', 'department', 'branch', 'rank', 'service_type',
            'commander_name', 'commander_phone', 'requested_level', 'preferred_interview_location', 'candidate_role', 'role_characteristics', 'notes',
        ], array_column($fields, 'field_name'), 'the 16 requester fields, by position, and no handler field');

        $byName = collect($fields)->keyBy('field_name');

        // 2026-12-01: the lookup key is the personal number; the ID number comes back from the lookup and locks.
        $this->assertSame('person', $byName['personal_number']['lookup_source']);
        $this->assertNull($byName['personal_number']['autofill_key']);
        $this->assertSame('personal_id', $byName['personal_id']['autofill_key']);
        $this->assertSame('rank', $byName['rank']['autofill_key']);
        // The choice fields Vatican prefills: the service type is a fact and locks; the requested level is only a
        // starting choice (the request may ask for a HIGHER level), so it stays the requester's.
        $this->assertSame('service_type', $byName['service_type']['autofill_key']);
        $this->assertTrue((bool) $byName['service_type']['autofill_locked']);
        $this->assertSame('requested_level', $byName['requested_level']['autofill_key']);
        $this->assertFalse((bool) $byName['requested_level']['autofill_locked']);
        $this->assertSame('requester', $byName['notes']['section']);
        $this->assertSame(4, $byName['notes']['col_span']);
        $this->assertSame(2, $byName['candidate_role']['col_span']);
        $this->assertFalse($byName['branch']['is_required']);
        $this->assertIsArray($byName['personal_id']['validations'], 'validations is an object, not a JSON string');
        $this->assertSame('תעודת זהות חייבת להכיל 9 ספרות בדיוק', $byName['personal_id']['validations']['regex:/^\d{9}$/']);
        $this->assertSame('רמת סיווג נדרשת', $byName['requested_level']['field_display_name']);
        $this->assertSame(['restricted', 'secret', 'top_secret', 'top_secret_community'], array_column($byName['requested_level']['options'], 'code'));
        $this->assertSame(['שמור', 'סודי', 'סודי ביותר', 'סודי ביותר קהילייה'], array_column($byName['requested_level']['options'], 'name'));
        // The interview is held in one of two places; צפון/מרכז/דרום left the form.
        $this->assertSame(['עיר הבה"דים', 'גדעונים'], array_column($byName['preferred_interview_location']['options'], 'name'));
        // אע"צ carry a 9 before their personal number - the form says so under the lookup field.
        $this->assertSame('אע"צ - יש להוסיף את הקידומת 9 לפני המספר האישי', $byName['personal_number']['hint']);
        // 2026-12-02: סוג שירות mirrors Vatican's population list (GET /api/populations) EXACTLY by name, so a person-lookup
        // (service_type = the population name) matches an option by name and locks the select.
        $this->assertSame(['חובה', 'קבע', 'אזרח', 'מילואים', 'יועץ', 'פטור'], array_column($byName['service_type']['options'], 'name'));
        $this->assertSame(['mandatory', 'career', 'civilian', 'reserve', 'advisor', 'exempt'], array_column($byName['service_type']['options'], 'code'));

        // The handler section exists on the type but is not the requester's to see or fill.
        $this->assertSame(3, FormField::query()->where('booking_type_id', self::TYPE)->section(FormSectionEnum::HANDLER)->count());
    }

    /** Re-seeding an older database (service_type still labelled אע"צ, and a stray extra) onto the Vatican-mirrored list. */
    public function test_reseeding_mirrors_vatican_populations_and_retires_the_old_service_type_placeholders(): void
    {
        $fieldId = $this->fields()['service_type']->id;

        $makeStale = function (string $name) use ($fieldId): OptionField {
            $option = new OptionField(['form_field_id' => $fieldId, 'name' => $name, 'code' => 'civilian']);
            $option->id = OptionField::nextSeededIdFor(\App\Enums\SystemDomainEnum::INFOSEC);
            $option->field_type_id = \App\Enums\FieldTypeEnum::TEXT->getFieldTypeId();
            $option->is_active = true;
            $option->save();

            return $option;
        };

        $used = $makeStale('אע"צ');          // a request already chose it
        $unused = $makeStale('ישן ללא שימוש'); // nobody ever did
        $booking = Booking::create([
            'serial_number' => 800009001, 'unit_id' => UnitEnum::H->value, 'booking_type_id' => self::TYPE,
            'user_id' => User::where('personal_number', self::SECURITY_OFFICER)->value('id'),
            'status_id' => 101, 'status_source' => 'web', 'status_changed_at' => now(), 'version' => 1, 'is_status_exported' => true,
        ]);
        BookingValue::create(['booking_id' => $booking->id, 'form_field_id' => $fieldId, 'option_field_id' => $used->id, 'value' => null]);

        $this->seed(\Database\Seeders\ProdSeeders\InfosecOptionFieldSeeder::class);

        // The used placeholder is ARCHIVED (old requests still read it); the unused one is deleted outright.
        $this->assertFalse((bool) $used->fresh()->is_active, 'a referenced placeholder is archived, not deleted');
        $this->assertNull($unused->fresh(), 'an unreferenced placeholder is deleted');

        // The active list now mirrors Vatican's populations exactly, by name - so a lookup matches and locks.
        $active = OptionField::query()->where('form_field_id', $fieldId)->where('is_active', true)->whereNull('option_field_id')->orderBy('id')->pluck('name')->all();
        $this->assertSame(['חובה', 'קבע', 'אזרח', 'מילואים', 'יועץ', 'פטור'], $active);
    }

    /** The attachments area: the scanning instructions, and the blank form - offered only once somebody uploaded one. */
    public function test_the_form_carries_the_attachment_note_and_the_blank_form_to_download(): void
    {
        Storage::fake('minio');

        $form = fn (): array => $this->as(self::SECURITY_OFFICER)->getJson('/api/requester/form/' . self::TYPE)->assertOk()->json();

        $before = $form();
        $this->assertTrue($before['allows_attachments']);
        $this->assertSame([
            'יש לסרוק את שלושת העמודים כקובץ PDF מאוחד.',
            'המועמד נדרש למלא ולחתום בכתב ידו בלבד.',
            'יש למלא את הפרטים גם בראש העמודים.',
            'לא לחתום באימות החתימה.',
        ], $before['attachments_note']);
        $this->assertNull($before['attachments_template_url'], 'nothing to download until a file is uploaded');
        $this->as(self::SECURITY_OFFICER)->get('/api/requester/form-template/' . self::TYPE)->assertStatus(503);

        // The infosec officer owns type 14, so they may replace its blank form; an approver may not.
        $pdf = \Illuminate\Http\UploadedFile::fake()->create('interview.pdf', 20, 'application/pdf');
        $this->as(self::APPROVER)->post('/api/bookings-admin-management/form-template/' . self::TYPE, ['file' => $pdf])->assertForbidden();
        $this->as(self::INFOSEC_OFFICER)->post('/api/bookings-admin-management/form-template/' . self::TYPE, ['file' => $pdf])->assertOk();

        $this->assertSame('/api/requester/form-template/' . self::TYPE, $form()['attachments_template_url']);
        $this->as(self::SECURITY_OFFICER)->get('/api/requester/form-template/' . self::TYPE)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->as(self::PLAIN_USER)->get('/api/requester/form-template/' . self::TYPE)->assertForbidden();

        // A type with no note of its own says so plainly.
        $this->assertSame([], $this->as(self::PLAIN_USER)->getJson('/api/requester/form/15')->assertOk()->json('attachments_note'));
    }

    public function test_only_the_security_officer_and_the_super_admin_submit_the_clearance_grant(): void
    {
        Storage::fake('minio');

        foreach ([self::PLAIN_USER, self::ADMIN, self::APPROVER] as $notARequester) {
            $this->as($notARequester)->getJson('/api/requester/form/' . self::TYPE)->assertForbidden();
            $this->as($notARequester)->postJson('/api/bookings/' . self::TYPE, ['values' => $this->validValues()])->assertForbidden();
        }

        $this->assertArrayNotHasKey(self::TYPE, $this->catalogTypeIds(self::PLAIN_USER));
        $this->assertArrayHasKey(self::TYPE, $this->catalogTypeIds(self::SECURITY_OFFICER));

        $this->as(self::SECURITY_OFFICER)->postJson('/api/bookings/' . self::TYPE, ['values' => $this->validValues()])->assertCreated();
        $this->as(self::SUPER_ADMIN)->postJson('/api/bookings/' . self::TYPE, ['values' => $this->validValues()])->assertCreated();
    }

    /** @return array<int, true> */
    private function catalogTypeIds(string $personalNumber): array
    {
        $catalog = $this->as($personalNumber)->getJson('/api/requester/catalog')->assertOk()->json('data');
        $ids = [];

        foreach ($catalog['topics'] as $topic) {
            foreach ($topic['groups'] as $group) {
                foreach ($group['booking_types'] as $type) {
                    $ids[(int) $type['id']] = true;
                }
            }
        }

        foreach ($catalog['domains'] as $type) {
            $ids[(int) $type['id']] = true;
        }

        return $ids;
    }

    public function test_the_server_enforces_the_fields_rules(): void
    {
        $fields = $this->fields();
        $post = fn (array $values) => $this->as(self::SECURITY_OFFICER)->postJson('/api/bookings/' . self::TYPE, ['values' => $values]);

        // A missing required field.
        $post($this->validValues(['first_name' => null]))->assertUnprocessable()->assertJsonValidationErrors(['values.' . $fields['first_name']->id]);
        // An 8-digit ID number: the field's own message, under the field's key.
        $this->assertSame(
            ['תעודת זהות חייבת להכיל 9 ספרות בדיוק'],
            $post($this->validValues(['personal_id' => '30000019']))->assertUnprocessable()->json('errors')['values.' . $fields['personal_id']->id]
        );
        // A number that cannot be an Israeli one (Vatican holds such rows on dev).
        $post($this->validValues(['phone' => '(754) 825-1913']))->assertUnprocessable()->assertJsonValidationErrors(['values.' . $fields['phone']->id]);
        // An option of another field.
        $post($this->validValues(['requested_level' => $this->optionId('service_type', 'career')]))->assertUnprocessable()->assertJsonValidationErrors(['values.' . $fields['requested_level']->id]);
        // A handler field cannot be pre-set by the requester.
        $this->assertSame(
            ['שדה זה אינו ניתן למילוי בשלב ההגשה'],
            $post($this->validValues() + [$fields[ClearanceGrantFields::INTERVIEW_LOCATION]->id => 'בניין 3'])->assertUnprocessable()->json('errors')['values.' . $fields[ClearanceGrantFields::INTERVIEW_LOCATION]->id]
        );

        $this->assertSame(0, Booking::where('booking_type_id', self::TYPE)->where('user_id', User::where('personal_number', self::SECURITY_OFFICER)->value('id'))->count(), 'a refused submission creates nothing');
    }

    /** Vatican spells a phone 053-2157802 or 0532157802, and a landline 03-7368839 or 037368839: all four are accepted. */
    public function test_a_phone_is_accepted_with_or_without_its_hyphen_and_may_be_a_landline(): void
    {
        Storage::fake('minio');
        Http::fake();

        $fields = $this->fields();
        $post = fn (array $values) => $this->as(self::SECURITY_OFFICER)->postJson('/api/bookings/' . self::TYPE, ['values' => $values]);

        foreach (['053-2157802', '0532157802', '03-7368839', '037368839'] as $index => $phone) {
            $post($this->validValues(['phone' => $phone, 'personal_number' => (string) (7654300 + $index)]))
                ->assertCreated();
        }

        // נייד מפקד stays a mobile - it takes the hyphen, but never a landline.
        $post($this->validValues(['commander_phone' => '050-2157802', 'personal_number' => '7654390']))->assertCreated();
        $post($this->validValues(['commander_phone' => '03-7368839', 'personal_number' => '7654391']))
            ->assertUnprocessable()->assertJsonValidationErrors(['values.' . $fields['commander_phone']->id]);
    }

    public function test_a_phone_from_vatican_arrives_as_plain_digits_and_a_foreign_one_not_at_all(): void
    {
        config(['services.vatican.url' => 'http://vatican.test', 'services.vatican.token' => 'secret']);

        $phones = [
            '7654301' => '053-2157802',
            '7654302' => '03-7368839',
            '7654303' => '+972-53-2814292',
            '7654304' => '(754) 825-1913',
        ];

        Http::fake(function (\Illuminate\Http\Client\Request $request) use ($phones) {
            if (str_contains($request->url(), '/api/systems/login')) {
                return Http::response(['access_token' => 't']);
            }

            preg_match('~/api/users/(\d+)~', $request->url(), $matches);

            return Http::response([['personal_number' => $matches[1], 'phone_number' => $phones[$matches[1]] ?? null]]);
        });

        $lookup = fn (string $personalNumber): mixed => $this->as(self::SECURITY_OFFICER)
            ->getJson('/api/requester/person-lookup?booking_type_id=' . self::TYPE . '&personal_number=' . $personalNumber)
            ->assertOk()->json('data.person.phone');

        $this->assertSame('0532157802', $lookup('7654301'), 'the hyphen is dropped');
        $this->assertSame('037368839', $lookup('7654302'), 'a landline too');
        $this->assertSame('0532814292', $lookup('7654303'), 'a country code becomes a leading zero');
        $this->assertNull($lookup('7654304'), 'a foreign number never prefills');
    }

    public function test_a_submission_starts_the_route_with_its_timeline_and_leaves_the_mobile_side_alone(): void
    {
        $uuid = $this->as(self::SECURITY_OFFICER)->postJson('/api/bookings/' . self::TYPE, ['values' => $this->validValues(), 'comment' => 'בקשה דחופה'])
            ->assertCreated()
            ->assertJsonPath('data.status_id', 101)
            ->json('data.uuid');

        $booking = Booking::where('uuid', $uuid)->firstOrFail();
        $this->assertSame('web', $booking->status_source);
        $this->assertTrue($booking->is_status_exported, 'nothing waits to be sent to the mobile app');
        $this->assertNull($booking->handler_user_id);
        $this->assertNull($booking->stage_due_at);

        $log = ApplicationLog::where('booking_id', $booking->id)->get();
        $this->assertCount(1, $log, 'the creation is the first row of the timeline');
        $this->assertSame([1, 101, 'web'], [(int) $log[0]->action_type_id, (int) $log[0]->status_id, $log[0]->source]);
        $this->assertDatabaseHas('audit_log', ['action' => 'booking.create', 'booking_serial' => $booking->serial_number, 'result' => 'success']);

        // The requester's view: the progress bar, no handler yet, the values of the requester section, nothing to cancel.
        $shown = $this->as(self::SECURITY_OFFICER)->getJson('/api/bookings/' . $uuid)->assertOk()->json('data');
        $this->assertSame(['submitted', 'interview_assignment', 'interview_scheduled', 'interviewed', 'awaiting_clearance', 'clearance_granted'], array_column($shown['progress'], 'key'));
        $this->assertSame(['done', 'current', 'upcoming', 'upcoming', 'upcoming', 'upcoming'], array_column($shown['progress'], 'state'));
        $this->assertArrayNotHasKey('handler', $shown);
        $this->assertFalse($shown['is_cancelable']);
        $this->assertSame(['requester'], array_values(array_unique(array_column($shown['booking_values'], 'section'))));
        $this->assertSame(16, count($shown['booking_values']));
        $this->assertSame('בקשה דחופה', $shown['comments'][0]['comment']);
    }

    public function test_the_person_lookup_fills_the_candidates_details_and_the_server_does_not_trust_the_client_for_them(): void
    {
        // Someone the system knows (the mobile import and the logins fill the users table; Vatican is not configured
        // in tests, so the users table answers). The lookup is keyed by the PERSONAL NUMBER.
        User::factory()->create(['personal_id' => '300000777', 'personal_number' => '7777777', 'full_name' => 'משה אהרון כהן', 'unit_id' => UnitEnum::H->value]);

        $lookup = $this->as(self::SECURITY_OFFICER)
            ->getJson('/api/requester/person-lookup?booking_type_id=' . self::TYPE . '&personal_number=7777777')
            ->assertOk()
            ->json('data');

        $this->assertTrue($lookup['found']);
        $this->assertSame(['personal_id' => '300000777', 'first_name' => 'משה אהרון', 'last_name' => 'כהן', 'rank' => null, 'phone' => null, 'service_type' => null, 'unit' => null, 'department' => null, 'branch' => null, 'section' => null, 'requested_level' => null, 'unit_id' => 1], $lookup['person']);
        $this->assertDatabaseHas('audit_log', ['action' => 'person.lookup', 'entity_id' => '7777777', 'booking_type_id' => self::TYPE]);

        $this->as(self::SECURITY_OFFICER)->getJson('/api/requester/person-lookup?booking_type_id=' . self::TYPE . '&personal_number=3000001')
            ->assertOk()->assertJsonPath('data.found', false);
        $this->as(self::SECURITY_OFFICER)->getJson('/api/requester/person-lookup?booking_type_id=' . self::TYPE . '&personal_number=1234')->assertUnprocessable();
        $this->as(self::PLAIN_USER)->getJson('/api/requester/person-lookup?booking_type_id=' . self::TYPE . '&personal_number=7777777')->assertForbidden();
        $this->as(self::PLAIN_USER)->getJson('/api/requester/person-lookup?booking_type_id=22&personal_number=7777777')->assertForbidden();

        // On submission the looked-up details win over what the client typed; a person who is not found keeps the typed ones.
        $fields = $this->fields();
        $found = $this->as(self::SECURITY_OFFICER)->postJson('/api/bookings/' . self::TYPE, ['values' => $this->validValues(['personal_number' => '7777777', 'first_name' => 'אחר', 'last_name' => 'לגמרי', 'personal_id' => '111111118', 'rank' => 'רס"ן'])])
            ->assertCreated()->json('data.uuid');
        $stored = fn (string $uuid, string $name) => BookingValue::where('booking_id', Booking::where('uuid', $uuid)->value('id'))->where('form_field_id', $fields[$name]->id)->value('value');

        $this->assertSame('משה אהרון', $stored($found, 'first_name'));
        $this->assertSame('כהן', $stored($found, 'last_name'));
        $this->assertSame('300000777', $stored($found, 'personal_id'));
        $this->assertSame('רס"ן', $stored($found, 'rank'), 'no source holds the rank: the typed one stays');

        $notFound = $this->as(self::SECURITY_OFFICER)->postJson('/api/bookings/' . self::TYPE, ['values' => $this->validValues(['personal_number' => '7654329', 'first_name' => 'דנה'])])
            ->assertCreated()->json('data.uuid');
        $this->assertSame('דנה', $stored($notFound, 'first_name'));
    }

    public function test_vatican_prefills_the_choice_fields_and_the_store_trusts_only_the_registry(): void
    {
        config(['services.vatican.url' => 'http://vatican.test', 'services.vatican.token' => 'vatican-secret']);

        Http::fake([
            'vatican.test/api/systems/login' => Http::response(['access_token' => 'vatican-token']),
            // The rank, population and the org placement arrive as OBJECTS - their display name sits in "name".
            // classification is not asked for (the token lacks its scope), so רמת סיווג stays the requester's choice.
            'vatican.test/api/users/7777801*' => Http::response([[
                'personal_id' => '300000801',
                'first_name' => 'יונתן',
                'surname' => 'לוי',
                'phone_number' => '0501112233',
                'rank' => ['id' => 7, 'name' => 'סרן'],
                'population' => ['id' => 2, 'name' => 'קבע'],
                'division' => ['id' => 5, 'name' => 'מחלקת מבצעים'],
                'branch' => ['id' => 3, 'name' => 'ענף א'],
            ]]),
            // A population the form's list does not offer: the choice stays the requester's.
            'vatican.test/api/users/7777802*' => Http::response([[
                'personal_id' => '300000802',
                'first_name' => 'דוד',
                'surname' => 'כהן',
                'population' => ['id' => 9, 'name' => 'אוכלוסייה שאינה ברשימה'],
            ]]),
        ]);

        // The lookup serves the choice values by display NAME.
        $lookup = $this->as(self::SECURITY_OFFICER)
            ->getJson('/api/requester/person-lookup?booking_type_id=' . self::TYPE . '&personal_number=7777801')
            ->assertOk()->json('data');
        $this->assertSame('קבע', $lookup['person']['service_type']);
        // רמת סיווג is never prefilled: the token cannot read classification, so the requester picks the level.
        $this->assertNull($lookup['person']['requested_level']);
        $this->assertSame('סרן', $lookup['person']['rank']);
        $this->assertSame('300000801', $lookup['person']['personal_id']);
        // The phone and the org placement come through too (division -> department).
        $this->assertSame('0501112233', $lookup['person']['phone']);
        $this->assertSame('מחלקת מבצעים', $lookup['person']['department']);
        $this->assertSame('ענף א', $lookup['person']['branch']);

        $fields = $this->fields();
        $stored = fn (string $uuid, string $name) => BookingValue::where('booking_id', Booking::where('uuid', $uuid)->value('id'))->where('form_field_id', $fields[$name]->id)->value('value');
        // A choice field keeps its option on option_field_id, not in value.
        $storedOption = fn (string $uuid, string $name) => (int) BookingValue::where('booking_id', Booking::where('uuid', $uuid)->value('id'))->where('form_field_id', $fields[$name]->id)->value('option_field_id');

        // On submission the LOCKED service type follows the registry (the tampered חובה becomes קבע) and so does the
        // rank; the requested level is the requester's own choice (autofill_locked = false) and stays as sent.
        $found = $this->as(self::SECURITY_OFFICER)->postJson('/api/bookings/' . self::TYPE, ['values' => $this->validValues([
            'personal_number' => '7777801',
            'service_type' => $this->optionId('service_type', 'mandatory'),
            'requested_level' => $this->optionId('requested_level', 'top_secret'),
            'rank' => 'טוראי',
        ])])->assertCreated()->json('data.uuid');

        $this->assertSame($this->optionId('service_type', 'career'), $storedOption($found, 'service_type'));
        $this->assertSame($this->optionId('requested_level', 'top_secret'), $storedOption($found, 'requested_level'));
        $this->assertSame('סרן', $stored($found, 'rank'));
        $this->assertSame('300000801', $stored($found, 'personal_id'));

        // A value the list does not offer never lands: what the requester chose stays.
        $second = $this->as(self::SECURITY_OFFICER)->postJson('/api/bookings/' . self::TYPE, ['values' => $this->validValues([
            'personal_number' => '7777802',
            'service_type' => $this->optionId('service_type', 'reserve'),
        ])])->assertCreated()->json('data.uuid');

        $this->assertSame($this->optionId('service_type', 'reserve'), $storedOption($second, 'service_type'));
    }

    /** The option editor: a field whose choices all carry codes (the clearance levels) compares codes, so a new choice needs one; codes travel through the request. */
    public function test_the_option_editor_keeps_the_codes_of_the_clearance_levels(): void
    {
        $fieldId = $this->fields()['requested_level']->id;
        $url = '/api/bookings-super-admin-management/update-option/' . $fieldId;

        $this->as(self::SUPER_ADMIN)->putJson($url, ['option_name' => 'שמור ביותר', 'has_category' => 0])
            ->assertUnprocessable()->assertJsonPath('message', 'יש להגדיר קוד לאפשרות בשדה זה');
        $this->as(self::SUPER_ADMIN)->putJson($url, ['option_name' => 'שמור ביותר', 'has_category' => 0, 'code' => 'סודי'])
            ->assertUnprocessable();

        $optionId = (int) $this->as(self::SUPER_ADMIN)->putJson($url, ['option_name' => 'שמור ביותר', 'has_category' => 0, 'code' => 'ultra_secret'])
            ->assertOk()->assertJsonPath('data.code', 'ultra_secret')->json('data.option_id');
        $this->assertSame('ultra_secret', OptionField::query()->whereKey($optionId)->value('code'));

        // Renaming without sending a code keeps it; the requester form and the settings carry it.
        $this->as(self::SUPER_ADMIN)->putJson($url, ['option_id' => $optionId, 'option_name' => 'שמור ביותר מאוד', 'has_category' => 0])->assertOk();
        $this->assertSame('ultra_secret', OptionField::query()->whereKey($optionId)->value('code'));
        $this->assertSame(['restricted', 'secret', 'top_secret', 'top_secret_community', 'ultra_secret'], array_column(collect($this->as(self::SECURITY_OFFICER)->getJson('/api/requester/form/' . self::TYPE)->json('data'))->firstWhere('field_name', 'requested_level')['options'], 'code'));
        $this->assertContains('ultra_secret', array_column($this->as(self::SUPER_ADMIN)->getJson('/api/bookings-approver-management/settings/1/' . self::TYPE)->assertOk()->json('data.options'), 'code'));
    }
}
