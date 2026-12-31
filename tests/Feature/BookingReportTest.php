<?php

namespace Tests\Feature;

use App\Enums\HttpStatusCodeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingType;
use App\Models\BookingValue;
use App\Models\FormField;
use App\Models\OptionField;
use App\Models\Status;
use App\Models\Unit;
use App\Models\User;
use App\Services\BookingReportService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader;

/**
 * The bookings report of the super admin, the admin and the approver: the filtered list, and the Excel file that is sent back and kept in the bucket.
 * Each of them reports on their own booking types only. The file can also carry the details of every booking (with_details),
 * and one booking can have a file of its own.
 */
class BookingReportTest extends ManagementTestCase
{
    private const URL = '/api/bookings-admin-management/bookings-report';

    private const FOLDER = 'export-report';

    private const HEADINGS = ['מספר קריאה', 'תחום', 'סטטוס', 'שם המבקש', 'תעודת זהות', 'מספר אישי', 'יחידה', 'נוצרה', 'סטטוס עודכן'];

    /** With the details: the phone too, as on the details card of a booking. */
    private const HEADINGS_WITH_PHONE = ['מספר קריאה', 'תחום', 'סטטוס', 'שם המבקש', 'תעודת זהות', 'מספר אישי', 'טלפון', 'יחידה', 'נוצרה', 'סטטוס עודכן'];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('minio');

