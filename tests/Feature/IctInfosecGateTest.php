<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Enums\UnitEnum;
use App\Models\Booking;
use App\Models\FormField;
use App\Models\OptionField;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\PermissionRegistrar;

/**
 * The ביטחון מידע gate on the תקשוב types (2026-12-03): פתיחת משתמש waits for the officer unless the registry says the
 * candidate's service type may skip them, תיקיות רשת always waits, and every other ICT type is untouched. The decision
 * is the server's alone - a requester who types "קבע" for somebody Vatican does not confirm still waits.
 */
class IctInfosecGateTest extends ManagementTestCase
{
    private const USER_OPEN = 24;
    private const NETWORK_FOLDERS = 26;
    private const SOFTWARE_INSTALL = 20;
    private const BASE = '/api/bookings-approver-management';

    /** The desk commander and the representative who work the queue after the gate. */
    private const COMMANDER = '1000030';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createDomainPeople();

        if (!User::where('personal_number', self::COMMANDER)->exists()) {
            $this->createPerson(self::COMMANDER, RoleEnum::ADMIN_ICT);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function field(int $bookingTypeId, string $name): FormField
    {
        return FormField::query()->where('booking_type_id', $bookingTypeId)->where('unit_id', UnitEnum::H->value)->where('field_name', $name)->firstOrFail();
    }

    private function optionId(int $bookingTypeId, string $fieldName, string $optionName): int
    {
        return (int) OptionField::query()->where('form_field_id', $this->field($bookingTypeId, $fieldName)->id)->where('name', $optionName)->value('id');
    }

    /**
     * Vatican's answers for a whole test, in ONE stub: Http::fake STACKS, and the first stub that matches wins - a
     * second call would never be reached.
     *
     * @param array<string, string> $populationByPersonalNumber everyone else comes back "not found"
     */
    private function fakeVatican(array $populationByPersonalNumber): void
    {
        config(['services.vatican.url' => 'http://vatican.test', 'services.vatican.token' => 'secret']);

        Http::fake(function (\Illuminate\Http\Client\Request $request) use ($populationByPersonalNumber) {
            if (str_contains($request->url(), '/api/systems/login')) {
                return Http::response(['access_token' => 'token']);
            }

            preg_match('~/api/users/(\d+)~', $request->url(), $matches);
            $population = $populationByPersonalNumber[$matches[1] ?? ''] ?? null;

            if ($population === null) {
                return Http::response([], 404);
            }

            return Http::response([[
                'personal_id' => '300000911',
                'first_name' => 'נועה',
                'surname' => 'בר',
                'population' => ['id' => 1, 'name' => $population],
            ]]);
        });
    }

    /** A complete פתיחת משתמש submission; the service type is the requester's claim, which the server re-checks. */
    private function userOpenValues(string $personalNumber, string $claimedServiceType = 'קבע'): array
    {
        $byName = [
            'personal_number' => $personalNumber,
            'personal_id' => '300000911',
            'first_name' => 'נועה',
            'last_name' => 'בר',
            'rank' => 'סמל',
            'service_type' => $this->optionId(self::USER_OPEN, 'service_type', $claimedServiceType),
            'phone' => '0501234567',
            'unit' => 'חט"ל',
            'department' => 'רובוטיקה ותמרון',
            'branch' => 'ענף תשתיות',
            'section' => 'מדור רשתות',
            'role' => 'מנהלת רשת',
            'network' => $this->optionId(self::USER_OPEN, 'network', 'ARMY'),
            'security_declaration' => '1',
        ];

        $values = [];

        foreach ($byName as $name => $value) {
            $values[(string) $this->field(self::USER_OPEN, $name)->id] = $value;
        }

        return $values;
    }

    private function submitUserOpen(string $personalNumber, string $claimedServiceType = 'קבע'): Booking
    {
        $uuid = $this->as(self::PLAIN_USER)
            ->postJson('/api/bookings/' . self::USER_OPEN, ['values' => $this->userOpenValues($personalNumber, $claimedServiceType)])
            ->assertCreated()->json('data.uuid');

        return Booking::where('uuid', $uuid)->firstOrFail();
    }

    //----------------------------- Where a request starts ----------------------//

    public function test_a_reservist_or_an_advisor_waits_for_the_officer_and_a_career_soldier_does_not(): void
    {
        $waits = ['7000910' => 'מילואים', '7000911' => 'יועץ', '7000912' => 'פטור'];
        $passes = ['7000920' => 'חובה', '7000921' => 'קבע', '7000922' => 'אזרח'];

        $this->fakeVatican($waits + $passes);

        foreach ($waits as $personalNumber => $population) {
            $booking = $this->submitUserOpen($personalNumber);

            $this->assertSame(152, (int) $booking->status_id, "{$population} waits for ביטחון מידע");
            $this->assertTrue($booking->needs_infosec_approval);
        }

        foreach ($passes as $personalNumber => $population) {
            $booking = $this->submitUserOpen($personalNumber);

            $this->assertSame(1, (int) $booking->status_id, "{$population} goes straight to the desk queue");
            $this->assertFalse($booking->needs_infosec_approval);
        }
    }

    public function test_a_person_the_registry_cannot_confirm_waits_whatever_the_requester_typed(): void
    {
        // Vatican is up and simply does not know them: the service type would be the requester's own word.
        $this->fakeVatican(['7000999' => 'קבע']);
        $unknown = $this->submitUserOpen('7000930', 'קבע');
        $this->assertSame(152, (int) $unknown->status_id);
        $this->assertTrue($unknown->needs_infosec_approval);

        // Vatican is down: the same answer - the gate is closed by default.
        config(['services.vatican.url' => 'http://vatican.test', 'services.vatican.token' => 'secret']);
        Http::fake(fn () => Http::response([], 500));

        $down = $this->submitUserOpen('7000931', 'קבע');
        $this->assertSame(152, (int) $down->status_id);
        $this->assertTrue($down->needs_infosec_approval);
    }

    public function test_network_folders_always_waits_and_the_other_ict_types_never_do(): void
    {
        $values = [];

        foreach ([
            'network' => $this->optionId(self::NETWORK_FOLDERS, 'network', 'ARMY'),
            'folder_path' => '\\\\server\\share\\team',
            'access_type' => $this->optionId(self::NETWORK_FOLDERS, 'access_type', 'קריאה בלבד'),
            'justification' => 'עבודה שוטפת מול צוות הפיתוח',
        ] as $name => $value) {
            $values[(string) $this->field(self::NETWORK_FOLDERS, $name)->id] = $value;
        }

        $folders = Booking::where('uuid', $this->as(self::PLAIN_USER)
            ->postJson('/api/bookings/' . self::NETWORK_FOLDERS, ['values' => $values])
            ->assertCreated()->json('data.uuid'))->firstOrFail();

        $this->assertSame(152, (int) $folders->status_id);
        $this->assertTrue($folders->needs_infosec_approval);

        $install = [];

        foreach ([
            'network' => $this->optionId(self::SOFTWARE_INSTALL, 'network', 'ARMY'),
            'computer_name' => 'AI0058-12345',
            'software_name' => $this->optionId(self::SOFTWARE_INSTALL, 'software_name', '7-Zip'),
        ] as $name => $value) {
            $install[(string) $this->field(self::SOFTWARE_INSTALL, $name)->id] = $value;
        }

        $software = Booking::where('uuid', $this->as(self::PLAIN_USER)
            ->postJson('/api/bookings/' . self::SOFTWARE_INSTALL, ['values' => $install])
            ->assertCreated()->json('data.uuid'))->firstOrFail();

        $this->assertSame(1, (int) $software->status_id, 'התקנת תוכנה never meets the gate');
        $this->assertFalse($software->needs_infosec_approval);
    }

    //----------------------------- The officer's turn --------------------------//

    public function test_only_the_officer_acts_at_the_gate_and_the_approval_hands_the_request_to_the_desk(): void
    {
        $this->fakeVatican(['7000940' => 'מילואים']);
        $booking = $this->submitUserOpen('7000940');
        $url = self::BASE . '/bookings/' . $booking->uuid;

        $detail = $this->as(self::INFOSEC_OFFICER)->getJson($url)->assertOk()->json('data');
        $this->assertSame('infosec_approval', $detail['stage']);
        $this->assertSame([1, 4], array_column($detail['actions'], 'status_id'), 'approve, or refuse');

        // נציג מוקד sees it waiting and has nothing to press until the officer answers.
        $this->assertSame([], $this->as(self::VICE_APPROVER)->getJson($url)->assertOk()->json('data.actions'));

        // 2026-12-03: מפקד תקשוב is not kept waiting on their own type - a commander stands in every role of the
        // route of a type they command, the gate included (see Workflow::holdsRouteRole).
        $this->assertSame([1, 4], array_column($this->as(self::COMMANDER)->getJson($url)->assertOk()->json('data.actions'), 'status_id'));

        $this->as(self::INFOSEC_OFFICER)->postJson($url . '/status', ['status_id' => 1, 'version' => $booking->version])->assertOk();

        $booking = $booking->fresh();
        $this->assertSame(1, (int) $booking->status_id);
        $this->assertTrue($booking->needs_infosec_approval, 'the flag records that it DID pass through the officer');
        $this->assertSame([151, 5, 7], array_column($this->as(self::COMMANDER)->getJson($url)->assertOk()->json('data.actions'), 'status_id'));
    }

    public function test_a_refusal_at_the_gate_needs_a_comment_and_closes_the_request(): void
    {
        $this->fakeVatican(['7000950' => 'יועץ']);
        $booking = $this->submitUserOpen('7000950');
        $url = self::BASE . '/bookings/' . $booking->uuid . '/status';

        $this->as(self::INFOSEC_OFFICER)->postJson($url, ['status_id' => 4, 'version' => $booking->version])
            ->assertUnprocessable()->assertJsonPath('message', 'יש לצרף הערה לביצוע פעולה זו');
        $this->assertSame(152, (int) $booking->fresh()->status_id);

        $this->as(self::INFOSEC_OFFICER)->postJson($url, ['status_id' => 4, 'version' => $booking->version, 'comment' => 'לא נמצאה הצדקה'])->assertOk();
        $this->assertSame(4, (int) $booking->fresh()->status_id);
    }

    //----------------------------- What the officer may see --------------------//

    public function test_the_officer_sees_only_the_requests_that_needed_them(): void
    {
        $this->fakeVatican(['7000960' => 'מילואים', '7000961' => 'קבע']);

        $gated = $this->submitUserOpen('7000960');
        $waved = $this->submitUserOpen('7000961');
        $this->assertFalse($waved->needs_infosec_approval, 'this one never met the officer');

        $serials = $this->as(self::INFOSEC_OFFICER)->getJson(self::BASE . '/bookings?types=' . self::USER_OPEN . '&per_page=100')
            ->assertOk()->json('data.*.serial_number');

        $this->assertContains($gated->serial_number, $serials);
        $this->assertNotContains($waved->serial_number, $serials);
        $this->as(self::INFOSEC_OFFICER)->getJson(self::BASE . '/bookings/' . $waved->uuid)->assertNotFound();
        $this->as(self::INFOSEC_OFFICER)->getJson(self::BASE . '/bookings/' . $gated->uuid)->assertOk();

        // The requester portal's own door is shut too, not just the management one.
        $this->as(self::INFOSEC_OFFICER)->getJson('/api/bookings/' . $waved->uuid)->assertNotFound();
        $this->as(self::INFOSEC_OFFICER)->getJson('/api/bookings/' . $gated->uuid)->assertOk();

        // The desk sees both: the gate decides who waits, not who the request belongs to.
        $deskSerials = $this->as(self::COMMANDER)->getJson(self::BASE . '/bookings?types=' . self::USER_OPEN . '&per_page=100')
            ->assertOk()->json('data.*.serial_number');
        $this->assertContains($gated->serial_number, $deskSerials);
        $this->assertContains($waved->serial_number, $deskSerials);
    }

    public function test_the_gate_is_not_a_domain_so_the_officer_gets_no_settings_and_no_dashboard_of_it(): void
    {
        $this->as(self::INFOSEC_OFFICER)->getJson(self::BASE . '/settings/1/' . self::USER_OPEN)->assertForbidden();
        $this->as(self::INFOSEC_OFFICER)->getJson(self::BASE . '/domain-dashboard?types=' . self::USER_OPEN)->assertForbidden();

        $me = $this->as(self::INFOSEC_OFFICER)->getJson(self::BASE . '/me')->assertOk()->json('data');
        $this->assertContains(self::USER_OPEN, $me['managed_booking_types']);
        $this->assertNotContains(self::USER_OPEN, $me['dashboard_booking_types']);
        $this->assertNotContains(self::USER_OPEN, $me['route_owner_booking_types']);
    }

    public function test_the_person_lookup_never_hands_the_browser_a_classification(): void
    {
        $this->fakeVatican(['7000970' => 'קבע']);

        $person = $this->as(self::PLAIN_USER)
            ->getJson('/api/requester/person-lookup?booking_type_id=' . self::USER_OPEN . '&personal_number=7000970')
            ->assertOk()->json('data.person');

        $this->assertArrayNotHasKey('clearance_level', $person);
        $this->assertSame('קבע', $person['service_type']);
    }
}
