<?php

namespace App\Services;

use App\Domain\Org\DepartmentRules;
use App\Domain\Org\OrgRules;
use App\Enums\BookingTypeEnum;
use App\Enums\UnitEnum;
use App\Exceptions\DomainError;
use App\Models\BookingType;
use App\Models\Department;
use App\Models\DepartmentHasBookingType;
use App\Models\Unit;
use App\Models\UnitHasBookingType;
use App\Models\User;
use App\Support\AccessScope;
use Illuminate\Support\Facades\DB;

class OrgService
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly ConfigOutboxService $configOutbox,
        private readonly FormProvisioningService $formProvisioning,
    ) {
    }

    public function listing(AccessScope $scope): array
    {
        $this->need($scope, 'org.view');

        $usersByUnit = User::query()->where('is_deleted', false)->selectRaw('unit_id, COUNT(*) AS total')->groupBy('unit_id')->pluck('total', 'unit_id');
        $usersByDepartment = $this->headCounts();
        $departments = Department::query()->orderBy('name')->get()->groupBy('unit_id');
        $unitTypes = UnitHasBookingType::query()->orderBy('booking_type_id')->get(['unit_id', 'booking_type_id'])->groupBy('unit_id');
        $departmentTypes = $this->departmentTypeIds();

        return Unit::query()->where('is_deleted', false)->orderBy('id')->get()->map(fn (Unit $unit): array => [
            'id' => $unit->id,
            'code' => $unit->name,
            'name' => $unit->displayName(),
            'code_name' => $unit->name,
            'display_name' => $unit->displayName(),
            'name_en' => $unit->name_en,
            'code_num' => $unit->codeNum(),
            'users' => (int) ($usersByUnit[$unit->id] ?? 0),
            'booking_type_ids' => ($unitTypes[$unit->id] ?? collect())->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->values()->all(),
            'departments' => ($departments[$unit->id] ?? collect())
                ->map(fn (Department $department): array => $this->departmentRow($department, $usersByDepartment, $departmentTypes))->values()->all(),
        ])->all();
    }

    private function departmentTypeIds()
    {
        return DepartmentHasBookingType::query()->orderBy('booking_type_id')->get(['department_id', 'booking_type_id'])->groupBy('department_id');
    }

    public function departments(AccessScope $scope, int $unitId): array
    {
        $this->need($scope, 'org.department.view');

        $unit = Unit::query()->where('is_deleted', false)->findOrFail($unitId);
        $headCounts = $this->headCounts();
        $departmentTypes = $this->departmentTypeIds();

        return Department::query()->where('unit_id', $unit->id)->orderBy('name')->get()
            ->map(fn (Department $department): array => $this->departmentRow($department, $headCounts, $departmentTypes))->values()->all();
    }

    public function archiveDepartment(AccessScope $scope, int $id): array
    {
        return $this->saveDepartment($scope, $id, null, ['is_active' => false]);
    }

    private function departmentRow(Department $department, $headCounts, $departmentTypes = null): array
    {
        return [
            'id' => $department->id,
            'unit_id' => $department->unit_id,
            'name' => $department->name,
            // for the schema that will one day carry departments out.
            'display_name' => $department->name,
            'name_en' => $department->name_en,
            'code_name' => $department->code_name,
            'code_num' => $department->codeNum(),
            'is_active' => $department->is_active,
            'is_shared' => DepartmentRules::isSharedWithMobile($department),
            'users' => (int) ($headCounts[$department->id] ?? 0),
            'booking_type_ids' => $departmentTypes === null
                ? []
                : ($departmentTypes[$department->id] ?? collect())->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->values()->all(),
        ];
    }

    private function headCounts()
    {
        return User::query()->where('is_deleted', false)->whereNotNull('department_id')
            ->selectRaw('department_id, COUNT(*) AS total')->groupBy('department_id')->pluck('total', 'department_id');
    }

    public function saveUnit(AccessScope $scope, ?int $id, array $data): array
    {
        $this->need($scope, $id ? 'org.unit.update' : 'org.unit.create');

        $others = Unit::query()
            ->when($id, fn ($query) => $query->where('id', '!=', $id))
            ->get()
            ->map(fn (Unit $unit): array => ['code' => $unit->name, 'name' => $unit->displayName()])
            ->all();

        if ($error = OrgRules::validateUnit($data, $others)) {
            throw new DomainError($error, 422);
        }

        $takenCodeNums = Unit::query()
            ->when($id, fn ($query) => $query->where('id', '!=', $id))
            ->get()->map(fn (Unit $unit): int => $unit->codeNum())->all();

        if ($error = OrgRules::validateExportCodes($data, $takenCodeNums)) {
            throw new DomainError($error, 422);
        }

        $code = strtoupper(trim($data['code']));
        $name = trim($data['name']);

        return DB::transaction(function () use ($scope, $id, $code, $name, $data): array {
            $unit = $id ? Unit::query()->where('is_deleted', false)->findOrFail($id) : new Unit(['name' => $code]);

            if ($unit->exists && $unit->name !== $code) {
                throw new DomainError('האות של יחידה קיימת אינה ניתנת לשינוי', 422);
            }

            $before = $unit->exists ? ['code' => $unit->name, 'name' => $unit->displayName(), 'name_en' => $unit->name_en, 'code_num' => $unit->codeNum()] : null;

            $unit->internal_name = $name;
            $this->fillExportCodes($unit, $data, withCodeName: false);
            $unit->save();

            $this->audit->record([
                'action' => $id ? 'org.unit.update' : 'org.unit.create',
                'entity_type' => 'unit',
                'entity_id' => $unit->id,
                'unit_id' => $unit->id,
                'before' => $before,
                'after' => ['code' => $unit->name, 'name' => $unit->displayName(), 'name_en' => $unit->name_en, 'code_num' => $unit->codeNum()],
            ], $scope->user);

            if (!$id) {
                $this->configOutbox->queue('unit', 'create', ['unit_id' => $unit->id, 'data' => ['unit_id' => $unit->id, 'code' => $unit->name]]);
            }

            return ['id' => $unit->id, 'code' => $unit->name, 'name' => $unit->displayName(), 'name_en' => $unit->name_en, 'code_num' => $unit->codeNum()];
        });
    }

    public function archiveUnit(AccessScope $scope, int $id): array
    {
        $this->need($scope, 'org.unit.delete');

        $unit = Unit::query()->where('is_deleted', false)->findOrFail($id);

        if ((int) $unit->id === (int) UnitEnum::H->getUnitId()) {
            throw new DomainError('יחידת מפקדת המחנה היא הבסיס של המערכת ולא ניתן למחוק אותה', 422);
        }

        $people = User::query()->where('unit_id', $unit->id)->where('is_deleted', false)->count();

        if ($people > 0) {
            throw new DomainError("ליחידה משויכים {$people} משתמשים פעילים. יש להעביר אותם ליחידה אחרת לפני המחיקה", 409);
        }

        $activeDepartments = Department::query()->where('unit_id', $unit->id)->where('is_active', true)->count();

        if ($activeDepartments > 0) {
            throw new DomainError("ליחידה {$activeDepartments} מחלקות פעילות. יש להשבית אותן לפני המחיקה", 409);
        }

        return DB::transaction(function () use ($scope, $unit): array {
            $unit->is_deleted = true;
            $unit->save();

            $this->audit->record([
                'action' => 'org.unit.delete',
                'entity_type' => 'unit',
                'entity_id' => $unit->id,
                'unit_id' => $unit->id,
                'before' => ['code' => $unit->name, 'name' => $unit->displayName(), 'is_deleted' => false],
                'after' => ['is_deleted' => true],
            ], $scope->user);

            return ['id' => $unit->id, 'code' => $unit->name, 'is_deleted' => true];
        });
    }

    private function fillExportCodes(Unit|Department $row, array $data, bool $withCodeName): void
    {
        if (array_key_exists('name_en', $data)) {
            $nameEn = trim((string) $data['name_en']);
            $row->name_en = $nameEn === '' ? null : $nameEn;
        }

        if ($withCodeName && array_key_exists('code_name', $data)) {
            $codeName = trim((string) $data['code_name']);
            $row->code_name = $codeName === '' ? null : $codeName;
        }

        if (array_key_exists('code_num', $data)) {
            $row->code_num = ($data['code_num'] === null || $data['code_num'] === '') ? null : (int) $data['code_num'];
        }
    }

    public function saveDepartment(AccessScope $scope, ?int $id, ?int $unitId, array $data): array
    {
        $this->need($scope, $id ? 'org.department.update' : 'org.department.create');

        $department = $id
            ? Department::query()->findOrFail($id)
            : new Department(['unit_id' => Unit::query()->where('is_deleted', false)->findOrFail($unitId)->id, 'is_active' => true]);

        if ($id && ($error = DepartmentRules::refuseSharedChange($department, $data))) {
            throw new DomainError($error, 422);
        }

        $siblings = Department::query()
            ->where('unit_id', $department->unit_id)
            ->when($id, fn ($query) => $query->where('id', '!=', $id))
            ->get(['name'])
            ->toArray();

        if ((!$id || array_key_exists('name', $data)) && ($error = OrgRules::validateDepartment($data, $siblings))) {
            throw new DomainError($error, 422);
        }

        $takenCodeNums = Department::query()
            ->when($id, fn ($query) => $query->where('id', '!=', $id))
            ->get()->map(fn (Department $other): int => $other->codeNum())->all();

        if ($error = OrgRules::validateExportCodes($data, $takenCodeNums, withCodeName: true)) {
            throw new DomainError($error, 422);
        }

        if ($id && array_key_exists('is_active', $data) && !$data['is_active'] && $department->is_active
            && ($error = OrgRules::canDeactivateDepartment(User::query()->where('department_id', $department->id)->where('is_deleted', false)->count()))) {
            throw new DomainError($error, 409);
        }

        return DB::transaction(function () use ($scope, $id, $department, $data): array {
            $before = $department->exists ? $department->only(['name', 'name_en', 'code_name', 'code_num', 'is_active']) : null;

            if (array_key_exists('name', $data)) {
                $department->name = trim($data['name']);
            }

            $this->fillExportCodes($department, $data, withCodeName: true);

            if (array_key_exists('is_active', $data)) {
                $department->is_active = (bool) $data['is_active'];
            }

            $department->save();

            // and the super admin refines it per department afterwards.
            if (!$id) {
                foreach (UnitHasBookingType::query()->where('unit_id', $department->unit_id)->pluck('booking_type_id') as $bookingTypeId) {
                    DepartmentHasBookingType::query()->firstOrCreate(['department_id' => $department->id, 'booking_type_id' => (int) $bookingTypeId]);
                }
            }

            $this->audit->record([
                'action' => $id ? 'org.department.update' : 'org.department.create',
                'entity_type' => 'department',
                'entity_id' => $department->id,
                'unit_id' => $department->unit_id,
                'before' => $before,
                'after' => $department->only(['name', 'name_en', 'code_name', 'code_num', 'is_active']),
            ], $scope->user);

            return [
                'id' => $department->id,
                'unit_id' => (int) $department->unit_id,
                'name' => $department->name,
                'name_en' => $department->name_en,
                'code_name' => $department->code_name,
                'code_num' => $department->codeNum(),
                'is_active' => $department->is_active,
            ];
        });
    }

    public function unitBookingTypes(AccessScope $scope, int $unitId): array
    {
        $this->need($scope, 'org.view');

        $unit = Unit::query()->where('is_deleted', false)->findOrFail($unitId);
        $assigned = UnitHasBookingType::query()->where('unit_id', $unit->id)->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->all();

        return $this->bookingTypeRows($assigned);
    }

    public function syncUnitBookingTypes(AccessScope $scope, int $unitId, array $bookingTypeIds): array
    {
        $this->need($scope, 'org.unit.booking_types');

        $unit = Unit::query()->where('is_deleted', false)->findOrFail($unitId);
        $ids = $this->cleanBookingTypeIds($bookingTypeIds);

        return DB::transaction(function () use ($scope, $unit, $ids): array {
            $before = UnitHasBookingType::query()->where('unit_id', $unit->id)->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();

            UnitHasBookingType::query()->where('unit_id', $unit->id)->whereNotIn('booking_type_id', $ids)->delete();

            foreach (array_diff($ids, $before) as $bookingTypeId) {
                UnitHasBookingType::query()->firstOrCreate(['unit_id' => $unit->id, 'booking_type_id' => $bookingTypeId]);
                // A web-only type new to this unit opens an empty form unless the unit gets its own copy of H's.
                $this->formProvisioning->ensureFor((int) $unit->id, (int) $bookingTypeId);
            }

            $departmentIds = Department::query()->where('unit_id', $unit->id)->pluck('id');

            $removedFromDepartments = DepartmentHasBookingType::query()
                ->whereIn('department_id', $departmentIds)
                ->whereNotIn('booking_type_id', $ids)
                ->delete();

            $addedToDepartments = 0;

            foreach (array_diff($ids, $before) as $bookingTypeId) {
                foreach ($departmentIds as $departmentId) {
                    $addedToDepartments += (int) DepartmentHasBookingType::query()
                        ->firstOrCreate(['department_id' => $departmentId, 'booking_type_id' => $bookingTypeId])
                        ->wasRecentlyCreated;
                }
            }

            $this->audit->record([
                'action' => 'org.unit.booking_types',
                'entity_type' => 'unit',
                'entity_id' => $unit->id,
                'unit_id' => $unit->id,
                'before' => ['booking_type_ids' => $before],
                'after' => ['booking_type_ids' => $ids]
                    + ($removedFromDepartments > 0 ? ['removed_from_departments' => $removedFromDepartments] : [])
                    + ($addedToDepartments > 0 ? ['added_to_departments' => $addedToDepartments] : []),
            ], $scope->user);

            return [
                'unit_id' => (int) $unit->id,
                'booking_type_ids' => $ids,
                'removed_from_departments' => (int) $removedFromDepartments,
                'added_to_departments' => $addedToDepartments,
            ];
        });
    }

    public function departmentBookingTypes(AccessScope $scope, int $departmentId): array
    {
        $this->need($scope, 'org.view');

        $department = Department::query()->findOrFail($departmentId);
        $unitTypeIds = UnitHasBookingType::query()->where('unit_id', $department->unit_id)->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->all();
        $assigned = DepartmentHasBookingType::query()->where('department_id', $department->id)->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->all();

        return array_values(array_filter(
            $this->bookingTypeRows($assigned),
            fn (array $row): bool => in_array($row['id'], $unitTypeIds, true),
        ));
    }

    public function syncDepartmentBookingTypes(AccessScope $scope, int $departmentId, array $bookingTypeIds): array
    {
        $this->need($scope, 'org.department.booking_types');

        $department = Department::query()->findOrFail($departmentId);
        $ids = $this->cleanBookingTypeIds($bookingTypeIds);

        $unitTypeIds = UnitHasBookingType::query()->where('unit_id', $department->unit_id)->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->all();
        $outsideTheUnit = array_values(array_diff($ids, $unitTypeIds));

        if ($outsideTheUnit !== []) {
            throw new DomainError('ניתן לשייך למחלקה רק סוגי קריאות המשויכים ליחידה שלה', 422);
        }

        return DB::transaction(function () use ($scope, $department, $ids): array {
            $before = DepartmentHasBookingType::query()->where('department_id', $department->id)->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();

            DepartmentHasBookingType::query()->where('department_id', $department->id)->whereNotIn('booking_type_id', $ids)->delete();

            foreach (array_diff($ids, $before) as $bookingTypeId) {
                DepartmentHasBookingType::query()->firstOrCreate(['department_id' => $department->id, 'booking_type_id' => $bookingTypeId]);
            }

            $this->audit->record([
                'action' => 'org.department.booking_types',
                'entity_type' => 'department',
                'entity_id' => $department->id,
                'unit_id' => $department->unit_id,
                'before' => ['booking_type_ids' => $before],
                'after' => ['booking_type_ids' => $ids],
            ], $scope->user);

            return ['department_id' => (int) $department->id, 'booking_type_ids' => $ids];
        });
    }

    private function cleanBookingTypeIds(array $raw): array
    {
        $ids = array_values(array_unique(array_map(fn ($id): int => (int) $id, $raw)));
        sort($ids);

        $known = BookingType::query()->whereIn('id', $ids)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $unknown = array_values(array_diff($ids, $known));

        if ($unknown !== []) {
            throw new DomainError('אחד או יותר מסוגי הקריאות שנשלחו אינו קיים', 422);
        }

        return $ids;
    }

    private function bookingTypeRows(array $assigned): array
    {
        $infosecIds = array_map(fn (BookingTypeEnum $case): ?int => $case->getBookingTypeId(), BookingTypeEnum::infosecCases());
        $ictIds = array_map(fn (BookingTypeEnum $case): ?int => $case->getBookingTypeId(), BookingTypeEnum::ictCases());

        return BookingType::query()->orderBy('id')->get(['id', 'name', 'display_name'])->map(fn (BookingType $type): array => [
            'id' => (int) $type->id,
            'name' => $type->name,
            'display_name' => $type->display_name,
            'domain' => in_array((int) $type->id, $ictIds, true) ? 'ict' : (in_array((int) $type->id, $infosecIds, true) ? 'infosec' : 'camp'),
            'assigned' => in_array((int) $type->id, $assigned, true),
        ])->all();
    }

    private function need(AccessScope $scope, string $action): void
    {
        if (!$scope->can('config.global')) {
            $this->audit->denied($action, 'org', null, 'no_permission', $scope->user);

            throw new DomainError('ניהול יחידות ומחלקות שמור למנהל מערכת', 403);
        }
    }
}
