<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingSupplierDetail;
use App\Models\Comment;
use App\Models\RequiredSupplierDetail;
use App\Models\SyncFile;
use App\Models\User;
use App\Services\BookingQueryService;
use App\Services\BookingStatusExportService;
use App\Services\BookingStatusSnapshotService;
use App\Services\ImportBookingService;
use App\Services\OrgExportService;
use App\Services\SystemReferencesExportService;
use App\Services\UsersExportService;
use App\Support\AccessScope;
use App\Support\ViewAs;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What the domain commander writes for the requester on two domains: transportation (8) - a reference number; out of unit food (10) - a work
 * order number, the supplier's name and phone; both - the number of the operations room, always optional.
 *
 * The camp commander decides which of them must be filled before a booking is closed (3 -> 5). The details live in a table of their own and are
 * shown on the website only: nothing of them reaches a JSON file, and saving them leaves the booking's own row as it was.
 */
class SupplierDetailsTest extends HatchTestCase
{
    private const SERIAL = 5901;
    private const LIST = '/api/bookings-approver-management/bookings';
    private const SETTINGS = '/api/bookings-approver-management/settings';
    private const REQUIRED = '/api/bookings-admin-management/supplier-details';

    private const TRANSPORT = 8;
    private const FOOD = 10;

    private const OFFICER = '1000008';

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function booking(int $statusId = 3, int $bookingTypeId = self::TRANSPORT, array $attributes = []): Booking
    {
        return Booking::create($attributes + [
            'serial_number' => self::SERIAL,
            'unit_id' => 1,
            'booking_type_id' => $bookingTypeId,
            'user_id' => User::where('personal_number', self::PLAIN_USER)->value('id'),
            'status_id' => $statusId,
            'ext_status_id' => $statusId,
            'status_source' => 'external',
            'status_changed_at' => now(),
            'version' => 1,
        ]);
    }

    private function fill(array $details, string $person = self::APPROVER, int $serial = self::SERIAL): TestResponse
    {
        return $this->as($person)->putJson(self::LIST . "/{$serial}/supplier-details", ['supplier_details' => $details]);
    }

    private function move(string $person, int $statusId, int $version, array $extra = [], array $headers = []): TestResponse
    {
        return $this->as($person)->postJson(self::LIST . '/' . self::SERIAL . '/status', ['status_id' => $statusId, 'version' => $version] + $extra, $headers);
    }

    private function require(string $name, bool $isRequired = true, int $bookingTypeId = self::TRANSPORT, string $person = self::ADMIN, int $unitId = 1): TestResponse
    {
        return $this->as($person)->putJson(self::REQUIRED . "/{$unitId}/{$bookingTypeId}", ['name' => $name, 'is_required' => $isRequired]);
    }

    private function seenByManager(string $person = self::APPROVER): ?array
    {
        return $this->as($person)->getJson(self::LIST . '/' . self::SERIAL)->assertOk()->json('data.supplier_details');
    }

    private function seenByRequester(Booking $booking): ?array
    {
        return $this->as(self::PLAIN_USER)->getJson("/api/bookings/{$booking->uuid}")->assertOk()->json('data.supplier_details');
    }

    /** @return array<int, array<string, mixed>> the buttons of the person on the booking, by the status they lead to */
    private function buttons(string $person): array
    {
        return array_column($this->as($person)->getJson(self::LIST . '?ids=' . self::SERIAL)->assertOk()->json('data.0.actions') ?? [], null, 'status_id');
    }

    private function saved(): ?array
    {
        return BookingSupplierDetail::query()->first()?->only(['reference_number', 'work_order_number', 'supplier_name', 'supplier_phone', 'operations_room_number']);
    }

    private function controlOfficer(int $bookingTypeId = self::TRANSPORT): string
    {
        $role = $bookingTypeId === self::TRANSPORT ? RoleEnum::TRANSPORTATION_CONTROL_OFFICER : RoleEnum::OUT_UNIT_FOOD_CONTROL_OFFICER;
        $officer = User::factory()->create(['personal_number' => self::OFFICER, 'unit_id' => 1, 'personal_id' => '323456789']);
        $officer->assignRole($role->value);
        $officer->givePermissionTo($role->toPermissionEnum()->keyForId($bookingTypeId));

        return self::OFFICER;
    }

    //----------------------------- Which details, and on which domains --------------------------------//

