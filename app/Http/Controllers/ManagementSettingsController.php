<?php

namespace App\Http\Controllers;

use App\Domain\Workflow\WorkflowMap;
use App\Enums\BookingStageEnum;
use App\Exceptions\DomainError;
use App\Http\Requests\RestrictionImpactRequest;
use App\Http\Requests\SetRequiredSupplierDetailRequest;
use App\Http\Requests\SetSlaTargetRequest;
use App\Services\SettingsService;
use App\Services\SlaTargetService;
use App\Services\SupplierDetailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ManagementSettingsController extends Controller
{
    public function __construct(
        private readonly SettingsService $settingsService,
        private readonly SlaTargetService $slaTargetService,
        private readonly SupplierDetailService $supplierDetailService,
    ) {
    }

    public function settings(Request $request, int $unitId, int $bookingTypeId): JsonResponse
    {
        $raw = $request->query('department_id');
        $departmentId = null;

        if ($raw !== null && $raw !== '') {
            $departmentId = is_string($raw) ? filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;

            if ($departmentId === false) {
                throw new DomainError('המחלקה שנבחרה אינה תקינה', 422);
            }
        }

        return response()->json(['data' => $this->settingsService->view($this->accessScope(), $unitId, $bookingTypeId, $departmentId)], Response::HTTP_OK);
    }

    public function restrictionImpact(int $id, RestrictionImpactRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->settingsService->restrictionImpact($this->accessScope(), $id, $request->input('dates'))], Response::HTTP_OK);
    }

    public function targets(): JsonResponse
    {
        return response()->json(['data' => $this->slaTargetService->list($this->accessScope())], Response::HTTP_OK);
    }

    public function targetsOfBookingType(int $bookingTypeId): JsonResponse
    {
        return response()->json(['data' => $this->slaTargetService->form($this->accessScope(), $bookingTypeId)], Response::HTTP_OK);
    }

    public function setTarget(SetSlaTargetRequest $request): JsonResponse
    {
        $result = $this->slaTargetService->set(
            scope: $this->accessScope(),
            bookingTypeId: $request->integer('booking_type_id'),
            hours: $request->input('target_hours') === null ? null : (float) $request->input('target_hours'),
            warnRatio: $request->filled('warn_ratio') ? (float) $request->input('warn_ratio') : 0.8,
            from: $request->input('from_stage') ?? WorkflowMap::RECEIVED,
            to: $request->input('to_stage') ?? BookingStageEnum::CLOSED->value,
            choices: $request->input('choices'),
        );

        return response()->json(['data' => $result, 'message' => 'יעד הטיפול נשמר'], Response::HTTP_OK);
    }

    public function setRequiredSupplierDetail(int $unitId, int $bookingTypeId, SetRequiredSupplierDetailRequest $request): JsonResponse
    {
        $details = $this->supplierDetailService->setRequired(
            scope: $this->accessScope(),
            unitId: $unitId,
            bookingTypeId: $bookingTypeId,
            name: $request->input('name'),
            isRequired: $request->boolean('is_required'),
        );

        return response()->json(['data' => $details, 'message' => 'ההגדרה נשמרה'], Response::HTTP_OK);
    }
}
