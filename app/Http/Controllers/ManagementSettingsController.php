<?php

namespace App\Http\Controllers;

use App\Http\Requests\RestrictionImpactRequest;
use App\Http\Requests\SetSlaTargetRequest;
use App\Services\SettingsService;
use App\Services\SlaTargetService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class ManagementSettingsController extends Controller
{
    public function __construct(
        private readonly SettingsService $settingsService,
        private readonly SlaTargetService $slaTargetService,
    ) {
    }

    public function settings(int $unitId, int $bookingTypeId): JsonResponse
    {
        return response()->json(['data' => $this->settingsService->view($this->accessScope(), $unitId, $bookingTypeId)], Response::HTTP_OK);
    }

    public function restrictionImpact(int $id, RestrictionImpactRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->settingsService->restrictionImpact($this->accessScope(), $id, $request->input('dates'))], Response::HTTP_OK);
    }

    /** The handling targets of the booking types the user manages. */
    public function targets(): JsonResponse
    {
        return response()->json(['data' => $this->slaTargetService->list($this->accessScope())], Response::HTTP_OK);
    }

    public function setTarget(SetSlaTargetRequest $request): JsonResponse
    {
        $result = $this->slaTargetService->set(
            scope: $this->accessScope(),
            bookingTypeId: $request->integer('booking_type_id'),
            hours: $request->input('target_hours') === null ? null : (float) $request->input('target_hours'),
            warnRatio: $request->filled('warn_ratio') ? (float) $request->input('warn_ratio') : 0.8,
        );

        return response()->json(['data' => $result, 'message' => 'יעד הטיפול נשמר'], Response::HTTP_OK);
    }
}
