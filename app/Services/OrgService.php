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
use App\Models\Rank;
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
            'display_name' => $unit->displayName(),
            'name_en' => $unit->name_en,
            // What the mobile application knows the unit by (the org file's unit_id / application_name).
            'application_id' => $unit->applicationId(),
            'application_name' => $unit->applicationName(),
            // The Vatican unit it was made from or linked to, and Vatican's name of it (null for a unit not linked yet).
            'vatican_id' => $unit->vatican_id,
            'vatican_name' => $unit->vatican_name,
            // false until the org export has written the unit's current state into an export file.
            'is_exported' => (bool) $unit->is_exported,
            'users' => (int) ($usersByUnit[$unit->id] ?? 0),
            'booking_type_ids' => ($unitTypes[$unit->id] ?? collect())->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->values()->all(),
            'departments' => ($departments[$unit->id] ?? collect())
                ->map(fn (Department $department): array => $this->departmentRow($department, $usersByDepartment, $departmentTypes))->values()->all(),
        ])->all();
    }

    /**
     * Vatican's units, for the new-unit select (vatican:sync-units keeps them in `units` every night): the active ones
     * by name, each saying whether it is already a unit of this system.
     * @return array<int, array{vatican_id: string, name: string, used: bool}>
     */
    public function vaticanUnits(AccessScope $scope): array
    {
        $this->need($scope, 'org.unit.create');

        return Unit::withVatican()->whereNotNull('vatican_id')->where('is_active', true)->orderBy('vatican_name')->get()
            ->map(fn (Unit $unit): array => [
                'vatican_id' => (string) $unit->vatican_id,
                'name' => (string) $unit->vatican_name,
                'used' => $unit->in_system && !$unit->is_deleted,
            ])
            ->all();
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
            'display_name' => $department->name,
            'name_en' => $department->name_en,
            // What the mobile application knows the department by (the org file's department_id / application_name);
            // application_name is null until the super admin gives the department one.
            'application_id' => $department->applicationId(),
            'application_name' => $department->applicationName(),
            'is_active' => $department->is_active,
            'is_shared' => DepartmentRules::isSharedWithMobile($department),
            'is_exported' => (bool) $department->is_exported,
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

        $otherUnits = Unit::query()->when($id, fn ($query) => $query->where('id', '!=', $id))->get();

        // A new unit is picked from Vatican's list (the units rows with in_system false), never typed: its name is
        // Vatican's, and that very row becomes the unit. An existing unit keeps its link; one made before the list
        // existed is edited as before, and may be linked once (vaticanUnitToLink()).
        $vaticanUnit = null;
        $linkTo = null;

        if ($id && filled($data['vatican_id'] ?? null)) {
            $linkTo = $this->vaticanUnitToLink($id, (string) $data['vatican_id']);
        }

        if (!$id) {
            $vaticanUnit = Unit::withVatican()->where('is_active', true)->where('vatican_id', (string) ($data['vatican_id'] ?? ''))->first();

            if ($vaticanUnit === null) {
                throw new DomainError('יש לבחור יחידה מתוך רשימת Vatican', 422);
            }

            if ($vaticanUnit->in_system) {
                throw new DomainError('היחידה הזו מ-Vatican כבר קיימת במערכת', 422);
            }

            $data['name'] = (string) $vaticanUnit->vatican_name;
        }

        $fromVatican = $vaticanUnit !== null || ($id && filled(Unit::query()->whereKey($id)->value('vatican_id')));

        $others = $otherUnits
            ->map(fn (Unit $unit): array => ['code' => $unit->name, 'name' => $unit->displayName()])
            ->all();

        if ($error = OrgRules::validateUnit($data, $others, $fromVatican)) {
            throw new DomainError($error, 422);
        }

        $code = strtoupper(trim($data['code']));
        $name = trim($data['name']);

        // A unit always answers to a name in the application: left empty (a new unit, or a name the super admin
        // cleared), it is the unit's letter - and it is checked like any name typed in.
        if (trim((string) ($data['application_name'] ?? '')) === '' && (!$id || array_key_exists('application_name', $data))) {
            $data['application_name'] = $code;
        }

        $data = $this->withDefaultApplicationId($data, $id);

        $error = OrgRules::validateApplicationFields(
            $data,
            $otherUnits->map(fn (Unit $unit): int => $unit->applicationId())->all(),
            $otherUnits->map(fn (Unit $unit): string => $unit->applicationName())->all(),
        );

        if ($error) {
            throw new DomainError($error, 422);
        }

        return DB::transaction(function () use ($scope, $id, $code, $name, $data, $vaticanUnit, $linkTo): array {
            // A new unit: Vatican's row of it joins the system (it waits for the next org file like any new unit).
            $unit = $id ? Unit::query()->where('is_deleted', false)->findOrFail($id) : $vaticanUnit;
            $isNew = !$id;

            if ($isNew) {
                $unit->in_system = true;
                $unit->is_deleted = false;
                $unit->is_exported = false;
            }

            $before = $isNew ? null : $this->unitRow($unit);
            $previousApplicationId = $isNew ? null : $unit->applicationId();

            // The letter is the super admin's to change too (2026-12-13): validateUnit() above already refused one that
            // another unit - a deleted one included - answers to, and nothing finds a unit by its letter any more
            // (UnitEnum goes by the pinned ids, the application by application_id).
            $unit->name = $code;
            $unit->internal_name = $name;
            $this->fillApplicationFields($unit, $data);

            if ($linkTo !== null) {
                $this->linkToVatican($unit, $linkTo);
            }

            // A row of Vatican's list joins the system with the number it has had there - its own id by default
            // (2026-12-14) - while that number is in the application's range. Outside it, or with none, it takes the
            // default a new unit gets, and a row of Vatican's list holding that number moves on (Unit::saving).
            if ($unit->application_id === null || (int) $unit->application_id > OrgRules::APPLICATION_ID_MAX) {
                $unit->application_id = Unit::freeApplicationId((int) $unit->id);
            }

            $unit->save();

            // The users file carries the unit's application id as every person's unit_id: a new one is news for all of them.
            if ($previousApplicationId !== null && $previousApplicationId !== $unit->applicationId()) {
                User::markRolesChangedFor('unit_id', (int) $unit->id);
            }

            $this->audit->record([
                'action' => $id ? 'org.unit.update' : 'org.unit.create',
                'entity_type' => 'unit',
                'entity_id' => $unit->id,
                'unit_id' => $unit->id,
                'before' => $before,
                'after' => $this->unitRow($unit),
            ], $scope->user);

            if (!$id) {
                $this->configOutbox->queue('unit', 'create', ['unit_id' => $unit->id, 'data' => ['unit_id' => $unit->id, 'code' => $unit->name]]);
            }

            return ['id' => $unit->id, ...$this->unitRow($unit)];
        });
    }

    /**
     * A unit of ours made before Vatican's list that vatican:sync-units could not link by its name (two Vatican units of
     * that name, or none spelled the same - VaticanSyncService::linkExistingUnits() leaves anything uncertain to the
     * super admin) is linked on the organization screen: once, to an active unit of the list that is not a unit of the
     * system yet. A link is never changed, since the people vatican:sync-users brings in follow it. Sending the unit's
     * own link again changes nothing.
     */
    private function vaticanUnitToLink(int $id, string $vaticanId): ?Unit
    {
        $linked = Unit::query()->whereKey($id)->value('vatican_id');

        if (filled($linked)) {
            if ((string) $linked === $vaticanId) {
                return null;
            }

            throw new DomainError('אי אפשר לשנות את היחידה ב-Vatican של יחידה קיימת', 422);
        }

        $listed = Unit::withVatican()->where('is_active', true)->where('vatican_id', $vaticanId)->first();

        if ($listed === null) {
            throw new DomainError('יש לבחור יחידה מתוך רשימת Vatican', 422);
        }

        if ($listed->in_system) {
            throw new DomainError('היחידה הזו מ-Vatican כבר קיימת במערכת', 422);
        }

        return $listed;
    }

    /**
     * units.vatican_id is unique: the row of Vatican's list gives way first, as in linkExistingUnits() - a row of the
     * list only, nothing of the system points at it. Gone by now means another unit took it in the meantime.
     */
    private function linkToVatican(Unit $unit, Unit $listed): void
    {
        $removed = Unit::withVatican()->whereKey($listed->id)->where('in_system', false)->toBase()->delete();

        if ($removed === 0) {
            throw new DomainError('היחידה הזו מ-Vatican כבר קיימת במערכת', 422);
        }

        $unit->vatican_id = $listed->vatican_id;
        $unit->vatican_name = $listed->vatican_name;
        $unit->is_active = $listed->is_active;
        $unit->synced_at = $listed->synced_at;
    }

    /** What a saved unit answers with, and what its audit row keeps. */
    private function unitRow(Unit $unit): array
    {
        return [
            'code' => $unit->name,
            'name' => $unit->displayName(),
            'name_en' => $unit->name_en,
            'application_id' => $unit->applicationId(),
            'application_name' => $unit->applicationName(),
            'vatican_id' => $unit->vatican_id,
            'vatican_name' => $unit->vatican_name,
            'is_exported' => (bool) $unit->is_exported,
        ];
    }

    /** An application id sent empty for an existing row means "the default again": the row's own id. A new row gets its default once it has an id. */
    private function withDefaultApplicationId(array $data, ?int $id): array
    {
        if ($id && array_key_exists('application_id', $data) && ($data['application_id'] === null || $data['application_id'] === '')) {
            $data['application_id'] = $id;
        }

        return $data;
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

    /**
     * The English name and the two fields the mobile application knows the row by. Only what was sent is touched.
     * An empty application_name clears it (saveUnit turns it into the unit's letter before it gets here); an empty
     * application_id is never written - an existing row was given its own id by withDefaultApplicationId(), and a new
     * row gets its default from the model once it has an id.
     */
    private function fillApplicationFields(Unit|Department $row, array $data): void
    {
        if (array_key_exists('name_en', $data)) {
            $nameEn = trim((string) $data['name_en']);
            $row->name_en = $nameEn === '' ? null : $nameEn;
        }

        if (array_key_exists('application_name', $data)) {
            $applicationName = trim((string) $data['application_name']);
            $row->application_name = $applicationName === '' ? null : $applicationName;
        }

        if (array_key_exists('application_id', $data) && $data['application_id'] !== null && $data['application_id'] !== '') {
            $row->application_id = (int) $data['application_id'];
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

        $otherDepartments = Department::query()->when($id, fn ($query) => $query->where('id', '!=', $id))->get();
        $siblingRows = $otherDepartments->where('unit_id', $department->unit_id);

        $siblings = $siblingRows->map(fn (Department $other): array => ['name' => $other->name])->values()->all();

        if ((!$id || array_key_exists('name', $data)) && ($error = OrgRules::validateDepartment($data, $siblings))) {
            throw new DomainError($error, 422);
        }

        $data = $this->withDefaultApplicationId($data, $id);

        // The application id is one number space for every department; the application name only has to be the only
        // one of its kind inside the unit - switched-off departments included, the application keeps their rows.
        $error = OrgRules::validateApplicationFields(
            $data,
            $otherDepartments->map(fn (Department $other): int => $other->applicationId())->all(),
            $siblingRows->map(fn (Department $other): ?string => $other->applicationName())->filter()->values()->all(),
        );

        if ($error) {
            throw new DomainError($error, 422);
        }

        if ($id && array_key_exists('is_active', $data) && !$data['is_active'] && $department->is_active
            && ($error = OrgRules::canDeactivateDepartment(User::query()->where('department_id', $department->id)->where('is_deleted', false)->count()))) {
            throw new DomainError($error, 409);
        }

        return DB::transaction(function () use ($scope, $id, $department, $data): array {
            $before = $department->exists ? $department->only(['name', 'name_en', 'application_id', 'application_name', 'is_active']) : null;
            $previousApplicationId = $department->exists ? $department->applicationId() : null;

            if (array_key_exists('name', $data)) {
                $department->name = trim($data['name']);
            }

            $this->fillApplicationFields($department, $data);

            if (array_key_exists('is_active', $data)) {
                $department->is_active = (bool) $data['is_active'];
            }

            $department->save();

            // The users file carries the department's application id as each of its people's department_id.
            if ($previousApplicationId !== null && $previousApplicationId !== $department->applicationId()) {
                User::markRolesChangedFor('department_id', (int) $department->id);
            }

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
                'after' => $department->only(['name', 'name_en', 'application_id', 'application_name', 'is_active']),
            ], $scope->user);

            return [
                'id' => $department->id,
                'unit_id' => (int) $department->unit_id,
                'name' => $department->name,
                'name_en' => $department->name_en,
                'application_id' => $department->applicationId(),
                'application_name' => $department->applicationName(),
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

            // The org file carries the application's booking types of the unit and of each of its departments
            // (2026-12-13): one of them given or taken away sends the unit's whole object again. A web-only type
            // (ביטחון מידע, תקשוב) is not in that file, so it changes nothing there.
            if ($this->touchesTheApplication([...array_diff($ids, $before), ...array_diff($before, $ids)])) {
                Unit::markWaiting([$unit->id]);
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

            // The department's list in the org file changed: it goes out again, inside its unit's object.
            if ($this->touchesTheApplication([...array_diff($ids, $before), ...array_diff($before, $ids)])) {
                Department::markWaiting([$department->id]);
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

    /** @param array<int, int> $changedBookingTypeIds true when one of them is a booking type the application has (the org file carries those) */
    private function touchesTheApplication(array $changedBookingTypeIds): bool
    {
        return array_intersect($changedBookingTypeIds, BookingTypeEnum::mobileSyncedIds()) !== [];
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

    /** Vatican's ranks (vatican:sync-ranks, nightly), each with its people and what the application knows it by. */
    public function ranks(AccessScope $scope): array
    {
        $this->need($scope, 'org.view');

        return Rank::query()->withCount(['users' => fn ($query) => $query->where('is_deleted', false)])->orderBy('id')->get()
            ->map(fn (Rank $rank): array => $this->rankRow($rank))
            ->values()
            ->all();
    }

    private function rankRow(Rank $rank): array
    {
        return [
            'id' => $rank->id,
            'vatican_id' => $rank->vatican_id,
            'name' => $rank->name,
            'sap_id' => $rank->sap_id,
            'application_id' => $rank->applicationId(),
            'is_active' => (bool) $rank->is_active,
            // false until the ranks export has written it into an export file.
            'is_exported' => (bool) $rank->is_exported,
            'synced_at' => $rank->synced_at?->toIso8601String(),
            'users_count' => (int) ($rank->users_count ?? 0),
            'grants_car_booking' => $rank->grantsCarBooking(),
        ];
    }

    private function need(AccessScope $scope, string $action): void
    {
        if (!$scope->can('config.global')) {
            $this->audit->denied($action, 'org', null, 'no_permission', $scope->user);

            throw new DomainError('ניהול יחידות ומחלקות שמור למנהל מערכת', 403);
        }
    }
}