    public function test_each_of_the_two_domains_has_its_own_details(): void
    {
        $this->booking();
        $transport = $this->seenByManager();

        $this->assertTrue($transport['can_edit']);
        $this->assertNull($transport['updated_by']);
        $this->assertNull($transport['updated_at']);
        $this->assertSame([
            ['name' => 'reference_number', 'label' => 'מספר אסמכתא', 'kind' => 'text', 'max_length' => 50, 'is_required' => false, 'value' => null],
            ['name' => 'operations_room_number', 'label' => 'מספר חמ"ל', 'kind' => 'text', 'max_length' => 50, 'is_required' => false, 'value' => null],
        ], $transport['fields']);

        Booking::query()->delete();
        $this->booking(bookingTypeId: self::FOOD);
        $food = $this->seenByManager();

        $this->assertSame(['work_order_number', 'supplier_name', 'supplier_phone', 'operations_room_number'], array_column($food['fields'], 'name'));
        $this->assertSame(['מספר פק"א', 'שם הספק', 'טלפון הספק', 'מספר חמ"ל'], array_column($food['fields'], 'label'));
        $this->assertSame(['text', 'text', 'tel', 'text'], array_column($food['fields'], 'kind'));
    }

    /** @return array<string, array{0: int}> */
    public static function otherDomains(): array
    {
        return ['cars' => [1], 'car care' => [2], 'equipment' => [3], 'barber' => [5], 'food in the unit' => [11], 'construction' => [13]];
    }

    #[DataProvider('otherDomains')]
    public function test_no_other_domain_has_them(int $bookingTypeId): void
    {
        $booking = $this->booking(3, $bookingTypeId);

        $this->assertNull($this->seenByManager(self::ADMIN));
        $this->assertNull($this->seenByRequester($booking));
        $this->assertSame([false], array_values(array_unique(array_column($this->buttons(self::ADMIN), 'fills_supplier_details'))));
        $this->fill(['reference_number' => '1'], self::ADMIN)->assertForbidden();
        $this->require('reference_number', true, $bookingTypeId, self::SUPER_ADMIN)->assertUnprocessable();
        $settings = $this->as(self::ADMIN)->getJson(self::SETTINGS . "/1/{$bookingTypeId}")->assertOk();
        $settings->assertJsonPath('data.supplier_details', [])->assertJsonPath('data.can_edit_supplier_details', false);
        $this->assertNull($this->saved());
    }

    public function test_a_detail_of_the_other_domain_is_refused(): void
    {
        $this->booking();

        $this->fill(['supplier_name' => 'ספק'])->assertUnprocessable()->assertJsonPath('message', 'אחד או יותר מהפרטים שנשלחו אינו שייך לתחום');
        $this->fill(['anything' => '1'])->assertUnprocessable();
        $this->move(self::APPROVER, 5, 1, ['supplier_details' => ['supplier_name' => 'ספק']])->assertUnprocessable();
        $this->require('supplier_name')->assertUnprocessable();
        $this->assertNull($this->saved());
        $this->assertSame(3, (int) Booking::query()->value('status_id'));
    }

    //----------------------------- Who fills, and when --------------------------------//

    public function test_the_domain_commander_the_camp_commander_and_the_super_admin_fill_them(): void
    {
        $this->booking();

        foreach ([self::APPROVER => 'א-1', self::ADMIN => 'א-2', self::SUPER_ADMIN => 'א-3'] as $person => $number) {
            $this->fill(['reference_number' => $number], (string) $person)
                ->assertOk()
                ->assertJsonPath('data.changed', ['מספר אסמכתא'])
                ->assertJsonPath('message', 'הפרטים נשמרו');

            $seen = $this->seenByManager((string) $person);
            $this->assertTrue($seen['can_edit']);
            $this->assertSame($number, $seen['fields'][0]['value']);
            $this->assertSame(User::where('personal_number', $person)->value('full_name'), $seen['updated_by']);
            $this->assertNotNull($seen['updated_at']);
        }

        $this->assertSame(1, BookingSupplierDetail::query()->count(), 'one row for a booking');
    }

    public function test_the_others_only_look_or_do_not_see_the_booking_at_all(): void
    {
        $this->booking();
        $this->fill(['reference_number' => '7788'])->assertOk();
        $this->controlOfficer();
        $elsewhere = User::factory()->create(['personal_number' => '1000052', 'unit_id' => 2]);
        $elsewhere->assignRole(RoleEnum::APPROVER->value);
        $elsewhere->givePermissionTo('approver_8');
        $otherDomain = User::factory()->create(['personal_number' => '1000053', 'unit_id' => 1]);
        $otherDomain->assignRole(RoleEnum::APPROVER->value);
        $otherDomain->givePermissionTo('approver_10');

        $viceApprover = $this->seenByManager(self::VICE_APPROVER);
        $this->assertFalse($viceApprover['can_edit'], 'the vice approver reads');
        $this->assertSame('7788', $viceApprover['fields'][0]['value']);
        $this->fill(['reference_number' => '1'], self::VICE_APPROVER)->assertForbidden();
        $this->assertSame(1, AuditLog::where('action', 'booking.values.update')->where('result', 'denied')->count());

        $this->fill(['reference_number' => '1'], self::OFFICER)->assertNotFound();
        $this->fill(['reference_number' => '1'], '1000052')->assertNotFound();
        $this->fill(['reference_number' => '1'], '1000053')->assertNotFound();
        $this->fill(['reference_number' => '1'], self::PLAIN_USER)->assertForbidden();

        $this->assertSame('7788', $this->saved()['reference_number']);
    }

