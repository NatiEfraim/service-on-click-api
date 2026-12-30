<?php

namespace App\Http\Controllers;

use App\Http\Requests\BookingReportRequest;
use App\Services\BookingReportService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class ManagementBookingReportController extends Controller
{
    public function __construct(private readonly BookingReportService $bookingReportService)
    {
    }

    public function index(BookingReportRequest $request): JsonResponse
    {
        return response()->json($this->bookingReportService->list($this->accessScope(), $request->validated()), Response::HTTP_OK);
    }

    public function export(BookingReportRequest $request): BinaryFileResponse
    {
        return $this->download($this->bookingReportService->export($this->accessScope(), $request->validated()));
    }

    public function exportBooking(string $key): BinaryFileResponse
    {
        return $this->download($this->bookingReportService->exportBooking($this->accessScope(), $key));
    }

    private function download(array $file): BinaryFileResponse
    {
        $response = response()->download($file['path'], $file['file_name'], ['Content-Type' => BookingReportService::MIME_TYPE])->deleteFileAfterSend(true);

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
