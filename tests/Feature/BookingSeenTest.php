<?php

namespace Tests\Feature;

use App\Enums\ActionTypeEnum;
use App\Enums\RoleEnum;
use App\Models\ApplicationLog;
use App\Models\Booking;
use App\Models\BookingView;
use App\Models\User;
use App\Support\ViewAs;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The calls list tells every person which bookings they have not opened yet: "is_seen", kept per person. */
class BookingSeenTest extends ManagementTestCase
{
    private const LIST = '/api/bookings-approver-management/bookings';
    private const SERIAL = 800000001;

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    private function idOf(string $personalNumber): int
    {
        return (int) User::where('personal_number', $personalNumber)->value('id');
    }

    private function booking(array $attributes = []): Booking
    {
        return Booking::create($attributes + [
            'serial_number' => self::SERIAL,
            'unit_id' => 1,
            'booking_type_id' => 1,
            'user_id' => $this->idOf(self::PLAIN_USER),
            'status_id' => 1,
            'status_changed_at' => now(),
            'version' => 1,
        ]);
    }

    private function isSeenBy(string $personalNumber, int $serial = self::SERIAL): bool
    {
        return $this->as($personalNumber)->getJson(self::LIST . '?ids=' . $serial)->assertOk()->json('data.0.is_seen');
    }

    public function test_a_booking_is_new_for_every_person_until_they_open_it_themselves(): void
    {
        $booking = $this->booking();

        $this->assertFalse($this->isSeenBy(self::APPROVER));

        $this->as(self::APPROVER)->postJson(self::LIST . "/{$booking->uuid}/seen")->assertOk()->assertExactJson(['data' => ['is_seen' => true]]);
        // Opening it again changes nothing.
        $this->as(self::APPROVER)->postJson(self::LIST . "/{$booking->uuid}/seen")->assertOk();

        $this->assertTrue($this->isSeenBy(self::APPROVER));
        $this->assertFalse($this->isSeenBy(self::VICE_APPROVER));
        $this->assertFalse($this->isSeenBy(self::ADMIN));
        $this->assertFalse($this->isSeenBy(self::SUPER_ADMIN));
        $this->assertSame([[$this->idOf(self::APPROVER), $booking->id]], BookingView::query()->get()->map(fn (BookingView $view): array => [(int) $view->user_id, (int) $view->booking_id])->all());
    }

    public function test_it_can_be_marked_by_its_serial_number_too(): void
    {
        $this->booking();

        $this->as(self::ADMIN)->postJson(self::LIST . '/' . self::SERIAL . '/seen')->assertOk();

        $this->assertTrue($this->isSeenBy(self::ADMIN));
    }

    public function test_reading_the_details_does_not_mark_it_because_the_list_shows_them_on_hover(): void
    {
        $booking = $this->booking();

        $this->as(self::APPROVER)->getJson(self::LIST . "/{$booking->uuid}")->assertOk()->assertJsonPath('data.is_seen', false);

        $this->assertFalse($this->isSeenBy(self::APPROVER));
    }

    public function test_an_opened_booking_stays_opened_when_it_moves_on(): void
    {
        $booking = $this->booking();
        $this->as(self::APPROVER)->postJson(self::LIST . "/{$booking->uuid}/seen")->assertOk();

        $this->as(self::VICE_APPROVER)->postJson(self::LIST . "/{$booking->uuid}/status", ['status_id' => 3, 'version' => 1])->assertOk();

        $this->assertTrue($this->isSeenBy(self::APPROVER));
        // Whoever answered it has seen it, without opening it.
        $this->assertTrue($this->isSeenBy(self::VICE_APPROVER));
        $this->assertFalse($this->isSeenBy(self::ADMIN));
    }

    public function test_an_answer_given_in_the_application_counts_as_having_seen_it(): void
    {
        $booking = $this->booking(['status_id' => 3]);
        ApplicationLog::create(['booking_id' => $booking->id, 'action_type_id' => ActionTypeEnum::APPROVE_BOOKING->value, 'status_id' => 3, 'source' => 'external', 'user_id' => $this->idOf(self::APPROVER), 'is_exported' => true]);

        $this->assertTrue($this->isSeenBy(self::APPROVER));
        $this->assertFalse($this->isSeenBy(self::VICE_APPROVER));
    }

    public function test_a_booking_the_person_may_not_see_cannot_be_marked(): void
    {
        $booking = $this->booking(['booking_type_id' => 2]);
        $onlyCars = User::factory()->create(['personal_number' => '1000050', 'unit_id' => 1]);
        $onlyCars->assignRole(RoleEnum::APPROVER->value);
        $onlyCars->givePermissionTo('approver_1');

        $this->as('1000050')->postJson(self::LIST . "/{$booking->uuid}/seen")->assertNotFound();
        $this->as(self::PLAIN_USER)->postJson(self::LIST . "/{$booking->uuid}/seen")->assertForbidden();
        $this->as(self::ADMIN)->postJson(self::LIST . '/' . Str::uuid() . '/seen')->assertNotFound();

        $this->assertSame(0, BookingView::query()->count());
    }

    public function test_looking_as_another_role_marks_nothing(): void
    {
        config(['services.view_as.enabled' => true]);
        $booking = $this->booking();

        $this->as(self::SUPER_ADMIN)->postJson(self::LIST . "/{$booking->uuid}/seen", [], [ViewAs::HEADER => 'role=approver;types=1'])->assertStatus(423);

        $this->assertSame(0, BookingView::query()->count());
    }

    /** Without this mark every open booking would look new to everybody on the day the table arrives. */
    public function test_a_booking_from_before_the_table_counts_as_opened_by_everybody(): void
    {
        $old = $this->booking();
        $migration = require database_path('migrations/2026_12_30_120000_create_booking_views_table.php');
        $migration->down();
        $migration->up();
        $this->booking(['serial_number' => self::SERIAL + 1]);

        $later = User::factory()->create(['personal_number' => '1000051', 'unit_id' => 1]);
        $later->assignRole(RoleEnum::APPROVER->value);
        $later->givePermissionTo('approver_1');

        foreach ([self::APPROVER, self::VICE_APPROVER, self::ADMIN, self::SUPER_ADMIN, '1000051'] as $person) {
            $this->assertTrue($this->isSeenBy($person), "{$person}, the old booking");
            $this->assertFalse($this->isSeenBy($person, self::SERIAL + 1), "{$person}, the new booking");
        }

        // Opening the old one is still possible, and is kept for that person as usual.
        $this->as(self::ADMIN)->postJson(self::LIST . "/{$old->uuid}/seen")->assertOk();
        $this->as(self::ADMIN)->postJson(self::LIST . "/{$old->uuid}/seen")->assertOk();
        $this->assertSame([null, $this->idOf(self::ADMIN)], BookingView::query()->where('booking_id', $old->id)->orderBy('id')->pluck('user_id')->all());
        $this->assertFalse($this->isSeenBy(self::ADMIN, self::SERIAL + 1));
    }

    public function test_the_views_of_a_booking_go_with_it(): void
    {
        $booking = $this->booking();
        $this->as(self::ADMIN)->postJson(self::LIST . "/{$booking->uuid}/seen")->assertOk();

        $booking->delete();

        $this->assertSame(0, BookingView::query()->count());
    }

    public function test_a_longer_page_takes_no_more_queries(): void
    {
        $queries = function (int $perPage): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->as(self::ADMIN)->getJson(self::LIST . "?per_page={$perPage}")->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $queries(5);
        $this->assertSame($queries(5), $queries(60));
    }
}