    /** @return array<string, array{0: int, 1: bool}> */
    public static function statuses(): array
    {
        return [
            'received' => [1, false],
            'the control officer approved' => [17, false],
            'waits for the supplier number' => [10, false],
            'waits for an external party' => [19, false],
            'finally approved' => [3, true],
            'closed' => [5, true],
            'refused' => [4, false],
            'canceled by the requester' => [6, false],
            'canceled by the approver' => [7, false],
            'waits for the answer to a cancellation' => [20, false],
        ];
    }

    #[DataProvider('statuses')]
    public function test_they_are_filled_from_the_final_approval_on(int $statusId, bool $may): void
    {
        $this->booking($statusId, self::FOOD, ['parked_status_id' => in_array($statusId, [10, 19], true) ? 1 : ($statusId === 20 ? 3 : null)]);

        $this->assertSame($may, $this->seenByManager()['can_edit']);
        $answer = $this->fill(['work_order_number' => '55']);
        $may ? $answer->assertOk() : $answer->assertUnprocessable()->assertJsonPath('message', 'אפשר למלא את הפרטים הנוספים מהאישור הסופי ואילך');
        $this->assertSame($may ? '55' : null, $this->saved()['work_order_number'] ?? null);
    }

    public function test_the_booking_is_found_by_its_uuid_too(): void
    {
        $booking = $this->booking();

        $this->as(self::APPROVER)->putJson(self::LIST . "/{$booking->uuid}/supplier-details", ['supplier_details' => ['reference_number' => '1']])->assertOk();
        $this->as(self::APPROVER)->putJson(self::LIST . '/999999/supplier-details', ['supplier_details' => ['reference_number' => '1']])->assertNotFound();
        $this->as(self::APPROVER)->putJson(self::LIST . '/0f8fad5b-d9cb-469f-a165-70867728950e/supplier-details', ['supplier_details' => ['reference_number' => '1']])->assertNotFound();
    }

    public function test_looking_as_another_role_saves_nothing(): void
    {
        config(['services.view_as.enabled' => true]);
        $this->booking();
        $headers = [ViewAs::HEADER => 'role=approver;types=8'];

        $this->as(self::SUPER_ADMIN)->putJson(self::LIST . '/' . self::SERIAL . '/supplier-details', ['supplier_details' => ['reference_number' => '1']], $headers)->assertStatus(423);
        $this->as(self::SUPER_ADMIN)->putJson(self::REQUIRED . '/1/8', ['name' => 'reference_number', 'is_required' => true], $headers)->assertStatus(423);

        $this->assertNull($this->saved());
        $this->assertSame(0, RequiredSupplierDetail::query()->count());
    }

    //----------------------------- The values --------------------------------//

