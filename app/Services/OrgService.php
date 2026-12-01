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

/** Super-admin management of units and departments; a unit's letter (the mobile app's key) cannot change. */
class OrgService
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly ConfigOutboxService $configOutbox,
    ) {
    }

    /** Every unit with its departments and head counts. @return array<int, array<string, mixed>> */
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
            // The future-export vocabulary (2026-12-01): the letter is the code_name, the numeric code defaults to the id.
            'code_name' => $unit->name,
            'display_name' => $unit->displayName(),
            'name_en' => $unit->name_en,
            'code_num' => $unit->codeNum(),
            'users' => (int) ($usersByUnit[$unit->id] ?? 0),
            // What this unit's people may open (unit_has_booking_types) - edited on the org screen.
            'booking_type_ids' => ($unitTypes[$unit->id] ?? collect())->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->values()->all(),
            'departments' => ($departments[$unit->id] ?? collect())
                ->map(fn (Department $department): array => $this->departmentRow($department, $usersByDepartment, $departmentTypes))->values()->all(),
        ])->all();
    }

    /** @return \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<int, mixed>> department id => its pivot rows */
    private function departmentTypeIds()
    {
        return DepartmentHasBookingType::query()->orderBy('booking_type_id')->get(['department_id', 'booking_type_id'])->groupBy('department_id');
    }

    /**
     * The departments of ONE unit - the same rows the listing nests, for a screen that only needs them (the department
     * dropdown of the users screen, the unit's own department tab). @return array<int, array<string, mixed>>
     */
    public function departments(AccessScope $scope, int $unitId): array
    {
        $this->need($scope, 'org.department.view');

        $unit = Unit::query()->where('is_deleted', false)->findOrFail($unitId);
        $headCounts = $this->headCounts();
        $departmentTypes = $this->departmentTypeIds();

        return Department::query()->where('unit_id', $unit->id)->orderBy('name')->get()
            ->map(fn (Department $department): array => $this->departmentRow($department, $headCounts, $departmentTypes))->values()->all();
    }

    /**
     * Archives a department: it is switched off, never deleted - the people and the bookings that point at it keep doing so
     * (the form editor's rule). The same refusals as the is_active flag of saveDepartment: people still in it, or a
     * department shared with the mobile app.
     * @return array{id: int, unit_id: int, name: string, is_active: bool}
     */
    public function archiveDepartment(AccessScope $scope, int $id): array
    {
        return $this->saveDepartment($scope, $id, null, ['is_active' => false]);
    }

    /**
     * @param \Illuminate\Support\Collection<int, mixed> $headCounts department id => people in it
     * @param \Illuminate\Support\Collection<int, mixed>|null $departmentTypes department id => its booking-type pivot rows
     * @return array<string, mixed>
     */
    private function departmentRow(Department $department, $headCounts, $departmentTypes = null): array
    {
        return [
            'id' => $department->id,
            'unit_id' => $department->unit_id,
            'name' => $department->name,
            // The future-export vocabulary (2026-12-01): the Hebrew name is the display name; the rest is metadata
            // for the schema that will one day carry departments out.
            'display_name' => $department->name,
            'name_en' => $department->name_en,
            'code_name' => $department->code_name,
            'code_num' => $department->codeNum(),
            'is_active' => $department->is_active,
            // One of the six מחלקות תו"ב the mobile app knows by the same id: neither renamed nor switched off here,
            // and the only kind of department a רמ"ד תו"ב may belong to (DepartmentRules).
            'is_shared' => DepartmentRules::isSharedWithMobile($department),
            'users' => (int) ($headCounts[$department->id] ?? 0),
            'booking_type_ids' => $departmentTypes === null
                ? []
                : ($departmentTypes[$department->id] ?? collect())->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->values()->all(),
        ];
    }

    /** @return \Illuminate\Support\Collection<int, mixed> department id => how many people of it are not deleted */
    private function headCounts()
    {
        return User::query()->where('is_deleted', false)->whereNotNull('department_id')
            ->selectRaw('department_id, COUNT(*) AS total')->groupBy('department_id')->pluck('total', 'department_id');
    }

    /**
     * Adds a unit (code and name) or updates one (the code - the mobile app's letter - stays). Alongside the display
     * name, a unit may carry the future-export fields: name_en and a stable code_num (defaults to the id).
     * @param array{code?: string, name?: string, name_en?: ?string, code_num?: int|string|null} $data
     * @return array{id: int, code: string, name: string, name_en: ?string, code_num: int}
     */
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

        // A numeric code another unit presents (set, or its id default) cannot be taken.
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

            // The mobile app learns of a unit by its letter only; names and departments never leave this system.
            if (!$id) {
                $this->configOutbox->queue('unit', 'create', ['unit_id' => $unit->id, 'data' => ['unit_id' => $unit->id, 'code' => $unit->name]]);
            }

            return ['id' => $unit->id, 'code' => $unit->name, 'name' => $unit->displayName(), 'name_en' => $unit->name_en, 'code_num' => $unit->codeNum()];
        });
    }

    /**
     * Archives a unit: is_deleted = true, the row stays (bookings and history keep pointing at it). Refused for
     * מפקדת המחנה (the mobile contract and the shared departments live under it), and while people or active
     * departments still belong to the unit.
     * @return array{id: int, code: string, is_deleted: bool}
     */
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

    /** Writes the optional future-export fields when their keys were sent; an empty value clears the override. */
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

    /**
     * Adds a department to a unit, or updates one (rename, the future-export fields, is_active). Creation is OPEN
     * again (2026-12-01, reversing the 2026-11-30 closure at the product's word) - but a department made here is
     * internal: the mobile app knows only the six shared ones, and a רמ"ד תו"ב still may belong only to those
     * (DepartmentRules). A shared department still cannot be renamed or switched off.
     * @param array{name?: string, name_en?: ?string, code_name?: ?string, code_num?: int|string|null, is_active?: bool} $data
     * @return array{id: int, unit_id: int, name: string, name_en: ?string, code_name: ?string, code_num: int, is_active: bool}
     * @throws DomainError 409 when people are still in it
     */
    public function saveDepartment(AccessScope $scope, ?int $id, ?int $unitId, array $data): array
    {
        $this->need($scope, $id ? 'org.department.update' : 'org.department.create');

        $department = $id
            ? Department::query()->findOrFail($id)
            : new Department(['unit_id' => Unit::query()->where('is_deleted', false)->findOrFail($unitId)->id, 'is_active' => true]);

        // A department shared with the mobile app is matched there by id AND by name, and the app keeps sending it.
        // The future-export fields are new metadata the app never sees, so they stay editable on a shared one.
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

            // A new department INHERITS its unit's booking types (2026-12-01): the relation is explicit from birth,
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

    /**
     * Every booking type, each marked whether this unit offers it (unit_has_booking_types) - the org screen's
     * check-list. `domain` groups the list the way the catalog does: camp / infosec / ict.
     * @return array<int, array{id: int, name: string, display_name: ?string, domain: string, assigned: bool}>
     */
    public function unitBookingTypes(AccessScope $scope, int $unitId): array
    {
        $this->need($scope, 'org.view');

        $unit = Unit::query()->where('is_deleted', false)->findOrFail($unitId);
        $assigned = UnitHasBookingType::query()->where('unit_id', $unit->id)->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->all();

        return $this->bookingTypeRows($assigned);
    }

    /**
     * Sets WHICH booking types a unit offers: what is sent replaces what was there. This is live behavior - the
     * unit's people see exactly these types in the requester catalog (RequesterService::availableBookingTypeIds).
     * A type taken away from the unit is taken away from its departments too, so a department never offers what
     * its unit does not.
     * @param array<int, int|string> $bookingTypeIds
     * @return array{unit_id: int, booking_type_ids: array<int, int>, removed_from_departments: int}
     */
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
            }

            $departmentIds = Department::query()->where('unit_id', $unit->id)->pluck('id');

            // The subset rule: a department of this unit may not keep a type the unit just lost.
            $removedFromDepartments = DepartmentHasBookingType::query()
                ->whereIn('department_id', $departmentIds)
                ->whereNotIn('booking_type_id', $ids)
                ->delete();

            // And the INHERITANCE (2026-12-01): a type the unit gains reaches every one of its departments too, so the
            // department dialogs SHOW the truth instead of implying it - the super admin then unticks per department.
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

    /**
     * Every booking type of the department's UNIT, each marked whether the department is wired to it. Types the unit
     * does not offer are not listed - a department only ever picks from its unit's set.
     * @return array<int, array{id: int, name: string, display_name: ?string, domain: string, assigned: bool}>
     */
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

    /**
     * Sets which booking types a department is wired to - a subset of its unit's. Stored and shown on the org screen;
     * the requester catalog itself stays unit-scoped for now (nothing hides a type from one department's people yet).
     * @param array<int, int|string> $bookingTypeIds
     * @return array{department_id: int, booking_type_ids: array<int, int>}
     */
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

    /** The sent ids as a clean sorted unique int list; refused when one names no booking type. @param array<int, int|string> $raw @return array<int, int> */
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

    /** @param array<int, int> $assigned @return array<int, array{id: int, name: string, display_name: ?string, domain: string, assigned: bool}> */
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
