<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Exceptions\DomainError;
use App\Models\BarberBooking;
use App\Models\Booking;
use App\Models\BookingType;
use App\Models\File;
use App\Models\User;
use App\Services\AttachmentService;
use App\Services\BookingApproverManagementService;
use App\Services\StorageService;
use App\Support\AccessScope;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;
use Mockery;

class BookingVisibilityAuditTest extends ManagementTestCase
{
    private function person(string $number): User
    {
        return User::where('personal_number', $number)->firstOrFail();
    }

    private function booking(array $attributes = []): Booking
    {
        return Booking::create($attributes + [
            'unit_id' => 1,
            'booking_type_id' => 5,
            'user_id' => $this->person(self::PLAIN_USER)->id,
            'status_id' => 1,
            'ext_status_id' => 1,
            'version' => 1,
        ]);
    }

    private function service(User $user): BookingApproverManagementService
    {
        $this->actingAs($user);
        $storage = Mockery::mock(StorageService::class);
        $storage->shouldNotReceive('logToS3');

        return new class($storage) extends BookingApproverManagementService {
            protected function barberServiceDates(): array { return ['2027-01-03']; }
            protected function barberServiceHours(): array { return ['start_time' => '09:00', 'end_time' => '16:00']; }
            protected function barberBreakHours(): array { return ['start_time' => '12:00', 'end_time' => '13:00']; }
            protected function barberHaircutTime(): int { return 15; }
        };
    }

    public function test_barber_orders_and_date_counts_exclude_other_units_and_unmanaged_types(): void
    {
        // The seeded haircuts stand on the days after today, and one of them may be this day.
        BarberBooking::query()->delete();

        $local = $this->booking();
        $foreign = $this->booking(['unit_id' => 2]);
        foreach ([$local, $foreign] as $booking) {
            BarberBooking::create([
                'booking_id' => $booking->id, 'user_id' => $booking->user_id,
                'date' => '2027-01-03', 'start_time' => '09:00', 'end_time' => '09:15', 'is_deleted' => false,
            ]);
        }
        $service = $this->service($this->person(self::APPROVER));
        $orders = $service->getOrderBarberBooking('2027-01-03', null, 1);
        $this->assertInstanceOf(AnonymousResourceCollection::class, $orders);
        $this->assertSame([$local->id], $orders->collection->pluck('booking_id')->all());
        $this->assertSame(1, (int) $service->getBarberBookingDate('2027-01-03')[0]['taken']);

        $service = $this->service($this->person(self::PLAIN_USER));
        $this->assertCount(0, $service->getOrderBarberBooking('2027-01-03', null, 1)->collection);
        $this->assertSame(0, (int) $service->getBarberBookingDate('2027-01-03')[0]['taken']);
    }

    public function test_legacy_booking_lists_and_both_dashboards_require_management_of_the_type(): void
    {
        $this->booking();
        $type = BookingType::findOrFail(5);
        $service = $this->service($this->person(self::PLAIN_USER));
        $list = $service->getBookings(5, [], [], []);
        $this->assertInstanceOf(AnonymousResourceCollection::class, $list);
        $this->assertCount(0, $list->collection);
        $this->assertSame(0, $service->getBookingsDashboard($type->name, [], [])['dashboard']['total_bookings']);
        $this->assertSame(0, $service->getFilteredDashboard($type->name)['dashboard']['total_bookings']);

        $service = $this->service($this->person(self::APPROVER));
        $this->assertGreaterThan(0, $service->getBookings(5, [], [], [])->collection->count());
        $this->assertGreaterThan(0, $service->getBookingsDashboard($type->name, [], [])['dashboard']['total_bookings']);
        $this->assertGreaterThan(0, $service->getFilteredDashboard($type->name)['dashboard']['total_bookings']);
    }

    public function test_requester_visibility_applies_management_status_and_department_limits_but_keeps_ownership(): void
    {
        $officer = $this->createPerson('1999001', RoleEnum::TRANSPORTATION_CONTROL_OFFICER, ['department_id' => 1]);
        $allowed = $this->booking(['booking_type_id' => 8, 'status_id' => 1, 'department_id' => 1]);
        $foreignDepartment = $this->booking(['booking_type_id' => 8, 'status_id' => 1, 'department_id' => 2]);
        $wrongStage = $this->booking(['booking_type_id' => 8, 'status_id' => 14, 'department_id' => 1]);
        $owned = $this->booking(['booking_type_id' => 8, 'status_id' => 14, 'department_id' => 2, 'user_id' => $officer->id]);
        $ids = [$allowed->id, $foreignDepartment->id, $wrongStage->id, $owned->id];
        $this->actingAs($officer);
        $visible = Booking::visibleTo($officer)->whereKey($ids)->pluck('id')->all();
        $this->assertContains($allowed->id, $visible);
        $this->assertContains($owned->id, $visible);
        $this->assertNotContains($foreignDepartment->id, $visible);
        $this->assertNotContains($wrongStage->id, $visible);

        $plain = $this->person(self::PLAIN_USER);
        $this->actingAs($plain);
        $this->assertEqualsCanonicalizing([$allowed->id, $foreignDepartment->id, $wrongStage->id],
            Booking::visibleTo($plain)->whereKey($ids)->pluck('id')->all());
    }

    public function test_gate_only_officer_can_open_gated_attachment_and_cannot_open_ungated_attachment(): void
    {
        $officer = $this->createPerson('1999002', RoleEnum::INFOSEC_OFFICER);
        $gated = $this->booking(['booking_type_id' => 24, 'status_id' => 152, 'needs_infosec_approval' => true]);
        $ungated = $this->booking(['booking_type_id' => 24, 'status_id' => 151, 'needs_infosec_approval' => false]);
        config(['filesystems.storage_service' => 'local']);
        Storage::fake('local');
        Storage::disk('local')->put('audit/gate.pdf', '%PDF audit');
        $file = File::create(['name' => 'audit-gate', 'display_name' => 'Gate attachment', 'path' => 'audit/gate.pdf', 'file_name' => 'gate.pdf']);
        foreach ([$gated, $ungated] as $booking) {
            $booking->files()->attach($file->id, ['form_field_id' => null]);
        }
        $scope = new AccessScope($officer);
        $this->assertTrue($scope->canSee($gated));
        $this->assertFalse($scope->canSee($ungated));
        $service = new AttachmentService(Mockery::mock(StorageService::class));
        $response = $service->open($scope, (int) $gated->serial_number, 'file', $file->id);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));

        $this->actingAs($officer);
        $this->assertSame([$gated->id], Booking::visibleTo($officer)->whereKey([$gated->id, $ungated->id])->pluck('id')->all());
        $this->expectException(DomainError::class);
        $service->open($scope, (int) $ungated->serial_number, 'file', $file->id);
    }
}