    public function test_only_what_was_sent_changes_and_an_empty_value_clears(): void
    {
        $this->booking(bookingTypeId: self::FOOD);

        $this->fill(['work_order_number' => ' 4500  12 ', 'supplier_name' => 'מאפיית הצפון', 'supplier_phone' => '050-123-4567', 'operations_room_number' => '*3456'])->assertOk();
        $this->assertSame([
            'reference_number' => null,
            'work_order_number' => '4500 12',
            'supplier_name' => 'מאפיית הצפון',
            'supplier_phone' => '0501234567',
            'operations_room_number' => '*3456',
        ], $this->saved());

        $this->fill(['supplier_name' => ''])->assertOk()->assertJsonPath('data.changed', ['שם הספק']);
        $this->fill(['operations_room_number' => null])->assertOk();
        $this->assertSame(['4500 12', null, '0501234567', null], array_values(array_slice($this->saved(), 1)));

        $this->fill(['supplier_phone' => '0501234567'])->assertUnprocessable()->assertJsonPath('message', 'לא בוצע שינוי');
        $this->as(self::APPROVER)->putJson(self::LIST . '/' . self::SERIAL . '/supplier-details', [])->assertUnprocessable();
        $this->as(self::APPROVER)->putJson(self::LIST . '/' . self::SERIAL . '/supplier-details', ['supplier_details' => ['supplier_name' => ['x']]])->assertUnprocessable();
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function phones(): array
    {
        return [
            'mobile' => ['0501234567', '0501234567'],
            'mobile with a dash' => ['052-1234567', '0521234567'],
            'mobile from abroad' => ['+972-50-1234567', '0501234567'],
            'landline' => ['03-1234567', '031234567'],
            'toll free' => ['1-700-123456', '1700123456'],
            'short number' => ['1234', '1234'],
            'a digit is missing' => ['050123456', null],
            'a digit too many' => ['05012345678', null],
            'two digits' => ['12', null],
            'text' => ['אין', null],
            'text beside a number' => ['0501234567 דני', null],
        ];
    }

    #[DataProvider('phones')]
    public function test_the_phone_is_kept_as_digits_and_a_wrong_one_is_refused(string $typed, ?string $kept): void
    {
        $this->booking(bookingTypeId: self::FOOD);
        $answer = $this->fill(['supplier_phone' => $typed]);

        $kept !== null ? $answer->assertOk() : $answer->assertUnprocessable()->assertJsonPath('errors', ['supplier_details.supplier_phone' => ['מספר הטלפון אינו תקין']]);
        $this->assertSame($kept, $this->saved()['supplier_phone'] ?? null);
    }

    public function test_marks_nobody_sees_are_taken_out_and_a_long_value_is_refused(): void
    {
        $this->booking(bookingTypeId: self::FOOD);

        $this->fill(['supplier_name' => "\u{200F}ספק\u{00A0}א\nב\u{202C}"])->assertOk();
        $this->assertSame('ספק א ב', $this->saved()['supplier_name']);

        $this->fill(['supplier_name' => str_repeat('א', 100), 'work_order_number' => str_repeat('1', 50)])->assertOk();
        $this->fill(['supplier_name' => str_repeat('א', 101), 'work_order_number' => str_repeat('1', 51)])
            ->assertUnprocessable()
            ->assertJsonPath('errors', [
                'supplier_details.supplier_name' => ['שם הספק ארוך מ-100 תווים'],
                'supplier_details.work_order_number' => ['מספר פק"א ארוך מ-50 תווים'],
            ]);
        $this->fill(['supplier_name' => str_repeat('א', 501)])->assertUnprocessable()->assertJsonPath('message', 'אחד או יותר מהנתונים שנשלחו אינו תקין.');
    }

    public function test_the_history_keeps_who_wrote_what(): void
    {
        $this->booking();
        $this->fill(['reference_number' => '100', 'operations_room_number' => '03-7654321'])->assertOk();
        $this->fill(['reference_number' => '200'], self::ADMIN)->assertOk();

        [$first, $second] = AuditLog::where('action', 'booking.values.update')->orderBy('id')->get()->all();

        $this->assertEquals(['מספר אסמכתא' => null, 'מספר חמ"ל' => null], $first->before);
        $this->assertEquals(['מספר אסמכתא' => '100', 'מספר חמ"ל' => '03-7654321'], $first->after);
        $this->assertSame([self::SERIAL, 1, self::TRANSPORT, self::APPROVER], [(int) $first->booking_serial, (int) $first->unit_id, (int) $first->booking_type_id, $first->actor_id]);
        $this->assertEquals(['מספר אסמכתא' => '100'], $second->before);
        $this->assertEquals(['מספר אסמכתא' => '200'], $second->after);
        $this->assertSame(self::ADMIN, $second->actor_id);
    }

    //----------------------------- Together with the approval and the closing --------------------------------//

    public function test_the_final_approval_can_carry_them(): void
    {
        $this->booking(10, attributes: ['parked_status_id' => 17]);

        $this->assertTrue($this->buttons(self::APPROVER)[3]['fills_supplier_details']);
        $this->assertFalse($this->buttons(self::APPROVER)[4]['fills_supplier_details'], 'a refusal asks for nothing');
        $this->assertFalse($this->buttons(self::VICE_APPROVER)[3]['fills_supplier_details'], 'the vice approver approves without them');

        $this->move(self::APPROVER, 3, 1, ['supplier_details' => ['reference_number' => 'AB-12', 'operations_room_number' => null], 'comment' => 'מאושר'])->assertOk()->assertJsonPath('data.version', 2);

        $this->assertSame('AB-12', $this->saved()['reference_number']);
        $audit = AuditLog::where('action', 'booking.status_change')->firstOrFail();
        $this->assertSame(['מספר אסמכתא' => 'AB-12'], $audit->after['values']);
        $this->assertSame(['מספר אסמכתא' => null], $audit->before['values']);
        $this->assertSame(0, AuditLog::where('action', 'booking.values.update')->count(), 'one move, one line in the history');
    }

    public function test_a_wrong_value_stops_the_whole_move(): void
    {
        $this->booking(17, self::FOOD);

        $this->move(self::APPROVER, 3, 1, ['supplier_details' => ['supplier_phone' => '05'], 'comment' => 'מאושר'])
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['supplier_details.supplier_phone' => ['מספר הטלפון אינו תקין']]);

        $this->assertSame([17, 1], [(int) Booking::query()->value('status_id'), (int) Booking::query()->value('version')]);
        $this->assertNull($this->saved());
        $this->assertSame(0, Comment::query()->count());
    }

