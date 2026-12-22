<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Department;
use App\Models\Rank;
use App\Models\SystemReference;
use App\Models\Unit;
use App\Models\User;

/**
 * What the web console reads to say "ממתין לשליחה לאפליקציה": each record changed here but not yet written into an
 * export file carries its own flag.
 */
class PendingExportFlagsTest extends ManagementTestCase
{
    private const SUPER = '/api/bookings-super-admin-management';

    private const SERIAL = 800000077;

    private function as(string $personalNumber): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAsPersonalNumber($personalNumber);
    }

    public function test_a_booking_is_pending_until_created_status_sent_and_no_value_changed(): void
    {
        $booking = Booking::create([
            'serial_number' => self::SERIAL, 'unit_id' => 1, 'booking_type_id' => 1,
            'user_id' => User::where('personal_number', self::PLAIN_USER)->value('id'),
            'status_id' => 1, 'ext_status_id' => 1, 'status_source' => 'external', 'status_changed_at' => now(), 'version' => 1,
        ]);
        $url = '/api/bookings-approver-management/bookings/' . self::SERIAL;

        // Status sent, but a value changed since: still waiting for the application.
        Booking::query()->whereKey($booking->id)->toBase()->update(['is_exported' => true, 'is_status_exported' => true, 'is_updated_value' => true]);
        $this->as(self::APPROVER)->getJson($url)->assertOk()->assertJsonPath('data.sync_state', 'pending');

        Booking::query()->whereKey($booking->id)->toBase()->update(['is_updated_value' => false]);
        $this->as(self::APPROVER)->getJson($url)->assertOk()->assertJsonPath('data.sync_state', 'synced');

        Booking::query()->whereKey($booking->id)->toBase()->update(['is_exported' => false]);
        $this->as(self::APPROVER)->getJson($url)->assertOk()->assertJsonPath('data.sync_state', 'pending');

        $this->assertFalse($booking->fresh()->isSentToApplication());
        $this->assertSame(1, Booking::query()->waitingForApplication()->whereKey($booking->id)->count());
        $this->assertSame(0, Booking::query()->sentToApplication()->whereKey($booking->id)->count());
    }

    public function test_people_carry_is_exported_role(): void
    {
        User::query()->where('personal_number', self::APPROVER)->toBase()->update(['is_exported_role' => false]);
        User::query()->where('personal_number', self::PLAIN_USER)->toBase()->update(['is_exported_role' => true]);

        $this->as(self::SUPER_ADMIN)->getJson('/api/users/' . self::APPROVER)->assertOk()->assertJsonPath('data.0.is_exported_role', false);
        $this->as(self::SUPER_ADMIN)->getJson('/api/users/' . self::PLAIN_USER)->assertOk()->assertJsonPath('data.0.is_exported_role', true);

        $approvers = collect($this->as(self::SUPER_ADMIN)->getJson('/api/bookings-admin-management/get-approvers?identifier=' . self::APPROVER)->assertOk()->json('data'));
        $this->assertFalse($approvers->firstWhere('personal_number', self::APPROVER)['is_exported_role']);

        $admins = collect($this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/get-admins')->assertOk()->json('data'));
        $this->assertTrue($admins->every(fn (array $row): bool => array_key_exists('is_exported_role', $row)));
    }

    public function test_units_departments_and_ranks_carry_is_exported(): void
    {
        Unit::query()->whereKey(1)->toBase()->update(['is_exported' => false]);
        $department = Department::query()->where('unit_id', 1)->first();
        if ($department !== null) {
            Department::query()->whereKey($department->id)->toBase()->update(['is_exported' => true]);
        }
        $rank = Rank::create(['vatican_id' => '77', 'name' => 'סגן']);

        $units = collect($this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/org')->assertOk()->json('data'));
        $first = $units->firstWhere('id', 1);
        $this->assertFalse($first['is_exported']);
        if ($department !== null) {
            $this->assertTrue(collect($first['departments'])->firstWhere('id', $department->id)['is_exported']);
        }

        $ranks = collect($this->as(self::SUPER_ADMIN)->getJson(self::SUPER . '/org/ranks')->assertOk()->json('data'));
        $this->assertFalse($ranks->firstWhere('id', $rank->id)['is_exported'], 'a new rank waits for the export');
    }

    public function test_system_references_carry_is_exported_and_a_save_clears_it(): void
    {
        SystemReference::query()->toBase()->update(['is_exported' => true]);
        $url = '/api/bookings-approver-management/system-references/car-booking';

        $references = $this->as(self::SUPER_ADMIN)->getJson($url)->assertOk()->json('data.system_refences');
        $this->assertNotEmpty($references);
        $this->assertTrue(collect($references)->every(fn (array $row): bool => $row['is_exported'] === true));

        $id = (int) SystemReference::where('name', 'contact_phone_car_booking')->where('unit_id', 1)->value('id');
        SystemReference::query()->whereKey($id)->toBase()->update(['is_exported' => false]);

        $after = collect($this->as(self::SUPER_ADMIN)->getJson($url)->assertOk()->json('data.system_refences'));
        $this->assertFalse($after->firstWhere('id', $id)['is_exported']);
    }

    public function test_the_settings_screen_shows_the_flag_and_a_save_clears_it(): void
    {
        SystemReference::query()->toBase()->update(['is_exported' => true]);
        $id = (int) SystemReference::where('name', 'contact_phone_car_booking')->where('unit_id', 1)->value('id');
        $settings = '/api/bookings-approver-management/settings/1/1';

        $before = collect($this->as(self::SUPER_ADMIN)->getJson($settings)->assertOk()->json('data.system_references'));
        $this->assertTrue($before->firstWhere('id', $id)['is_exported']);

        $value = SystemReference::find($id)->decodedValue();
        $save = fn (array $value) => $this->as(self::SUPER_ADMIN)->putJson('/api/bookings-approver-management/system-references', ['booking_type_id' => 1, 'details_values' => [$id => $value]])->assertSuccessful();

        $save($value);
        $same = collect($this->as(self::SUPER_ADMIN)->getJson($settings)->assertOk()->json('data.system_references'));
        $this->assertTrue($same->firstWhere('id', $id)['is_exported'], 'the same value again: nothing to send');

        $save(['contact_phone' => '0507654321']);
        $after = collect($this->as(self::SUPER_ADMIN)->getJson($settings)->assertOk()->json('data.system_references'));
        $this->assertFalse($after->firstWhere('id', $id)['is_exported'], 'a new value waits for the next export');
    }
}
