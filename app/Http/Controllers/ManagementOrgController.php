<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveDepartmentRequest;
use App\Http\Requests\SaveUnitRequest;
use App\Http\Requests\SetUserDepartmentRequest;
use App\Http\Requests\SetUserDetailsRequest;
use App\Http\Requests\SetUserUnitRequest;
use App\Http\Requests\SyncBookingTypesRequest;
use App\Services\OrgService;
use App\Services\UserAdminService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class ManagementOrgController extends Controller
{
    public function __construct(
        private readonly OrgService $orgService,
        private readonly UserAdminService $userAdminService,
    ) {
    }

    public function listing(): JsonResponse
    {
        return response()->json(['data' => $this->orgService->listing($this->accessScope())], Response::HTTP_OK);
    }

    public function createUnit(SaveUnitRequest $request): JsonResponse
    {
        $unit = $this->orgService->saveUnit($this->accessScope(), null, $request->only(['code', 'name', 'vatican_id', 'name_en', 'application_id']));

        return response()->json(['data' => $unit, 'message' => 'היחידה נוספה'], Response::HTTP_CREATED);
    }

    public function updateUnit(int $id, SaveUnitRequest $request): JsonResponse
    {
        $unit = $this->orgService->saveUnit($this->accessScope(), $id, $request->only(['code', 'name', 'vatican_id', 'name_en', 'application_id']));

        return response()->json(['data' => $unit, 'message' => 'היחידה עודכנה'], Response::HTTP_OK);
    }

    public function vaticanUnits(): JsonResponse
    {
        return response()->json(['data' => $this->orgService->vaticanUnits($this->accessScope())], Response::HTTP_OK);
    }

    public function ranks(): JsonResponse
    {
        return response()->json(['data' => $this->orgService->ranks($this->accessScope())], Response::HTTP_OK);
    }

    public function departments(int $unitId): JsonResponse
    {
        return response()->json(['data' => $this->orgService->departments($this->accessScope(), $unitId)], Response::HTTP_OK);
    }

    public function createDepartment(int $unitId, SaveDepartmentRequest $request): JsonResponse
    {
        $department = $this->orgService->saveDepartment($this->accessScope(), null, $unitId, $request->only(['name', 'name_en', 'application_id', 'application_name']));

        return response()->json(['data' => $department, 'message' => 'המחלקה נוספה'], Response::HTTP_CREATED);
    }

    public function updateDepartment(int $id, SaveDepartmentRequest $request): JsonResponse
    {
        $department = $this->orgService->saveDepartment($this->accessScope(), $id, null, $request->only(['name', 'name_en', 'application_id', 'application_name', 'is_active']));

        return response()->json(['data' => $department, 'message' => 'המחלקה עודכנה'], Response::HTTP_OK);
    }

    public function archiveUnit(int $id): JsonResponse
    {
        $unit = $this->orgService->archiveUnit($this->accessScope(), $id);

        return response()->json(['data' => $unit, 'message' => 'היחידה נמחקה'], Response::HTTP_OK);
    }

    public function unitBookingTypes(int $unitId): JsonResponse
    {
        return response()->json(['data' => $this->orgService->unitBookingTypes($this->accessScope(), $unitId)], Response::HTTP_OK);
    }

    public function syncUnitBookingTypes(int $unitId, SyncBookingTypesRequest $request): JsonResponse
    {
        $result = $this->orgService->syncUnitBookingTypes($this->accessScope(), $unitId, $request->input('booking_type_ids', []));

        return response()->json(['data' => $result, 'message' => 'סוגי הקריאות של היחידה עודכנו'], Response::HTTP_OK);
    }

    public function departmentBookingTypes(int $id): JsonResponse
    {
        return response()->json(['data' => $this->orgService->departmentBookingTypes($this->accessScope(), $id)], Response::HTTP_OK);
    }

    public function syncDepartmentBookingTypes(int $id, SyncBookingTypesRequest $request): JsonResponse
    {
        $result = $this->orgService->syncDepartmentBookingTypes($this->accessScope(), $id, $request->input('booking_type_ids', []));

        return response()->json(['data' => $result, 'message' => 'סוגי הקריאות של המחלקה עודכנו'], Response::HTTP_OK);
    }

    public function archiveDepartment(int $id): JsonResponse
    {
        $department = $this->orgService->archiveDepartment($this->accessScope(), $id);

        return response()->json(['data' => $department, 'message' => 'המחלקה הושבתה'], Response::HTTP_OK);
    }

    public function setUserDepartment(string $uuid, SetUserDepartmentRequest $request): JsonResponse
    {
        $result = $this->userAdminService->setDepartment(
            $this->accessScope(),
            $uuid,
            $request->input('department_id') === null ? null : (int) $request->input('department_id'),
        );

        return response()->json(['data' => $result, 'message' => 'שיוך המחלקה עודכן'], Response::HTTP_OK);
    }

    public function setUserUnit(string $uuid, SetUserUnitRequest $request): JsonResponse
    {
        $result = $this->userAdminService->setUnit(
            $this->accessScope(),
            $uuid,
            (int) $request->input('unit_id'),
            $request->input('department_id') === null ? null : (int) $request->input('department_id'),
        );

        return response()->json(['data' => $result, 'message' => 'שיוך היחידה עודכן'], Response::HTTP_OK);
    }

    public function setUserDetails(string $uuid, SetUserDetailsRequest $request): JsonResponse
    {
        $result = $this->userAdminService->setDetails($this->accessScope(), $uuid, $request->safe()->only(['personal_id', 'phone', 'rank_id']));

        return response()->json(['data' => $result, 'message' => 'פרטי המשתמש עודכנו'], Response::HTTP_OK);
    }

    public function userRanks(): JsonResponse
    {
        return response()->json(['data' => $this->userAdminService->ranks($this->accessScope())], Response::HTTP_OK);
    }
}