    public function test_only_who_fills_them_sends_them_with_a_move_and_only_with_those_two_moves(): void
    {
        $this->booking(17);

        $this->move(self::VICE_APPROVER, 3, 1, ['supplier_details' => ['reference_number' => '1']])->assertForbidden();
        $this->move(self::APPROVER, 4, 1, ['supplier_details' => ['reference_number' => '1'], 'comment' => 'סיבה'])->assertForbidden();
        $this->move(self::APPROVER, 8, 1, ['supplier_details' => ['reference_number' => '1']])->assertForbidden();
        $this->assertNull($this->saved());

        $this->move(self::VICE_APPROVER, 3, 1, ['supplier_details' => []])->assertOk();
    }

    /** Refusing a request to cancel brings the booking back to 3, and is not an approval of it. */
    public function test_a_refused_cancellation_asks_for_nothing(): void
    {
        $this->booking(20, self::FOOD, ['parked_status_id' => 3]);
        $this->require('work_order_number', bookingTypeId: self::FOOD)->assertOk();

        $buttons = $this->buttons(self::APPROVER);
        $this->assertSame([false, []], [$buttons[3]['fills_supplier_details'], $buttons[3]['missing_supplier_details']]);
        $this->assertFalse($buttons[6]['fills_supplier_details']);

        $this->move(self::APPROVER, 3, 1, ['supplier_details' => ['work_order_number' => '1'], 'comment' => 'סיבה'])->assertForbidden();
        $this->move(self::APPROVER, 3, 1, ['comment' => 'סיבה'])->assertOk();
        $this->assertNull($this->saved());
    }

    public function test_the_same_send_twice_is_one_move_and_other_details_are_another(): void
    {
        $this->booking();
        $key = ['Idempotency-Key' => 'details-1'];

        $this->move(self::APPROVER, 5, 1, ['supplier_details' => ['reference_number' => '1']], $key)->assertOk()->assertJsonPath('data.version', 2);
        $this->move(self::APPROVER, 5, 1, ['supplier_details' => ['reference_number' => '1']], $key)->assertOk()->assertJsonPath('data.version', 2);
        $this->move(self::APPROVER, 5, 1, ['supplier_details' => ['reference_number' => '2']], $key)->assertUnprocessable()->assertJsonPath('message', 'מפתח הפעולה כבר שימש לבקשה אחרת');

        $this->assertSame('1', $this->saved()['reference_number']);
        $this->assertSame(1, AuditLog::where('action', 'booking.status_change')->where('result', 'success')->count());
    }

    //----------------------------- What must be filled before the closing --------------------------------//

    public function test_nothing_is_a_must_until_the_camp_commander_says_so(): void
    {
        $this->booking();

        $buttons = $this->buttons(self::APPROVER);
        $this->assertSame([true, []], [$buttons[5]['fills_supplier_details'], $buttons[5]['missing_supplier_details']]);
        $this->assertSame([false, []], [$buttons[7]['fills_supplier_details'], $buttons[7]['missing_supplier_details']]);
        $this->assertTrue($this->buttons(self::VICE_APPROVER)[5]['enabled']);
        $this->move(self::APPROVER, 5, 1)->assertOk();
    }

    public function test_a_must_that_is_empty_stops_the_closing(): void
    {
        $this->booking();
        $this->require('reference_number')->assertOk();

        $this->assertTrue($this->seenByManager()['fields'][0]['is_required']);
        $closing = $this->buttons(self::APPROVER)[5];
        $this->assertSame([true, ['מספר אסמכתא'], true, null], [$closing['fills_supplier_details'], $closing['missing_supplier_details'], $closing['enabled'], $closing['disabled_reason']]);
        $this->assertSame([], $this->buttons(self::APPROVER)[7]['missing_supplier_details'], 'canceling asks for nothing');

        $refused = $this->move(self::APPROVER, 5, 1)->assertUnprocessable();
        $refused->assertJsonPath('errors', ['supplier_details.reference_number' => ['יש למלא מספר אסמכתא לפני סיום הקריאה']]);
        $this->move(self::APPROVER, 5, 1, ['supplier_details' => ['reference_number' => '  ']])->assertUnprocessable();
        $this->move(self::SUPER_ADMIN, 5, 1)->assertUnprocessable();
        $this->assertSame(3, (int) Booking::query()->value('status_id'));

        $this->move(self::APPROVER, 5, 1, ['supplier_details' => ['reference_number' => '9001']])->assertOk()->assertJsonPath('data.status_id', 5);
        $this->assertSame('9001', $this->saved()['reference_number']);
    }