        config([
            'filesystems.storage_service' => 'minio',
            'filesystems.disks.minio.bucket' => 'srvonclick-bucket',
            'app.prod_stage' => true,
            'app.export_report.timezone' => 'Asia/Jerusalem',
            'logging.default' => 'null',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    /** A booking of a plain user created at an exact UTC time (created_at is not mass-assignable, and the model prints it as a date). */
    private function bookingAt(string $createdAtUtc, array $attributes = []): Booking
    {
        static $serial = 810000000;

        $booking = Booking::create($attributes + [
            'serial_number' => ++$serial,
            'unit_id' => 1,
            'booking_type_id' => 1,
            'user_id' => User::where('personal_number', self::PLAIN_USER)->value('id'),
            'status_id' => 1,
            'ext_status_id' => 1,
            'status_source' => 'external',
            'status_changed_at' => $createdAtUtc,
            'version' => 1,
        ]);

        DB::table('bookings')->where('id', $booking->id)->update(['created_at' => $createdAtUtc, 'updated_at' => $createdAtUtc]);

        return Booking::findOrFail($booking->id);
    }

    /** @return array<int, int> the serial numbers of the rows of a list, in order */
    private function serials(TestResponse $response): array
    {
        return array_map('intval', array_column($response->json('data'), 'serial_number'));
    }

    /** What the browser receives: the file is read the way the server sends it, which also removes the temporary file. */
    private function sentBytes(TestResponse $response): string
    {
        $path = $response->baseResponse->getFile()->getPathname();

        ob_start();
        $response->baseResponse->sendContent();
        $bytes = (string) ob_get_clean();

        $this->assertFileDoesNotExist($path, 'the temporary file is deleted once it is sent');

        return $bytes;
    }

    /** @return array{name: string, rows: array<int, array<int, mixed>>} the first sheet; a date comes as "Y-m-d H:i" */
    private function readWorkbook(string $bytes): array
    {
        $sheets = $this->readSheets($bytes);

        return ['name' => array_key_first($sheets), 'rows' => reset($sheets)];
    }

    /** @return array<string, array<int, array<int, mixed>>> the rows of every sheet by its name, in the order of the file */
    private function readSheets(string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'report_test_');
        file_put_contents($path, $bytes);

        $reader = new Reader();
        $sheets = [];

        try {
            $reader->open($path);

            foreach ($reader->getSheetIterator() as $sheet) {
                $sheets[$sheet->getName()] = [];

                foreach ($sheet->getRowIterator() as $row) {
                    $sheets[$sheet->getName()][] = array_map(fn (mixed $value): mixed => $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i') : $value, $row->toArray());
                }
            }
        } finally {
            $reader->close();
            @unlink($path);
        }

        return $sheets;
    }

    /** The answers of a booking as the bookings file leaves them: the question, and the text, or the name of the chosen option with its quantity. */
    private function answers(Booking $booking, array $answers): void
    {
        foreach ($answers as [$fieldId, $value, $option]) {
            $optionId = $option === null ? null : OptionField::where('form_field_id', $fieldId)->where('name', $option)->value('id');
            $this->assertSame($option === null, $optionId === null, "no option {$option} on question {$fieldId}");

            BookingValue::create(['booking_id' => $booking->id, 'form_field_id' => $fieldId, 'option_field_id' => $optionId, 'value' => $value]);
        }
    }

    /** The file with the details of the bookings of June 2025. */
    private function detailsOfJune(string $person = self::SUPER_ADMIN, array $filters = []): array
    {
        return $this->readSheets($this->sentBytes(
            $this->as($person)->postJson(self::URL . '/export', $filters + ['with_details' => true, 'from_created_at' => '2025-06-01', 'to_created_at' => '2025-06-30'])->assertOk()
        ));
    }

    /** The answers of the only row of a sheet by the heading of their column, without the columns every sheet has. */
    private function answersOn(array $sheet): array
    {
        $this->assertCount(2, $sheet);
        $row = array_pad($sheet[1], count($sheet[0]), '');

        return array_filter(array_slice(array_combine($sheet[0], $row), count(self::HEADINGS_WITH_PHONE)), fn (mixed $cell): bool => $cell !== '');
    }

    private function sheetXml(string $bytes, int $number = 1): string
    {
        $path = tempnam(sys_get_temp_dir(), 'report_test_');
        file_put_contents($path, $bytes);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $xml = (string) $zip->getFromName("xl/worksheets/sheet{$number}.xml");
        $zip->close();
        @unlink($path);

        return $xml;
    }

    /** An admin of the given booking types only, in unit H. */
    private function adminOf(string $personalNumber, array $bookingTypeIds): User
    {
        $user = User::factory()->create(['personal_number' => $personalNumber, 'unit_id' => 1]);
        $user->assignRole(RoleEnum::ADMIN->value);
        $user->givePermissionTo(array_map(fn (int $id): string => PermissionEnum::ADMIN->keyForId($id), $bookingTypeIds));

        return $user;
    }

    //------------------------------- The list --------------------------------//

    public function test_the_super_admin_gets_every_booking_newest_first(): void
    {
        $this->bookingAt('2025-03-10 08:15:00', ['booking_type_id' => 2, 'status_id' => 3]);

        $response = $this->as(self::SUPER_ADMIN)->getJson(self::URL)->assertOk();

        $this->assertSame(Booking::count(), $response->json('meta.total'));
        $this->assertSame(1, $response->json('meta.page'));
        $this->assertSame(25, $response->json('meta.per_page'));

        $dates = array_column($response->json('data'), 'created_at');
        $newestFirst = $dates;
        rsort($newestFirst);
        $this->assertSame($newestFirst, $dates);
    }

    public function test_a_row_tells_the_booking_its_owner_its_unit_and_its_dates(): void
    {
        $booking = $this->bookingAt('2025-03-10 08:15:00', ['booking_type_id' => 2, 'status_id' => 3, 'status_changed_at' => '2025-03-11 09:30:00']);
        $owner = User::where('personal_number', self::PLAIN_USER)->first();

        $row = $this->as(self::SUPER_ADMIN)->getJson(self::URL . '?from_created_at=2025-03-10&to_created_at=2025-03-10')->assertOk()->json('data.0');

        $this->assertSame([
            'uuid' => $booking->uuid,
            'serial_number' => (int) $booking->serial_number,
            'booking_type_id' => 2,
            'booking_type_label' => BookingType::find(2)->display_name,
            'status_id' => 3,
            'status_label' => Status::find(3)->display_name,
            'unit_id' => 1,
            'unit_name' => Unit::find(1)->displayName(),
            'owner_name' => $owner->full_name,
            'owner_personal_id' => null,
            'owner_personal_number' => self::PLAIN_USER,
            'created_at' => '2025-03-10T08:15:00+00:00',
            'status_changed_at' => '2025-03-11T09:30:00+00:00',
        ], $row);
    }

    public function test_the_list_comes_in_pages_of_at_most_100(): void
    {
        $total = Booking::count();

        $page = $this->as(self::SUPER_ADMIN)->getJson(self::URL . '?per_page=2&page=2')->assertOk();
        $this->assertCount(2, $page->json('data'));
        $this->assertSame(2, $page->json('meta.page'));
        $this->assertSame((int) ceil($total / 2), $page->json('meta.last_page'));

        $this->assertSame(100, $this->as(self::SUPER_ADMIN)->getJson(self::URL . '?per_page=1000')->json('meta.per_page'));
    }

    public function test_the_filters_work_alone_and_together(): void
    {
        $a = $this->bookingAt('2025-06-10 09:00:00', ['booking_type_id' => 1, 'status_id' => 1]);
        $b = $this->bookingAt('2025-06-15 09:00:00', ['booking_type_id' => 1, 'status_id' => 3]);
        $c = $this->bookingAt('2025-06-20 09:00:00', ['booking_type_id' => 2, 'status_id' => 1]);
        $d = $this->bookingAt('2025-07-05 09:00:00', ['booking_type_id' => 2, 'status_id' => 3]);
        $total = Booking::count();

        $get = fn (string $query): TestResponse => $this->as(self::SUPER_ADMIN)->getJson(self::URL . '?per_page=100&' . $query)->assertOk();

        // The booking type alone.
        $byType = $get('booking_type_id=2');
        $this->assertSame(Booking::where('booking_type_id', 2)->count(), $byType->json('meta.total'));
        $this->assertSame([2], array_values(array_unique(array_column($byType->json('data'), 'booking_type_id'))));
        $this->assertContains($c->serial_number, $this->serials($byType));
        $this->assertNotContains($a->serial_number, $this->serials($byType));

        // The status alone.
        $byStatus = $get('status_id=3');
        $this->assertSame(Booking::where('status_id', 3)->count(), $byStatus->json('meta.total'));
        $this->assertSame([3], array_values(array_unique(array_column($byStatus->json('data'), 'status_id'))));

        // The days alone: both ends included, newest first.
        $this->assertSame([$c->serial_number, $b->serial_number, $a->serial_number], $this->serials($get('from_created_at=2025-06-01&to_created_at=2025-06-30')));
        $this->assertSame([$d->serial_number, $c->serial_number], $this->serials($get('from_created_at=2025-06-20&to_created_at=2025-07-05')));
        $this->assertSame([$b->serial_number, $a->serial_number], $this->serials($get('to_created_at=2025-06-15')));
        $this->assertSame($total - 2, $get('from_created_at=2025-06-16')->json('meta.total'));

        // All of them at once.
        $this->assertSame([$c->serial_number], $this->serials($get('booking_type_id=2&status_id=1&from_created_at=2025-06-01&to_created_at=2025-06-30')));
        $this->assertSame([$d->serial_number], $this->serials($get('booking_type_id=2&status_id=3&from_created_at=2025-06-01&to_created_at=2025-07-31')));

        // Nothing matches.
        $none = $get('booking_type_id=1&status_id=3&from_created_at=2025-06-01&to_created_at=2025-06-10');
        $this->assertSame([], $none->json('data'));
        $this->assertSame(0, $none->json('meta.total'));
    }

    public function test_the_search_finds_a_booking_by_its_number_or_by_its_requester(): void
    {
        $dana = User::factory()->create(['personal_number' => '7412345', 'personal_id' => '312345678', 'full_name' => 'דנה כהן', 'unit_id' => 1]);
        $hers = $this->bookingAt('2025-06-10 09:00:00', ['booking_type_id' => 2, 'user_id' => $dana->id]);
        $herSecond = $this->bookingAt('2025-06-11 09:00:00', ['booking_type_id' => 3, 'user_id' => $dana->id]);
        $other = $this->bookingAt('2025-06-12 09:00:00', ['booking_type_id' => 2]);
        $find = fn (string $q, array $more = [], string $person = self::SUPER_ADMIN): array => $this->serials($this->as($person)->getJson(self::URL . '?' . http_build_query(['q' => $q] + $more))->assertOk());

        $this->assertSame([$other->serial_number], $find((string) $other->serial_number));

        foreach (['דנה', 'כהן', '7412345', '312345678', '  דנה כהן '] as $q) {
            $this->assertSame([$herSecond->serial_number, $hers->serial_number], $find($q), $q);
        }

        // Together with the other filters, and never beyond the types of the person who searches.
        $this->assertSame([$hers->serial_number], $find('דנה', ['booking_type_id' => 2]));
        $this->adminOf('1000096', [3]);
        $this->assertSame([$herSecond->serial_number], $find('דנה', person: '1000096'));
        $this->assertSame([], $find((string) $hers->serial_number, person: '1000096'));

        // A sign of the database is an ordinary character, and nothing found is an empty list.
        $this->assertSame([], $find('74%45'));
        $this->assertSame([], $find('7412_45'));
        $this->assertSame([], $find('אין אדם כזה'));

        // The file holds what the list shows, and the history says what was asked for.
        $rows = $this->readWorkbook($this->sentBytes($this->as(self::SUPER_ADMIN)->postJson(self::URL . '/export', ['q' => 'דנה'])->assertOk()))['rows'];
        $this->assertSame([$herSecond->serial_number, $hers->serial_number], array_map('intval', array_column(array_slice($rows, 1), 0)));
        $this->assertSame(['q' => 'דנה'], AuditLog::where('action', 'report.export')->sole()->after['filters']);

        $this->as(self::SUPER_ADMIN)->getJson(self::URL . '?q=' . str_repeat('1', 101))->assertUnprocessable()->assertJsonValidationErrors('q');
    }

    public function test_the_days_are_counted_in_the_report_timezone(): void
    {
        // Israel is two hours ahead of UTC in winter: its January 1st runs from 22:00 UTC on December 31st to 21:59:59 UTC on January 1st.
        $beforeMidnight = $this->bookingAt('2025-12-31 21:59:59');
        $atMidnight = $this->bookingAt('2025-12-31 22:00:00');
        $endOfDay = $this->bookingAt('2026-01-01 21:59:59');
        $nextDay = $this->bookingAt('2026-01-01 22:00:00');

        $response = $this->as(self::SUPER_ADMIN)->getJson(self::URL . '?from_created_at=2026-01-01&to_created_at=2026-01-01')->assertOk();

        $this->assertSame([$endOfDay->serial_number, $atMidnight->serial_number], $this->serials($response));
        $this->assertNotContains($beforeMidnight->serial_number, $this->serials($response));
        $this->assertNotContains($nextDay->serial_number, $this->serials($response));
    }

    public function test_an_admin_reports_only_on_their_unit_and_the_booking_types_they_administer(): void
    {
        $elsewhere = $this->bookingAt('2025-04-01 10:00:00', ['unit_id' => 2, 'booking_type_id' => 1]);
        $typeOne = $this->bookingAt('2025-04-02 10:00:00', ['booking_type_id' => 1]);
        $typeTwo = $this->bookingAt('2025-04-03 10:00:00', ['booking_type_id' => 2]);
        $april = '?from_created_at=2025-04-01&to_created_at=2025-04-30';

        // The seeded admin holds every type of unit H: nothing from the other unit.
        $this->assertSame([$typeTwo->serial_number, $typeOne->serial_number], $this->serials($this->as(self::ADMIN)->getJson(self::URL . $april)->assertOk()));

        // The super admin sees all the units.
        $this->assertSame(
            [$typeTwo->serial_number, $typeOne->serial_number, $elsewhere->serial_number],
            $this->serials($this->as(self::SUPER_ADMIN)->getJson(self::URL . $april)->assertOk())
        );

        // An admin of one type sees that type only.
        $this->adminOf('1000090', [2]);
        $narrow = $this->as('1000090')->getJson(self::URL . '?per_page=100')->assertOk();
        $this->assertSame([2], array_values(array_unique(array_column($narrow->json('data'), 'booking_type_id'))));
        $this->assertSame(Booking::where('unit_id', 1)->where('booking_type_id', 2)->count(), $narrow->json('meta.total'));
    }

    public function test_a_type_the_admin_only_handles_stays_out_of_their_report(): void
    {
        // Admin of type 2 and vice approver of type 1: their queue holds the type 1 bookings waiting for them, their report does not.
        $this->adminOf('1000092', [2])->givePermissionTo(PermissionEnum::VICE_APPROVER->keyForId(1));
        $handled = $this->bookingAt('2025-05-01 10:00:00', ['booking_type_id' => 1, 'status_id' => 1]);
        $administered = $this->bookingAt('2025-05-02 10:00:00', ['booking_type_id' => 2, 'status_id' => 1]);

        $queue = $this->as('1000092')->getJson('/api/bookings-approver-management/bookings?per_page=100&from=2025-05-01&to=2025-05-02')->assertOk();
        $this->assertContains((int) $handled->serial_number, array_map('intval', array_column($queue->json('data'), 'serial_number')), 'the booking is theirs to handle');

        $report = $this->as('1000092')->getJson(self::URL . '?from_created_at=2025-05-01&to_created_at=2025-05-02')->assertOk();
        $this->assertSame([(int) $administered->serial_number], $this->serials($report));

        $rows = $this->readWorkbook($this->sentBytes($this->as('1000092')->postJson(self::URL . '/export', ['from_created_at' => '2025-05-01', 'to_created_at' => '2025-05-02'])->assertOk()))['rows'];
        $this->assertSame([(int) $administered->serial_number], array_map('intval', array_column(array_slice($rows, 1), 0)));
    }

    public function test_an_approver_reports_on_the_booking_types_they_approve(): void
    {
        $approver = User::factory()->create(['personal_number' => '1000093', 'unit_id' => 1]);
        $approver->assignRole(RoleEnum::APPROVER->value, RoleEnum::VICE_APPROVER->value);
        $approver->givePermissionTo([PermissionEnum::APPROVER->keyForId(2), PermissionEnum::APPROVER->keyForId(3), PermissionEnum::VICE_APPROVER->keyForId(1)]);

        $approved = $this->bookingAt('2025-06-10 09:00:00', ['booking_type_id' => 2, 'status_id' => 5]);
        $waiting = $this->bookingAt('2025-06-11 09:00:00', ['booking_type_id' => 3]);
        $this->bookingAt('2025-06-12 09:00:00', ['booking_type_id' => 1]);
        $this->bookingAt('2025-06-13 09:00:00', ['booking_type_id' => 8]);
        $this->bookingAt('2025-06-14 09:00:00', ['booking_type_id' => 2, 'unit_id' => 2]);
        $june = ['from_created_at' => '2025-06-01', 'to_created_at' => '2025-06-30'];

        // Every status of the types they approve, in their own unit; the type they only handle and the types of others stay out.
        $this->assertSame([$waiting->serial_number, $approved->serial_number], $this->serials($this->as('1000093')->getJson(self::URL . '?' . http_build_query($june))->assertOk()));
        $this->assertSame([], $this->as('1000093')->getJson(self::URL . '?booking_type_id=1')->assertOk()->json('data'));

        $rows = $this->readWorkbook($this->sentBytes($this->as('1000093')->postJson(self::URL . '/export', $june)->assertOk()))['rows'];
        $this->assertSame([$waiting->serial_number, $approved->serial_number], array_map('intval', array_column(array_slice($rows, 1), 0)));

        // The site asks which types to offer in the filter.
        $me = $this->as('1000093')->getJson('/api/bookings-approver-management/me')->assertOk();
        $this->assertTrue($me->json('data.capabilities')['reports.view']);
        $this->assertSame([2, 3], $me->json('data.report_booking_types'));
    }

    public function test_a_person_with_several_roles_reports_on_all_the_types_they_administer_or_approve(): void
    {
        $this->adminOf('1000094', [8])->assignRole(RoleEnum::APPROVER->value)->givePermissionTo(PermissionEnum::APPROVER->keyForId(3));
        $transport = $this->bookingAt('2025-06-10 09:00:00', ['booking_type_id' => 8]);
        $equipment = $this->bookingAt('2025-06-11 09:00:00', ['booking_type_id' => 3]);
        $this->bookingAt('2025-06-12 09:00:00', ['booking_type_id' => 10]);

        $this->assertSame([3, 8], $this->as('1000094')->getJson('/api/bookings-approver-management/me')->json('data.report_booking_types'));
        $this->assertSame(
            [$equipment->serial_number, $transport->serial_number],
            $this->serials($this->as('1000094')->getJson(self::URL . '?from_created_at=2025-06-01&to_created_at=2025-06-30')->assertOk())
        );
    }

    public function test_the_super_admin_may_report_on_every_type_and_a_plain_user_on_none(): void
    {
        $this->assertSame(BookingType::where('is_outsource', false)->orderBy('id')->pluck('id')->all(), $this->as(self::SUPER_ADMIN)->getJson('/api/bookings-approver-management/me')->json('data.report_booking_types'));

        foreach ([self::VICE_APPROVER, self::PLAIN_USER] as $person) {
            $me = $this->as($person)->getJson('/api/bookings-approver-management/me');
            $this->assertSame([], $me->json('data.report_booking_types') ?? []);
            $this->assertFalse($me->json('data.capabilities')['reports.view'] ?? false);
        }
    }

    public function test_nobody_else_may_use_the_report(): void
    {
        foreach ([self::VICE_APPROVER, self::PLAIN_USER, self::NO_ROLE] as $person) {
            $this->as($person)->getJson(self::URL)->assertForbidden()->assertJsonPath('message', HttpStatusCodeEnum::DENIED_MESSAGE);
            $this->as($person)->postJson(self::URL . '/export')->assertForbidden()->assertJsonPath('message', HttpStatusCodeEnum::DENIED_MESSAGE);
        }

        // The admin role without a booking type to administer gets in at the door and is stopped by the service (and the attempt is audited).
        $nobody = User::factory()->create(['personal_number' => '1000091', 'unit_id' => 1]);
        $nobody->assignRole(RoleEnum::ADMIN->value);
        $this->as('1000091')->getJson(self::URL)->assertForbidden();
        $this->as('1000091')->postJson(self::URL . '/export')->assertForbidden();
        $this->assertSame(1, AuditLog::where('action', 'report.export')->where('result', 'denied')->where('actor_id', '1000091')->count());

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->getJson(self::URL)->assertUnauthorized();
        $this->postJson(self::URL . '/export')->assertUnauthorized();

        Storage::disk('minio')->assertDirectoryEmpty(self::FOLDER);
    }

    public function test_the_filters_are_checked_before_anything_is_read_or_written(): void
    {
        $super = fn () => $this->as(self::SUPER_ADMIN);

        foreach ([
            'from_created_at=03/11/2026' => 'from_created_at',
            'from_created_at=2026-02-30' => 'from_created_at',
            'to_created_at=yesterday' => 'to_created_at',
            'from_created_at=2026-02-01&to_created_at=2026-01-01' => 'to_created_at',
            'booking_type_id=999' => 'booking_type_id',
            'booking_type_id=abc' => 'booking_type_id',
            'status_id=99' => 'status_id',
            'page=0' => 'page',
            'per_page=0' => 'per_page',
        ] as $query => $field) {
            $super()->getJson(self::URL . '?' . $query)->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        $super()->getJson(self::URL . '?from_created_at=03/11/2026')
            ->assertJsonPath('errors.from_created_at.0', 'תאריך ההתחלה חייב להיות בתבנית שנה-חודש-יום, למשל 2026-11-03.');

        // The export checks the same filters, from the body.
        $super()->postJson(self::URL . '/export', ['booking_type_id' => 999])->assertUnprocessable()->assertJsonValidationErrors('booking_type_id');
        $super()->postJson(self::URL . '/export', ['from_created_at' => '2026-02-01', 'to_created_at' => '2026-01-01'])->assertUnprocessable()->assertJsonValidationErrors('to_created_at');

        Storage::disk('minio')->assertDirectoryEmpty(self::FOLDER);
        $this->assertSame(0, AuditLog::where('action', 'report.export')->count());
    }

    //------------------------------- The export ------------------------------//

    public function test_the_export_sends_an_excel_file_and_keeps_a_copy_in_the_bucket(): void
    {
        User::where('personal_number', self::PLAIN_USER)->update(['full_name' => 'דנה כהן', 'personal_id' => '012345678']);
        $booking = $this->bookingAt('2025-06-10 09:00:00', ['booking_type_id' => 2, 'status_id' => 3, 'status_changed_at' => '2025-06-11 20:30:00']);

        $this->as(self::SUPER_ADMIN);
        Carbon::setTestNow('2026-11-03 12:35:20');

        $response = $this->postJson(self::URL . '/export', ['from_created_at' => '2025-06-10', 'to_created_at' => '2025-06-10'])->assertOk();

        // A download named bookings_<date>_<time>.xlsx, with the time of the report timezone (two hours ahead of UTC in November).
        $name = 'bookings_2026-11-03_14-35-20.xlsx';
        $this->assertSame(BookingReportService::MIME_TYPE, $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename=' . $name, $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', $response->headers->get('Cache-Control'));

        $bytes = $this->sentBytes($response);

        // The copy in the bucket folder export-report is the file that was sent.
        Storage::disk('minio')->assertExists(self::FOLDER . '/' . $name);
        $this->assertSame($bytes, Storage::disk('minio')->get(self::FOLDER . '/' . $name));

        // One sheet: the headings, then the booking - the dates in the local time of Israel (UTC+3 in June), the ID number as text.
        $workbook = $this->readWorkbook($bytes);
        $this->assertSame('קריאות', $workbook['name']);
        $this->assertCount(2, $workbook['rows']);
        $this->assertSame(self::HEADINGS, $workbook['rows'][0]);
        $this->assertSame([
            (int) $booking->serial_number,
            BookingType::find(2)->display_name,
            Status::find(3)->display_name,
            'דנה כהן',
            '012345678',
            self::PLAIN_USER,
            Unit::find(1)->displayName(),
            '2025-06-10 12:00',
            '2025-06-11 23:30',
        ], array_map(fn (mixed $cell): mixed => is_numeric($cell) && !is_string($cell) ? (int) $cell : $cell, $workbook['rows'][1]));

        // Right to left, headings frozen, a filter on the headings.
        $xml = $this->sheetXml($bytes);
        $this->assertStringContainsString('rightToLeft="true"', $xml);
        $this->assertStringContainsString('state="frozen"', $xml);
        $this->assertStringContainsString('<autoFilter ref="A1:I2"/>', $xml);
    }

    public function test_the_export_holds_the_same_bookings_as_the_list(): void
    {
        $this->bookingAt('2025-06-10 09:00:00', ['booking_type_id' => 1, 'status_id' => 1]);
        $this->bookingAt('2025-06-15 09:00:00', ['booking_type_id' => 1, 'status_id' => 3]);
        $this->bookingAt('2025-06-20 09:00:00', ['booking_type_id' => 2, 'status_id' => 1]);
        $this->bookingAt('2025-07-05 09:00:00', ['booking_type_id' => 2, 'status_id' => 3]);
        $elsewhere = $this->bookingAt('2025-06-12 09:00:00', ['unit_id' => 2, 'booking_type_id' => 1, 'status_id' => 1]);

        foreach ([self::SUPER_ADMIN, self::ADMIN] as $person) {
            foreach ([
                [],
                ['booking_type_id' => 2],
                ['status_id' => 3],
                ['from_created_at' => '2025-06-01', 'to_created_at' => '2025-06-30'],
                ['booking_type_id' => 2, 'status_id' => 1, 'from_created_at' => '2025-06-01', 'to_created_at' => '2025-06-30'],
                ['booking_type_id' => 1, 'status_id' => 3, 'from_created_at' => '2025-06-01', 'to_created_at' => '2025-06-10'],
            ] as $filters) {
                $listed = $this->as($person)->getJson(self::URL . '?per_page=100&' . http_build_query($filters))->assertOk();

                $rows = $this->readWorkbook($this->sentBytes($this->as($person)->postJson(self::URL . '/export', $filters)->assertOk()))['rows'];

                $this->assertCount(1 + $listed->json('meta.total'), $rows, $person . ' ' . json_encode($filters));

                // Same bookings, same order: the list's page (at most 100) against the export's first rows; the count
                // above covers the rest (with more booking types, the seeded bookings pass 100).
                $page = $this->serials($listed);
                $this->assertSame($page, array_map('intval', array_column(array_slice($rows, 1, count($page)), 0)));
            }
        }

        // The admin's file never holds the other unit; the filters can also come in the query string.
        $adminRows = $this->readWorkbook($this->sentBytes($this->as(self::ADMIN)->postJson(self::URL . '/export?from_created_at=2025-06-12&to_created_at=2025-06-12')->assertOk()))['rows'];
        $this->assertCount(1, $adminRows, 'only the headings: the one booking of that day is in unit 2');
        $this->assertNotContains((int) $elsewhere->serial_number, array_map('intval', array_column($adminRows, 0)));

        $superRows = $this->readWorkbook($this->sentBytes($this->as(self::SUPER_ADMIN)->postJson(self::URL . '/export?from_created_at=2025-06-12&to_created_at=2025-06-12')->assertOk()))['rows'];
        $this->assertSame([(int) $elsewhere->serial_number], array_map('intval', array_column(array_slice($superRows, 1), 0)));
    }

    public function test_the_details_export_gives_every_booking_its_answers_and_every_domain_its_own_sheet(): void
    {
        User::where('personal_number', self::PLAIN_USER)->update(['full_name' => 'דנה כהן', 'personal_id' => '012345678', 'phone' => '0521234567']);
        $garage = $this->bookingAt('2025-06-10 09:00:00', ['booking_type_id' => 2]);
        $this->answers($garage, [
            [72, null, 'אלדן'], [73, 'קורולה', null], [74, '9969418', null], [75, '0420', null], [77, '36501', null], [81, '2025-06-17', null], [82, '=1+1', null],
        ]);
        $food = $this->bookingAt('2025-06-11 09:00:00', ['booking_type_id' => 11, 'status_id' => 3]);
        $this->answers($food, [
            [7, null, 'כיבוד קל'], [6, 'ערב גיבוש', null], [8, '40', null], [9, '2025-06-20', null], [10, '12:00', null], [108, 'בניין 12, קומה 2', null], [12, '0501234567', null],
        ]);

        $sheets = $this->detailsOfJune();

        // First every booking with all its answers in one cell, in the order of the form; then a sheet for each domain with a column for each question.
        $this->assertSame(['קריאות', BookingType::find(2)->display_name, BookingType::find(11)->display_name], array_keys($sheets));
        $this->assertSame([...self::HEADINGS_WITH_PHONE, 'פרטי הקריאה'], $sheets['קריאות'][0]);
        $this->assertSame([(int) $food->serial_number, (int) $garage->serial_number], array_map('intval', array_column(array_slice($sheets['קריאות'], 1), 0)));
        $this->assertSame(
            'שם אירוע: ערב גיבוש | כיבוד: כיבוד קל | כמות אנשים: 40 | תאריך אספקה: 2025-06-20 | שעת אספקה: 12:00 | כתובת אספקה: בניין 12, קומה 2 | טלפון איש קשר: 050-1234567',
            $sheets['קריאות'][1][10]
        );
        $this->assertSame(['דנה כהן', '012345678', self::PLAIN_USER, '052-1234567'], array_slice($sheets['קריאות'][1], 3, 4));

        $garageSheet = $sheets[BookingType::find(2)->display_name];
        $this->assertSame([...self::HEADINGS_WITH_PHONE, ...FormField::where('booking_type_id', 2)->where('is_active', true)->orderBy('position')->orderBy('id')->pluck('field_display_name')->all()], $garageSheet[0]);
        $this->assertSame((int) $garage->serial_number, (int) $garageSheet[1][0]);

        // A quantity is a number, a day is a date, a code keeps its leading zero, a text that looks like a formula stays text.
        $this->assertEquals([
            'חברת ליסינג' => 'אלדן', 'דגם' => 'קורולה', 'מספר רכב' => 9969418, 'קוד רכב' => '0420', 'קילומטר נוכחי' => 36501, 'תאריך שנקבע עם מוסך מטפל' => '2025-06-17 00:00', 'הערות' => '=1+1',
        ], $this->answersOn($garageSheet));
        $this->assertSame('0420', $this->answersOn($garageSheet)['קוד רכב']);
        $this->assertEquals([
            'שם אירוע' => 'ערב גיבוש', 'כיבוד' => 'כיבוד קל', 'כמות אנשים' => 40, 'תאריך אספקה' => '2025-06-20 00:00', 'שעת אספקה' => '12:00', 'כתובת אספקה' => 'בניין 12, קומה 2', 'טלפון איש קשר' => '050-1234567',
        ], $this->answersOn($sheets[BookingType::find(11)->display_name]));
    }

    public function test_the_details_export_tells_the_choices_inside_a_choice(): void
    {
        $clothes = $this->bookingAt('2025-06-10 09:00:00', ['booking_type_id' => 3]);
        $this->answers($clothes, [
            [40, null, 'חולצה ב'], [43, '2', null], [41, null, '43'], [44, '1', null], [47, null, null],
        ]);
        $catering = $this->bookingAt('2025-06-11 09:00:00', ['booking_type_id' => 10]);
        $this->answers($catering, [
            [16, 'יום עיון', null], [29, null, 'חמגשית עם נלווים'], [31, '1', 'כשרות מיוחדת'], [32, '8', 'טבעוני'], [32, '17', 'כשרות מיוחדת'], [106, 'רס"ן לדוגמה', null],
        ]);
        $repair = $this->bookingAt('2025-06-12 09:00:00', ['booking_type_id' => 13]);
        $this->answers($repair, [[85, '21', null], [91, null, 'מזגן לא עובד']]);

        $sheets = $this->detailsOfJune();

        $this->assertSame([
            'ציוד' => 'ביגוד (מדי כותנה: חולצות גברים › חולצה ב, כמות: 2), הנעלה (נעלי חי"ר: 43, כמות: 1)',
            'סיבת הבקשה' => 'הזמנת חורף',
        ], $this->answersOn($sheets[BookingType::find(3)->display_name]));

        $this->assertSame([
            'שם אירוע' => 'יום עיון',
            'סוג מזון' => 'חמגשיות: חמגשית עם נלווים',
            'סיווג המזון' => 'בשרי (כשרות מיוחדת: 1), פרווה (טבעוני: 8, כשרות מיוחדת: 17)',
            'בחירת רמ"ד תו"ב' => 'רס"ן לדוגמה',
        ], $this->answersOn($sheets[BookingType::find(10)->display_name]));

        $this->assertEquals(['מספר מבנה' => 21, 'סוג תקלה' => 'מיזוג: מזגן לא עובד'], $this->answersOn($sheets[BookingType::find(13)->display_name]));
    }

    public function test_a_question_that_left_the_form_has_a_column_only_where_it_was_answered(): void
    {
        $label = 'בחירת רמ"ד תו"ב';
        $this->assertFalse((bool) FormField::find(107)->is_active, 'the application fills this field, nobody is asked');

        $without = $this->bookingAt('2025-06-10 09:00:00', ['booking_type_id' => 8]);
        $transport = BookingType::find(8)->display_name;
        $this->assertNotContains($label, $this->detailsOfJune()[$transport][0]);

        $this->answers($without, [[107, 'סא"ל לדוגמה', null], [98, '2025-06-10 07:30:00', null], [97, 'לא ידוע', null]]);
        $sheet = $this->detailsOfJune()[$transport];
        $this->assertContains($label, $sheet[0]);

        // A value that is not the day or the hour the question asks for is written as it is and does not stop the file.
        $this->assertSame(['תאריך התחלה' => 'לא ידוע', 'שעת התחלה' => '2025-06-10 07:30:00', $label => 'סא"ל לדוגמה'], $this->answersOn($sheet));
    }

    public function test_the_details_export_keeps_the_rights_and_the_filters_of_the_report(): void
    {
        $this->adminOf('1000095', [2]);
        $mine = $this->bookingAt('2025-06-10 09:00:00', ['booking_type_id' => 2]);
        $this->bookingAt('2025-06-11 09:00:00', ['booking_type_id' => 3]);
        $this->bookingAt('2025-06-12 09:00:00', ['booking_type_id' => 2, 'status_id' => 5]);

        $sheets = $this->detailsOfJune('1000095', ['status_id' => 1]);
        $this->assertSame(['קריאות', BookingType::find(2)->display_name], array_keys($sheets));

        foreach ($sheets as $rows) {
            $this->assertSame([(int) $mine->serial_number], array_map('intval', array_column(array_slice($rows, 1), 0)));
        }

        $audit = AuditLog::where('action', 'report.export')->sole();
        $this->assertStringStartsWith('bookings_with_details_', $audit->entity_id);
        $this->assertEquals(['status_id' => 1, 'with_details' => true, 'from_created_at' => '2025-06-01', 'to_created_at' => '2025-06-30'], $audit->after['filters']);

        $this->as(self::VICE_APPROVER)->postJson(self::URL . '/export', ['with_details' => true])->assertForbidden();
        $this->as(self::SUPER_ADMIN)->postJson(self::URL . '/export', ['with_details' => 'maybe'])->assertUnprocessable()->assertJsonValidationErrors('with_details');
    }

    public function test_every_sheet_of_the_details_export_can_be_filtered_and_keeps_its_headings_in_sight(): void
    {
        $this->bookingAt('2025-06-10 09:00:00', ['booking_type_id' => 1]);
        $this->bookingAt('2025-06-11 09:00:00', ['booking_type_id' => 1]);

        $bytes = $this->sentBytes($this->as(self::SUPER_ADMIN)->postJson(self::URL . '/export', ['with_details' => true, 'from_created_at' => '2025-06-01', 'to_created_at' => '2025-06-30'])->assertOk());

        $this->assertStringContainsString('<autoFilter ref="A1:K3"/>', $this->sheetXml($bytes));
        $this->assertStringContainsString('<autoFilter ref="A1:O3"/>', $this->sheetXml($bytes, 2));

        foreach ([1, 2] as $number) {
            $xml = $this->sheetXml($bytes, $number);
            $this->assertStringContainsString('rightToLeft="true"', $xml);
            $this->assertStringContainsString('state="frozen"', $xml);
        }

        // Nothing to report: the headings alone, and no sheet of a domain.
        $empty = $this->readSheets($this->sentBytes($this->as(self::SUPER_ADMIN)->postJson(self::URL . '/export', ['with_details' => true, 'to_created_at' => '2001-01-01'])->assertOk()));
        $this->assertSame(['קריאות' => [[...self::HEADINGS_WITH_PHONE, 'פרטי הקריאה']]], $empty);
    }

    //------------------------------- One booking -----------------------------//

    /** The history of a booking: [action, status, person, UTC time], oldest first. */
    private function history(Booking $booking, array $entries): void
    {
        foreach ($entries as [$actionTypeId, $statusId, $userId, $at]) {
            DB::table('application_logs')->insert(['booking_id' => $booking->id, 'action_type_id' => $actionTypeId, 'status_id' => $statusId, 'user_id' => $userId, 'source' => $userId === null ? 'system' : 'internal', 'created_at' => $at, 'updated_at' => $at]);
        }
    }

    public function test_one_booking_has_a_file_of_its_own(): void
    {
        $owner = User::where('personal_number', self::PLAIN_USER)->first();
        $owner->forceFill(['full_name' => 'דנה כהן', 'personal_id' => '012345678', 'phone' => '0521234567'])->save();
        $admin = User::where('personal_number', self::ADMIN)->first();
        $booking = $this->bookingAt('2025-06-10 09:00:00', ['booking_type_id' => 11, 'status_id' => 3, 'status_changed_at' => '2025-06-11 20:30:00']);
        $this->answers($booking, [
            [7, null, 'כיבוד קל'], [6, 'ערב גיבוש', null], [8, '40', null], [9, '2025-06-20', null], [12, '0501234567', null], [13, '=1+1', null],
        ]);
        $this->history($booking, [[1, 1, $owner->id, '2025-06-10 09:00:00'], [2, null, null, '2025-06-10 12:00:00'], [4, 3, $admin->id, '2025-06-11 20:30:00']]);
        foreach (['נא להביא מפות' => '2025-06-10 10:00:00', 'אושר' => '2025-06-11 20:30:00'] as $text => $at) {
            DB::table('comments')->insert(['booking_id' => $booking->id, 'user_id' => $text === 'אושר' ? $admin->id : $owner->id, 'comment' => $text, 'created_at' => $at, 'updated_at' => $at]);
        }

        $this->as(self::ADMIN);
        Carbon::setTestNow('2026-11-03 12:35:20');
        $response = $this->postJson(self::URL . "/{$booking->uuid}/export")->assertOk();

        $name = "booking_{$booking->serial_number}_2026-11-03_14-35-20.xlsx";
        $this->assertStringContainsString('attachment; filename=' . $name, $response->headers->get('Content-Disposition'));
        $this->assertSame(BookingReportService::MIME_TYPE, $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $bytes = $this->sentBytes($response);
        $this->assertSame($bytes, Storage::disk('minio')->get(self::FOLDER . '/' . $name));

        $sheets = $this->readSheets($bytes);
        $this->assertSame(['פרטי הקריאה', 'היסטוריית סטטוסים', 'הערות'], array_keys($sheets));

        // The first sheet is read like a form: what the booking is, who asked, and what they answered. A question without an answer is left out.
        $this->assertEquals([
            ['מספר קריאה', (string) $booking->serial_number],
            ['הקריאה', ''],
            ['תחום', BookingType::find(11)->display_name],
            ['סטטוס', Status::find(3)->display_name],
            ['יחידה', Unit::find(1)->displayName()],
            ['נוצרה', '2025-06-10 12:00'],
            ['סטטוס עודכן', '2025-06-11 23:30'],
            ['המבקש', ''],
            ['שם המבקש', 'דנה כהן'],
            ['מספר אישי', self::PLAIN_USER],
            ['תעודת זהות', '012345678'],
            ['טלפון', '052-1234567'],
            ['התשובות בטופס', ''],
            ['שם אירוע', 'ערב גיבוש'],
            ['כיבוד', 'כיבוד קל'],
            ['כמות אנשים', 40],
            ['תאריך אספקה', '2025-06-20 00:00'],
            ['טלפון איש קשר', '050-1234567'],
            [FormField::find(13)->field_display_name, '=1+1'],
        ], array_map(fn (array $row): array => array_pad($row, 2, ''), $sheets['פרטי הקריאה']));

        $this->assertEquals([
            ['תאריך ושעה', 'סטטוס', 'פעולה', 'בוצע על ידי', 'שעות בסטטוס'],
            ['2025-06-10 12:00', Status::find(1)->display_name, 'פתיחת הזמנה', 'דנה כהן', 3],
            ['2025-06-10 15:00', '', 'עדכון הזמנה', 'המערכת', 32.5],
            ['2025-06-11 23:30', Status::find(3)->display_name, 'אישור הזמנה', $admin->full_name, ''],
        ], array_map(fn (array $row): array => array_pad($row, 5, ''), $sheets['היסטוריית סטטוסים']));

        $this->assertSame([
            ['תאריך ושעה', 'נכתבה על ידי', 'הערה'],
            ['2025-06-10 13:00', 'דנה כהן', 'נא להביא מפות'],
            ['2025-06-11 23:30', $admin->full_name, 'אושר'],
        ], $sheets['הערות']);

        // The history of the booking tells who took its report.
        $audit = AuditLog::where('action', 'report.export')->sole();
        $this->assertSame([self::ADMIN, 'success', $name, (int) $booking->serial_number, 11, 1], [$audit->actor_id, $audit->result, $audit->entity_id, (int) $audit->booking_serial, (int) $audit->booking_type_id, (int) $audit->unit_id]);
        $this->assertEquals(['file' => $name, 'key' => self::FOLDER . '/' . $name, 'rows' => 1], $audit->after);
    }

    public function test_the_file_of_one_booking_counts_its_files_and_has_no_empty_parts(): void
    {
        $booking = $this->bookingAt('2025-06-10 09:00:00', ['booking_type_id' => 13]);

        foreach (['a1', 'b2'] as $name) {
            $id = DB::table('files')->insertGetId(['name' => $name, 'display_name' => $name, 'path' => "x/{$name}.pdf", 'file_name' => "{$name}.pdf", 'created_at' => now(), 'updated_at' => now()]);
            DB::table('booking_has_files')->insert(['booking_id' => $booking->id, 'file_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
        }

        $sheets = $this->readSheets($this->sentBytes($this->as(self::SUPER_ADMIN)->postJson(self::URL . "/{$booking->serial_number}/export")->assertOk()));

        $this->assertSame(['פרטי הקריאה', 'היסטוריית סטטוסים'], array_keys($sheets), 'no comments, no sheet for them');
        $lines = array_column(array_map(fn (array $row): array => array_pad($row, 2, ''), $sheets['פרטי הקריאה']), 1, 0);
        $this->assertEquals(2, $lines['קבצים מצורפים']);
        $this->assertArrayNotHasKey('התשובות בטופס', $lines);
        $this->assertArrayNotHasKey('מחלקה', $lines);
    }

    public function test_the_file_of_one_booking_keeps_the_rights_of_the_report(): void
    {
        $this->adminOf('1000097', [2])->givePermissionTo(PermissionEnum::VICE_APPROVER->keyForId(1));
        $mine = $this->bookingAt('2025-06-10 09:00:00', ['booking_type_id' => 2]);
        $otherType = $this->bookingAt('2025-06-11 09:00:00', ['booking_type_id' => 3]);
        $onlyHandled = $this->bookingAt('2025-06-12 09:00:00', ['booking_type_id' => 1]);
        $otherUnit = $this->bookingAt('2025-06-13 09:00:00', ['booking_type_id' => 2, 'unit_id' => 2]);
        $ask = fn (string $person, string $key): TestResponse => $this->as($person)->postJson(self::URL . "/{$key}/export");

        foreach ([$otherType, $onlyHandled, $otherUnit] as $booking) {
            $ask('1000097', (string) $booking->serial_number)->assertNotFound()->assertJsonPath('message', HttpStatusCodeEnum::DENIED_MESSAGE);
            $ask('1000097', $booking->uuid)->assertNotFound();
        }

        foreach (['999999999', (string) Str::uuid(), 'no-such-key'] as $key) {
            $ask(self::SUPER_ADMIN, $key)->assertNotFound();
        }

        foreach ([self::VICE_APPROVER, self::PLAIN_USER, self::NO_ROLE] as $person) {
            $ask($person, $mine->uuid)->assertForbidden();
        }

        Storage::disk('minio')->assertDirectoryEmpty(self::FOLDER);
        $this->assertSame(0, AuditLog::where('action', 'report.export')->count());

        $this->sentBytes($ask('1000097', $mine->uuid)->assertOk());
        $this->sentBytes($ask(self::SUPER_ADMIN, (string) $otherUnit->serial_number)->assertOk());
        $this->assertCount(2, Storage::disk('minio')->allFiles(self::FOLDER));
    }

    public function test_a_name_that_looks_like_a_formula_stays_text(): void
    {
        $formula = '=HYPERLINK("http://example.com/x","click")';
        User::where('personal_number', self::PLAIN_USER)->update(['full_name' => $formula]);
        $this->bookingAt('2025-08-01 10:00:00');

        $bytes = $this->sentBytes($this->as(self::SUPER_ADMIN)->postJson(self::URL . '/export', ['from_created_at' => '2025-08-01', 'to_created_at' => '2025-08-01'])->assertOk());

        $xml = $this->sheetXml($bytes);
        $this->assertStringNotContainsString('<f>', $xml, 'no cell may hold a formula');
        $this->assertStringContainsString('t="inlineStr"><is><t>=HYPERLINK(', $xml);
        $this->assertSame($formula, $this->readWorkbook($bytes)['rows'][1][3]);
    }

    public function test_two_exports_in_the_same_second_keep_both_files(): void
    {
        $this->as(self::SUPER_ADMIN);
        Carbon::setTestNow('2026-11-03 12:35:20');

        $expected = ['bookings_2026-11-03_14-35-20.xlsx', 'bookings_2026-11-03_14-35-20_2.xlsx', 'bookings_2026-11-03_14-35-20_3.xlsx'];

        foreach ($expected as $name) {
            $response = $this->postJson(self::URL . '/export', ['to_created_at' => '2001-01-01'])->assertOk();

            // The download carries the name the copy has in the bucket.
            $this->assertStringContainsString('filename=' . $name, $response->headers->get('Content-Disposition'));
            $this->sentBytes($response);
        }

        $this->assertEqualsCanonicalizing($expected, array_map('basename', Storage::disk('minio')->allFiles(self::FOLDER)));
    }

    public function test_the_export_is_audited_and_the_list_is_not(): void
    {
        $this->bookingAt('2025-06-10 09:00:00', ['booking_type_id' => 2]);
        $this->bookingAt('2025-06-11 09:00:00', ['booking_type_id' => 2]);
        $this->bookingAt('2025-06-12 09:00:00', ['booking_type_id' => 1]);

        $this->as(self::ADMIN)->getJson(self::URL)->assertOk();
        $this->assertSame(0, AuditLog::where('action', 'report.export')->count());

        $filters = ['booking_type_id' => 2, 'from_created_at' => '2025-06-01', 'to_created_at' => '2025-06-30'];
        $this->sentBytes($this->as(self::ADMIN)->postJson(self::URL . '/export', $filters + ['page' => 3])->assertOk());

        $audit = AuditLog::where('action', 'report.export')->sole();
        $name = basename(Storage::disk('minio')->allFiles(self::FOLDER)[0]);

        $this->assertSame(self::ADMIN, $audit->actor_id);
        $this->assertSame('success', $audit->result);
        $this->assertSame('report', $audit->entity_type);
        $this->assertSame($name, $audit->entity_id);
        $this->assertSame(2, (int) $audit->booking_type_id);
        $this->assertEquals(['file' => $name, 'key' => self::FOLDER . '/' . $name, 'rows' => 2, 'filters' => $filters], $audit->after);
    }

    public function test_an_export_of_nothing_is_still_a_file_with_the_headings(): void
    {
        $bytes = $this->sentBytes($this->as(self::SUPER_ADMIN)->postJson(self::URL . '/export', ['from_created_at' => '2001-01-01', 'to_created_at' => '2001-01-02'])->assertOk());

        $this->assertSame([self::HEADINGS], $this->readWorkbook($bytes)['rows']);
        $this->assertStringContainsString('<autoFilter ref="A1:I1"/>', $this->sheetXml($bytes));
        $this->assertCount(1, Storage::disk('minio')->allFiles(self::FOLDER));
    }

    public function test_a_long_export_loses_and_repeats_no_booking(): void
    {
        $owner = User::where('personal_number', self::PLAIN_USER)->value('id');
        $rows = [];

        // More than two reads of 500 bookings; each one minute after the one before.
        foreach (range(1, 1100) as $i) {
            $at = Carbon::parse('2024-01-01 00:00:00', 'UTC')->addMinutes($i)->format('Y-m-d H:i:s');
            $rows[] = [
                'uuid' => (string) Str::uuid(), 'serial_number' => 820000000 + $i, 'unit_id' => 1, 'booking_type_id' => 3, 'user_id' => $owner,
                'status_id' => 1, 'version' => 1, 'ext_status_id' => 1, 'status_source' => 'external',
                'status_changed_at' => $at, 'created_at' => $at, 'updated_at' => $at,
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('bookings')->insert($chunk);
        }

        $bytes = $this->sentBytes($this->as(self::SUPER_ADMIN)->postJson(self::URL . '/export', ['from_created_at' => '2024-01-01', 'to_created_at' => '2024-12-31'])->assertOk());
        $sheet = $this->readWorkbook($bytes)['rows'];

        $this->assertCount(1101, $sheet);
        $this->assertSame(range(820001100, 820000001), array_map('intval', array_column(array_slice($sheet, 1), 0)));
        $this->assertStringContainsString('<autoFilter ref="A1:I1101"/>', $this->sheetXml($bytes));
    }

    public function test_a_bucket_that_cannot_be_written_stops_the_export(): void
    {
        // A root below a plain file cannot be created.
        $blocker = tempnam(sys_get_temp_dir(), 'blocker_');
        config([
            'filesystems.disks.broken' => ['driver' => 'local', 'root' => $blocker . DIRECTORY_SEPARATOR . 'bucket', 'throw' => true],
            'filesystems.storage_service' => 'broken',
        ]);
        $leftovers = fn (): int => count(glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bookings_*') ?: []);
        $before = $leftovers();

        $this->as(self::SUPER_ADMIN)->postJson(self::URL . '/export')
            ->assertStatus(503)
            ->assertJsonPath('message', 'שמירת הדוח בגיבוי באחסון הקבצים נכשלה, ולכן הקובץ לא נשלח. נסו שוב בעוד כמה דקות.');

        $this->assertSame($before, $leftovers(), 'the file that was built is not left behind');
        $this->assertSame(1, AuditLog::where('action', 'report.export')->where('result', 'failed')->count());
        $this->assertSame(0, AuditLog::where('action', 'report.export')->where('result', 'success')->count());

        @unlink($blocker);
    }
}
