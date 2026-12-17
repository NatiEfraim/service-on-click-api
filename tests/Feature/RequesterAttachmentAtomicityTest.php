<?php

namespace Tests\Feature;

use App\Http\Requests\StoreBookingRequest;
use App\Models\Booking;
use App\Models\User;
use App\Services\AuditService;
use App\Services\RequesterService;
use App\Services\StorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Mockery;

class RequesterAttachmentAtomicityTest extends ManagementTestCase
{
    private function requestWithFiles(int $count): StoreBookingRequest
    {
        $this->actingAs(User::where('personal_number', self::PLAIN_USER)->firstOrFail());
        $request = StoreBookingRequest::create('/api/bookings/1', 'POST', ['values' => []]);
        $files = [];
        for ($i = 0; $i < $count; $i++) {
            $files[] = UploadedFile::fake()->createWithContent("attachment-{$i}.pdf", '%PDF-1.4 test');
        }
        $request->files->set('files', $files);

        return $request;
    }

    private function rowCounts(): array
    {
        return collect(['bookings', 'booking_values', 'files', 'images', 'booking_has_files', 'booking_has_images', 'application_logs'])
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
    }

    public function test_first_upload_failure_rolls_back_the_booking(): void
    {
        $storage = Mockery::mock(StorageService::class);
        $storage->shouldReceive('putLocalFileToBucket')->once()->andThrow(new \RuntimeException('upload failed'));
        $storage->shouldNotReceive('deleteFile');
        $this->app->instance(StorageService::class, $storage);
        $request = $this->requestWithFiles(1);
        $before = $this->rowCounts();

        try {
            app(RequesterService::class)->createBooking($request, 1);
            $this->fail('Booking creation must fail with its required upload.');
        } catch (\RuntimeException $e) {
            $this->assertSame('upload failed', $e->getMessage());
        }
        $this->assertSame($before, $this->rowCounts());
    }

    public function test_second_upload_failure_rolls_back_rows_and_cleans_the_first_object(): void
    {
        $storage = Mockery::mock(StorageService::class);
        $storage->shouldReceive('putLocalFileToBucket')->once()->ordered()->andReturn('portal-uploads/test/first.pdf');
        $storage->shouldReceive('putLocalFileToBucket')->once()->ordered()->andThrow(new \RuntimeException('second failed'));
        $storage->shouldReceive('deleteFile')->once()->with('portal-uploads/test/first.pdf')->andReturnTrue();
        $this->app->instance(StorageService::class, $storage);
        $request = $this->requestWithFiles(2);
        $before = $this->rowCounts();

        try {
            app(RequesterService::class)->createBooking($request, 1);
            $this->fail('Partial uploads must not create a booking.');
        } catch (\RuntimeException $e) {
            $this->assertSame('second failed', $e->getMessage());
        }
        $this->assertSame($before, $this->rowCounts());
    }

    public function test_later_failure_cleans_uploads_and_preserves_the_original_error_even_if_cleanup_throws(): void
    {
        $storage = Mockery::mock(StorageService::class);
        $storage->shouldReceive('putLocalFileToBucket')->once()->andReturn('portal-uploads/test/first.pdf');
        $storage->shouldReceive('deleteFile')->once()->with('portal-uploads/test/first.pdf')->andThrow(new \RuntimeException('cleanup failed'));
        $this->app->instance(StorageService::class, $storage);
        $audit = Mockery::mock(AuditService::class);
        $audit->shouldReceive('record')->once()->andThrow(new \RuntimeException('audit failed'));
        $this->app->instance(AuditService::class, $audit);
        $request = $this->requestWithFiles(1);
        $before = $this->rowCounts();

        try {
            app(RequesterService::class)->createBooking($request, 1);
            $this->fail('A later failure must roll back the booking.');
        } catch (\RuntimeException $e) {
            $this->assertSame('audit failed', $e->getMessage());
        }
        $this->assertSame($before, $this->rowCounts());
    }

    public function test_successful_upload_keeps_the_booking_and_attachment(): void
    {
        $storage = Mockery::mock(StorageService::class);
        $storage->shouldReceive('putLocalFileToBucket')->once()->andReturn('portal-uploads/test/success.pdf');
        $storage->shouldNotReceive('deleteFile');
        $this->app->instance(StorageService::class, $storage);
        $booking = app(RequesterService::class)->createBooking($this->requestWithFiles(1), 1);

        $this->assertTrue(Booking::whereKey($booking->id)->exists());
        $this->assertDatabaseHas('files', ['path' => 'portal-uploads/test/success.pdf']);
        $this->assertDatabaseHas('booking_has_files', ['booking_id' => $booking->id]);
    }
}