    public function test_a_must_that_was_filled_before_is_enough(): void
    {
        $this->booking();
        $this->require('reference_number')->assertOk();
        $this->fill(['reference_number' => '9001'])->assertOk();

        $this->assertSame([], $this->buttons(self::APPROVER)[5]['missing_supplier_details']);
        $this->move(self::APPROVER, 5, 1, ['supplier_details' => ['reference_number' => null]])->assertUnprocessable();
        $this->move(self::APPROVER, 5, 1)->assertOk();
    }

    public function test_who_does_not_fill_waits_for_the_domain_commander(): void
    {
        $this->booking(3, self::FOOD);
        $this->require('work_order_number', bookingTypeId: self::FOOD)->assertOk();
        $this->require('supplier_phone', bookingTypeId: self::FOOD)->assertOk();
        $waiting = 'לפני הסיום מפקד התחום צריך למלא: מספר פק"א, טלפון הספק';

        $closing = $this->buttons(self::VICE_APPROVER)[5];
        $this->assertSame([false, ['מספר פק"א', 'טלפון הספק'], false, $waiting], [$closing['fills_supplier_details'], $closing['missing_supplier_details'], $closing['enabled'], $closing['disabled_reason']]);
        $this->move(self::VICE_APPROVER, 5, 1)->assertUnprocessable()->assertJsonPath('message', $waiting);
        $this->assertTrue($this->buttons(self::VICE_APPROVER)[7]['enabled'], 'canceling stays');

        $this->fill(['work_order_number' => '1', 'supplier_phone' => '0501234567'])->assertOk();

        $this->assertTrue($this->buttons(self::VICE_APPROVER)[5]['enabled']);
        $this->move(self::VICE_APPROVER, 5, 1)->assertOk();
    }

    public function test_the_must_stops_neither_the_approval_nor_a_cancellation(): void
    {
        $this->booking(17);
        $this->require('reference_number')->assertOk();

        $this->assertSame([], $this->buttons(self::APPROVER)[3]['missing_supplier_details']);
        $this->move(self::APPROVER, 3, 1)->assertOk();
        $this->move(self::APPROVER, 7, 2, ['comment' => 'אין צורך'])->assertOk();
    }

    public function test_the_must_is_of_one_unit(): void
    {
        $this->booking();
        $this->require('reference_number', person: self::SUPER_ADMIN, unitId: 2)->assertOk();

        $this->assertSame([], $this->buttons(self::APPROVER)[5]['missing_supplier_details']);
        $this->move(self::APPROVER, 5, 1)->assertOk();
    }

