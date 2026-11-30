<?php

namespace Tests\Feature;

use App\Enums\BookingTypeEnum;
use App\Enums\DepartmentEnum;
use App\Enums\SystemDomainEnum;
use App\Models\Booking;
use App\Models\FormField;
use App\Models\OptionField;
use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The testers' notes on the תקשוב forms (2026-11-30): no attachments on any ICT type, מחלקה is a choice of the six
 * shared departments, the rank comes from Vatican once its column is configured (null tells the screen to ask for it),
 * the infosec checkbox opens a real (placeholder) PDF, and the user-move acknowledgment speaks in first person.
 */
class IctFormAdjustmentsTest extends ManagementTestCase
{
    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface, response: ?\Psr\Http\Message\ResponseInterface}> */
    private array $vaticanRequests = [];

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
            (string) $this->fieldOf(BookingTypeEnum::SOFTWARE_INSTALL_BOOKING, 'computer_name')->id => 'PC-001',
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

    public function test_the_department_field_is_a_choice_of_the_six_shared_departments(): void
    {
        $response = $this->as(self::PLAIN_USER)
            ->getJson('/api/requester/form/' . BookingTypeEnum::USER_OPEN_BOOKING->getBookingTypeId())
            ->assertOk();

        $field = collect($response->json('data'))->firstWhere('field_name', 'department');

        $this->assertNotNull($field);
        $this->assertSame('select', strtolower((string) $field['field_type']['name']));

        $names = array_column($field['options'], 'name');
        $expected = array_map(fn (DepartmentEnum $department): string => $department->displayName(), DepartmentEnum::cases());

        sort($names);
        sort($expected);
        $this->assertSame($expected, $names, 'exactly the six departments the system shares');

        // תקשוב options live in the ICT id block - these are form options, never rows of the departments table.
        [$floor, $ceiling] = SystemDomainEnum::ICT->optionRange();

        foreach (array_column($field['options'], 'id') as $optionId) {
            $this->assertGreaterThanOrEqual($floor, $optionId);
            $this->assertLessThanOrEqual($ceiling, $optionId);
        }
    }

    public function test_a_user_open_submission_takes_a_department_option(): void
    {
        $open = BookingTypeEnum::USER_OPEN_BOOKING;
        $values = [
            (string) $this->fieldOf($open, 'personal_id')->id => '315552810',
            (string) $this->fieldOf($open, 'personal_number')->id => '8000123',
            (string) $this->fieldOf($open, 'first_name')->id => 'ישראל',
            (string) $this->fieldOf($open, 'last_name')->id => 'ישראלי',
            (string) $this->fieldOf($open, 'rank')->id => 'סמל',
            (string) $this->fieldOf($open, 'phone')->id => '0501234567',
            (string) $this->fieldOf($open, 'department')->id => $this->optionIdOf($open, 'department', DepartmentEnum::ADERET->displayName()),
            (string) $this->fieldOf($open, 'branch')->id => 'ענף א',
            (string) $this->fieldOf($open, 'section')->id => 'מדור ב',
            (string) $this->fieldOf($open, 'role')->id => 'בודק',
            (string) $this->fieldOf($open, 'network')->id => $this->optionIdOf($open, 'network', 'ARMY'),
            (string) $this->fieldOf($open, 'security_declaration')->id => 1,
        ];

        $this->as(self::PLAIN_USER)
            ->postJson('/api/bookings/' . $open->getBookingTypeId(), ['values' => $values])
            ->assertCreated();

        // Free text where a choice is demanded is refused.
        $values[(string) $this->fieldOf($open, 'department')->id] = 'מחלקה כלשהי';

        $this->as(self::PLAIN_USER)
            ->postJson('/api/bookings/' . $open->getBookingTypeId(), ['values' => $values])
            ->assertUnprocessable();
    }

    //----------------------------- The rank, מותיקן ------------------------------------//

    public function test_the_lookup_sends_rank_null_while_vatican_has_no_rank_column(): void
    {
        User::factory()->create(['personal_id' => '315552810', 'full_name' => 'ישראל ישראלי', 'personal_number' => '8000123', 'unit_id' => 1]);

        $this->as(self::PLAIN_USER)
            ->getJson('/api/requester/person-lookup?booking_type_id=' . BookingTypeEnum::USER_OPEN_BOOKING->getBookingTypeId() . '&personal_id=315552810')
            ->assertOk()
            ->assertJsonPath('data.found', true)
            ->assertJsonPath('data.person.rank', null);
    }

    public function test_the_rank_arrives_once_the_vatican_column_is_configured(): void
    {
        config([
            'services.vatican.url' => 'http://vatican.test',
            'services.vatican.token' => 'vatican-secret',
            'services.vatican.rank_column' => 'rankName',
        ]);

        $stack = HandlerStack::create(new MockHandler([
            new GuzzleResponse(200, [], json_encode(['access_token' => 'vatican-token'])),
            new GuzzleResponse(200, [], json_encode([[
                'personal_number' => '8000123',
                'personal_id' => '315552810',
                'first_name' => 'ישראל',
                'surname' => 'ישראלי',
                'rank_name' => 'סרן',
            ]])),
        ]));
        $stack->push(Middleware::history($this->vaticanRequests));
        $this->app->instance(Client::class, new Client(['handler' => $stack]));

        User::factory()->create(['personal_id' => '315552810', 'full_name' => 'ישראל ישראלי', 'personal_number' => '8000123', 'unit_id' => 1]);

        $this->as(self::PLAIN_USER)
            ->getJson('/api/requester/person-lookup?booking_type_id=' . BookingTypeEnum::USER_OPEN_BOOKING->getBookingTypeId() . '&personal_id=315552810')
            ->assertOk()
            ->assertJsonPath('data.person.rank', 'סרן')
            ->assertJsonPath('data.person.first_name', 'ישראל');

        // The configured column rode along with the four known ones - and only because it was configured.
        parse_str($this->vaticanRequests[1]['request']->getUri()->getQuery(), $query);
        $this->assertSame('personalNumber,personalId,firstName,surname,rankName', $query['columns']);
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
