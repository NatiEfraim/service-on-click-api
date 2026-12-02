<?php

namespace App\Http\Controllers;

use App\Http\Requests\ApplicationSyncBookingRequest;
use App\Http\Requests\ApplicationSyncUserRequest;
use App\Services\ApplicationSyncStatusService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class ManagementApplicationSyncStatusController extends Controller
{
    public function __construct(private readonly ApplicationSyncStatusService $syncStatus)
    {
    }

    public function bookings(ApplicationSyncBookingRequest $request): JsonResponse
    {
        return response()->json($this->syncStatus->bookings($request->validated()), Response::HTTP_OK);
    }

    public function users(ApplicationSyncUserRequest $request): JsonResponse
    {
        return response()->json($this->syncStatus->users($request->validated()), Response::HTTP_OK);
    }
}
