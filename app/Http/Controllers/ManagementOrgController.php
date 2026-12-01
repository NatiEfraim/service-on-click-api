<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveDepartmentRequest;
use App\Http\Requests\SaveUnitRequest;
use App\Http\Requests\SetUserDepartmentRequest;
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

    /** Every unit with its departments and head counts. */
    public function listing(): JsonResponse
    {
        return response()->json(['data' => $this->orgService->listing($this->accessScope())], Response::HTTP_OK);
    }

    /** Add a unit (code = its letter, name = what people see). */
    public function createUnit(SaveUnitRequest $request): JsonResponse
    {
        $unit = $this->orgService->saveUnit($this->accessScope(), null, $request->only(['code', 'name', 'name_en', 'code_num']));

        return response()->json(['data' => $unit, 'message' => 'היחידה נוספה'], Response::HTTP_CREATED);
    }

    /** Rename a unit (its code stays). */
    public function updateUnit(int $id, SaveUnitRequest $request): JsonResponse
    {
        $unit = $this->orgService->saveUnit($this->accessScope(), $id, $request->only(['code', 'name', 'name_en', 'code_num']));

        return response()->json(['data' => $unit, 'message' => 'היחידה עודכנה'], Response::HTTP_OK);
    }

    /** The departments of one unit (the same rows the /org listing nests under it). */
    public function departments(int $unitId): JsonResponse
    {
        return response()->json(['data' => $this->orgService->departments($this->accessScope(), $unitId)], Response::HTTP_OK);
    }

    /** Add a department to a unit (open again since 2026-12-01; an added department is internal - the mobile app knows only the shared six). */
    public function createDepartment(int $unitId, SaveDepartmentRequest $request): JsonResponse
    {
        $department = $this->orgService->saveDepartment($this->accessScope(), null, $unitId, $request->only(['name', 'name_en', 'code_name', 'code_num']));

        return response()->json(['data' => $department, 'message' => 'המחלקה נוספה'], Response::HTTP_CREATED);
    }

    /** Rename a department, set its future-export fields, or switch it on / off (is_active). */
    public function updateDepartment(int $id, SaveDepartmentRequest $request): JsonResponse
    {
        $department = $this->orgService->saveDepartment($this->accessScope(), $id, null, $request->only(['name', 'name_en', 'code_name', 'code_num', 'is_active']));

        return response()->json(['data' => $department, 'message' => 'המחלקה עודכנה'], Response::HTTP_OK);
    }

    /** Archive a unit: is_deleted, never removed - refused for מפקדת המחנה and while people or active departments are in it. */
    public function archiveUnit(int $id): JsonResponse
    {
        $unit = $this->orgService->archiveUnit($this->accessScope(), $id);

        return response()->json(['data' => $unit, 'message' => 'היחידה נמחקה'], Response::HTTP_OK);
    }

    /** Every booking type, marked whether this unit offers it. */
    public function unitBookingTypes(int $unitId): JsonResponse
    {
        return response()->json(['data' => $this->orgService->unitBookingTypes($this->accessScope(), $unitId)], Response::HTTP_OK);
    }

    /** Replace the set of booking types this unit offers (its people's requester catalog follows immediately). */
    public function syncUnitBookingTypes(int $unitId, SyncBookingTypesRequest $request): JsonResponse
    {
        $result = $this->orgService->syncUnitBookingTypes($this->accessScope(), $unitId, $request->input('booking_type_ids', []));

        return response()->json(['data' => $result, 'message' => 'סוגי הקריאות של היחידה עודכנו'], Response::HTTP_OK);
    }

    /** The unit's booking types, marked whether this department is wired to them. */
    public function departmentBookingTypes(int $id): JsonResponse
    {
        return response()->json(['data' => $this->orgService->departmentBookingTypes($this->accessScope(), $id)], Response::HTTP_OK);
    }

    /** Replace the set of booking types this department is wired to (a subset of its unit's). */
    public function syncDepartmentBookingTypes(int $id, SyncBookingTypesRequest $request): JsonResponse
    {
        $result = $this->orgService->syncDepartmentBookingTypes($this->accessScope(), $id, $request->input('booking_type_ids', []));

        return response()->json(['data' => $result, 'message' => 'סוגי הקריאות של המחלקה עודכנו'], Response::HTTP_OK);
    }

    /** Archive a department: it is switched off (is_active = false), never deleted. */
    public function archiveDepartment(int $id): JsonResponse
    {
        $department = $this->orgService->archiveDepartment($this->accessScope(), $id);

        return response()->json(['data' => $department, 'message' => 'המחלקה הושבתה'], Response::HTTP_OK);
    }

    /** Put a person in a department of their unit (department_id null = none). */
    public function setUserDepartment(string $uuid, SetUserDepartmentRequest $request): JsonResponse
    {
        $result = $this->userAdminService->setDepartment(
            $this->accessScope(),
            $uuid,
            $request->input('department_id') === null ? null : (int) $request->input('department_id'),
        );

        return response()->json(['data' => $result, 'message' => 'שיוך המחלקה עודכן'], Response::HTTP_OK);
    }
}