    /** The application closes without the website, so the website lets the details be written after a closing too. */
    public function test_a_booking_closed_in_the_application_is_completed_later(): void
    {
        $this->booking(3, self::FOOD, ['is_exported' => true, 'is_status_exported' => true]);
        $this->require('work_order_number', bookingTypeId: self::FOOD)->assertOk();
        $this->putBookingFile([$this->changeRecord(self::SERIAL, 5, now()->addMinute()->getTimestamp())]);
        app(ImportBookingService::class)->importFromBucket(sync: true);

        $this->assertSame(5, (int) Booking::query()->value('status_id'));
        $this->assertTrue($this->seenByManager()['can_edit']);

        $this->fill(['operations_room_number' => '1234'])->assertOk();
        $this->fill(['work_order_number' => '4500'])->assertOk();
        $this->fill(['work_order_number' => null])
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['supplier_details.work_order_number' => ['מספר פק"א הוא שדה חובה, ואי אפשר למחוק אותו אחרי שהקריאה נסגרה']]);
        $this->fill(['operations_room_number' => null])->assertOk();
        $this->assertSame('4500', $this->saved()['work_order_number']);
    }

    //----------------------------- The camp commander's switch --------------------------------//

    public function test_the_camp_commander_switches_each_detail_in_the_own_unit(): void
    {
        $this->require('work_order_number', bookingTypeId: self::FOOD)
            ->assertOk()
            ->assertJsonPath('message', 'ההגדרה נשמרה')
            ->assertJsonPath('data.0', ['name' => 'work_order_number', 'label' => 'מספר פק"א', 'can_be_required' => true, 'is_required' => true]);
        $this->require('supplier_name', bookingTypeId: self::FOOD)->assertOk();
        $this->require('supplier_name', false, self::FOOD)->assertOk();

        $settings = $this->as(self::ADMIN)->getJson(self::SETTINGS . '/1/' . self::FOOD)->assertOk()->json('data');
        $this->assertSame([true, false, false, false], array_column($settings['supplier_details'], 'is_required'));
        $this->assertSame([true, true, true, false], array_column($settings['supplier_details'], 'can_be_required'));
        $this->assertTrue($settings['can_edit_supplier_details']);

        $this->assertSame([['מספר פק"א' => true], ['שם הספק' => true], ['שם הספק' => false]], AuditLog::where('action', 'config.supplier_details.required')->orderBy('id')->pluck('after')->all());
        $this->assertSame([['מספר פק"א' => false], ['שם הספק' => false], ['שם הספק' => true]], AuditLog::where('action', 'config.supplier_details.required')->orderBy('id')->pluck('before')->all());
    }

    public function test_the_same_answer_again_is_not_a_change(): void
    {
        $this->require('reference_number', false)->assertOk();
        $this->require('reference_number')->assertOk();
        $this->require('reference_number')->assertOk();

        $this->assertSame(1, RequiredSupplierDetail::query()->count());
        $this->assertSame(1, AuditLog::where('action', 'config.supplier_details.required')->count());
    }

    public function test_the_operations_room_number_is_never_a_must(): void
    {
        $this->require('operations_room_number')->assertUnprocessable()->assertJsonPath('message', 'מספר חמ"ל הוא תמיד רשות');

        RequiredSupplierDetail::query()->create(['unit_id' => 1, 'booking_type_id' => self::TRANSPORT, 'name' => 'operations_room_number']);
        $this->booking();
        $this->move(self::VICE_APPROVER, 5, 1)->assertOk();
    }

    public function test_nobody_else_switches(): void
    {
        $otherDomain = User::factory()->create(['personal_number' => '1000054', 'unit_id' => 1]);
        $otherDomain->assignRole(RoleEnum::ADMIN->value);
        $otherDomain->givePermissionTo('admin_10');

        foreach ([self::APPROVER, self::VICE_APPROVER, self::PLAIN_USER, '1000054'] as $person) {
            $this->require('reference_number', person: $person)->assertForbidden();
        }

        $this->require('reference_number', unitId: 2)->assertForbidden();
        $this->require('reference_number', person: self::SUPER_ADMIN, unitId: 999999)->assertUnprocessable();
        $this->as(self::ADMIN)->putJson(self::REQUIRED . '/1/8', ['name' => 'reference_number'])->assertUnprocessable()->assertJsonPath('message', 'יש לציין אם הפרט הוא חובה');

        foreach ([self::APPROVER, self::VICE_APPROVER] as $person) {
            $settings = $this->as($person)->getJson(self::SETTINGS . '/1/8')->assertOk();
            $settings->assertJsonPath('data.can_edit_supplier_details', false)->assertJsonPath('data.supplier_details.0.is_required', false);
        }

        $this->assertSame(0, RequiredSupplierDetail::query()->count());
    }

    //----------------------------- What the requester sees --------------------------------//

    public function test_the_requester_sees_what_was_filled_after_the_final_approval(): void
    {
        $booking = $this->booking(17, self::FOOD);
        $this->assertNull($this->seenByRequester($booking), 'not before the approval');

        $this->move(self::APPROVER, 3, 1)->assertOk();
        $this->assertSame([], $this->seenByRequester($booking), 'approved, nothing was written yet');

        $this->fill(['supplier_phone' => '0501234567', 'work_order_number' => '4500'])->assertOk();
        $filled = [
            ['name' => 'work_order_number', 'label' => 'מספר פק"א', 'kind' => 'text', 'value' => '4500'],
            ['name' => 'supplier_phone', 'label' => 'טלפון הספק', 'kind' => 'tel', 'value' => '0501234567'],
        ];
        $this->assertSame($filled, $this->seenByRequester($booking));
        $this->as(self::OTHER_PLAIN_USER)->getJson("/api/bookings/{$booking->uuid}")->assertNotFound();

        $booking->fresh()->update(['status_id' => 20, 'parked_status_id' => 3]);
        $this->assertSame($filled, $this->seenByRequester($booking), 'the request to cancel was not answered yet');

        $booking->fresh()->update(['status_id' => 6, 'parked_status_id' => null]);
        $this->assertNull($this->seenByRequester($booking), 'canceled');

        $booking->fresh()->update(['status_id' => 5]);
        $this->assertSame($filled, $this->seenByRequester($booking), 'closed');
    }

    //----------------------------- Nothing of it leaves the website --------------------------------//

    /** @return array<string, string> every r2b file the four exports write now, by its name */
    private function files(): array
    {
        config(['app.export_json.enabled' => true]);
        $files = [];

        foreach ([UsersExportService::class, OrgExportService::class, SystemReferencesExportService::class] as $service) {
            app($service)->exportToBucket();
        }

        app(BookingStatusExportService::class)->exportStatus();

        foreach ($this->bucket()->allFiles() as $path) {
            $files[$path] = $this->bucket()->get($path);
            $this->bucket()->delete($path);
        }

        ksort($files);

        return $files;
    }

    public function test_filling_and_switching_change_no_file_no_flag_and_nothing_of_the_booking(): void
    {
        $this->travelTo(now()->startOfMinute());
        $booking = $this->booking(3, self::FOOD, ['is_exported' => true, 'is_status_exported' => false, 'status_source' => 'internal']);
        $files = $this->files();
        $rows = fn (): array => array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all(), array_combine(
            $tables = ['bookings', 'booking_values', 'form_fields', 'option_fields', 'system_references', 'units', 'departments', 'users', 'booking_types', 'comments', 'application_logs', 'sync_files'],
            $tables,
        ));
        $before = $rows();
        $this->assertNotEmpty($files);
        $this->assertStringContainsString((string) self::SERIAL, implode($files), 'the decision waits, so the status file holds the booking');

        $this->travel(5)->seconds();
        $this->fill(['work_order_number' => '45001234', 'supplier_name' => 'מאפיית הצפון', 'supplier_phone' => '0501234567', 'operations_room_number' => '7777'])->assertOk();
        $this->require('work_order_number', bookingTypeId: self::FOOD)->assertOk();
        $this->travelBack();
        $this->travelTo(now()->startOfMinute());

        $this->assertEquals($before, $rows());
        $this->assertSame(0, SyncFile::query()->where('state', SyncFile::STATE_QUEUED)->count(), 'no file waits to be sent to the application');

        $after = $this->files();
        $this->assertSame(array_keys($files), array_keys($after));
        $this->assertSame($files, $after, 'every file is the same, letter by letter');
        $this->assertNotNull($booking->fresh());
    }

    public function test_a_status_file_after_a_closing_with_details_holds_only_the_status(): void
    {
        $this->booking(17, self::FOOD);
        $this->move(self::APPROVER, 3, 1, ['supplier_details' => ['work_order_number' => '45001234', 'supplier_name' => 'מאפיית הצפון', 'supplier_phone' => '0507654321']])->assertOk();
        $this->move(self::APPROVER, 5, 2, ['supplier_details' => ['operations_room_number' => '98765']])->assertOk();

        app(BookingStatusSnapshotService::class)->export();
        $json = $this->ftp()->get(self::RED_TO_BLACK . $this->statusFileName());
        $row = json_decode($json, true)['bookings'][0];

        $this->assertSame([self::SERIAL, 5], [$row['serial_number'], $row['status_id']]);
        $this->assertSame(['serial_number', 'status_id', 'personal_id', 'comment', 'updated_at'], array_keys($row));

        foreach (['45001234', 'מאפיית', '0507654321', '98765', 'supplier', 'reference_number'] as $text) {
            $this->assertStringNotContainsString($text, $json);
        }
    }

    //----------------------------- The tables --------------------------------//

    public function test_the_details_go_with_the_booking_and_stay_when_who_wrote_them_goes(): void
    {
        $booking = $this->booking();
        $writer = User::factory()->create(['personal_number' => '1000055', 'unit_id' => 1]);
        $writer->assignRole(RoleEnum::APPROVER->value);
        $writer->givePermissionTo('approver_8');
        $this->fill(['reference_number' => '1'], '1000055')->assertOk();

        $writer->delete();
        $seen = $this->seenByManager();
        $this->assertSame(['1', null], [$seen['fields'][0]['value'], $seen['updated_by']]);

        $booking->delete();
        $this->assertSame(0, BookingSupplierDetail::query()->count());
    }

    public function test_the_migration_goes_back_and_forth(): void
    {
        $migration = require database_path('migrations/2026_12_30_160000_create_supplier_details_tables.php');

        $migration->down();
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('booking_supplier_details'));
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('required_supplier_details'));

        $migration->up();
        $this->booking();
        $this->fill(['reference_number' => '1'])->assertOk();
    }

    public function test_a_longer_list_takes_no_more_queries(): void
    {
        $this->require('reference_number')->assertOk();

        foreach (range(1, 6) as $n) {
            $this->booking(attributes: ['serial_number' => self::SERIAL + $n]);
        }

        $scope = new AccessScope(User::where('personal_number', self::ADMIN)->firstOrFail());
        $queries = function (int $rows) use ($scope): int {
            $bookings = Booking::query()->with(['user', 'bookingType', 'status'])->limit($rows)->get();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $list = app(BookingQueryService::class)->rows($bookings, $scope);
            DB::disableQueryLog();
            $this->assertSame(array_fill(0, $rows, ['מספר אסמכתא']), $list->map(fn (array $row): array => array_column($row['actions'], 'missing_supplier_details', 'status_id')[5])->all());

            return count(DB::getQueryLog());
        };

        $queries(1);
        $this->assertSame($queries(2), $queries(6));
    }
}
