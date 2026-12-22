<?php

namespace App\Services;

use App\Domain\Org\DepartmentRules;
use App\Exceptions\DomainError;
use App\Models\Department;
use App\Models\Rank;
use App\Models\Unit;
use App\Models\User;
use App\Support\AccessScope;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;

class UserAdminService
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function setDepartment(AccessScope $scope, string $userUuid, ?int $departmentId): array
    {
        $user = User::query()->where('uuid', $userUuid)->where('is_deleted', false)->first();

        if ($user === null) {
            throw new DomainError('הקריאה לא ניתנת לביצוע.', 404);
        }

        if (!$scope->can('users.manage') || (!$scope->isSuperAdmin() && (int) $user->unit_id !== (int) $scope->user->unit_id)) {
            $this->audit->denied('user.department.change', 'user', $user->actorId(), 'no_permission', $scope->user, ['unit_id' => $user->unit_id]);

            throw new DomainError('אין לך הרשאה לשנות שיוך של משתמש זה', 403);
        }

        if (!$user->detailsEditableBy($scope->user)) {
            $this->audit->denied('user.department.change', 'user', $user->actorId(), 'protected_role', $scope->user, ['unit_id' => $user->unit_id]);

            throw new DomainError('אין לך הרשאה לשנות שיוך של משתמש זה', 403);
        }

        $department = null;

        if ($departmentId !== null) {
            $department = Department::query()->where('id', $departmentId)->where('unit_id', $user->unit_id)->where('is_active', true)->first()
                ?? throw new DomainError('המחלקה אינה שייכת ליחידה של המשתמש', 422);
        }

        // departments, never left without one (DepartmentRules).
        if ($error = DepartmentRules::refuseForControlOfficer($department, DepartmentRules::heldRolesRequiringDepartment($user))) {
            $this->audit->denied('user.department.change', 'user', $user->actorId(), 'department_required', $scope->user, ['unit_id' => $user->unit_id]);

            throw new DomainError($error, 422);
        }

        return DB::transaction(function () use ($scope, $user, $department): array {
            $before = $user->department_id === null ? null : (int) $user->department_id;
            $after = $department === null ? null : (int) $department->id;

            $user->forceFill(['department_id' => $after])->save();

            if ($before !== $after) {
                $user->markRolesChanged();
            }

            $this->audit->record([
                'action' => 'user.department.change',
                'entity_type' => 'user',
                'entity_id' => $user->actorId(),
                'unit_id' => $user->unit_id,
                'before' => ['department_id' => $before],
                'after' => ['department_id' => $after],
            ], $scope->user);

            return ['uuid' => $user->uuid, 'department_id' => $after, 'department_name' => $department?->name];
        });
    }

    public function setUnit(AccessScope $scope, string $userUuid, int $unitId, ?int $departmentId): array
    {
        $user = User::query()->where('uuid', $userUuid)->where('is_deleted', false)->first();

        if ($user === null) {
            throw new DomainError('הקריאה לא ניתנת לביצוע.', 404);
        }

        if (!$scope->isSuperAdmin() || !$scope->can('users.manage')) {
            $this->audit->denied('user.unit.change', 'user', $user->actorId(), 'no_permission', $scope->user, ['unit_id' => $user->unit_id]);

            throw new DomainError('שינוי יחידה שמור למנהל העל', 403);
        }

        if (!$user->detailsEditableBy($scope->user)) {
            $this->audit->denied('user.unit.change', 'user', $user->actorId(), 'protected_role', $scope->user, ['unit_id' => $user->unit_id]);

            throw new DomainError('אין לך הרשאה לשנות שיוך של משתמש זה', 403);
        }

        // A unit linked to Vatican (units.vatican_id) is Vatican's: the person stays in it (2026-12-22). Only a person
        // without one, or in a unit of ours Vatican does not know, is put in another unit here.
        $current = $user->unit()->first();

        if ($current?->vatican_id !== null && (int) $current->id !== $unitId) {
            $this->audit->denied('user.unit.change', 'user', $user->actorId(), 'unit_from_vatican', $scope->user, ['unit_id' => $user->unit_id]);

            throw new DomainError('היחידה מגיעה מ־Vatican ואינה ניתנת לעריכה', 422);
        }


        $unit = Unit::query()->where('id', $unitId)->where('is_deleted', false)->first()
            ?? throw new DomainError('היחידה אינה קיימת', 422);

        $department = null;

        if ($departmentId !== null) {
            $department = Department::query()->where('id', $departmentId)->where('unit_id', $unit->id)->where('is_active', true)->first()
                ?? throw new DomainError('המחלקה אינה שייכת ליחידה שנבחרה', 422);
        }

        if ($error = DepartmentRules::refuseForControlOfficer($department, DepartmentRules::heldRolesRequiringDepartment($user))) {
            $this->audit->denied('user.unit.change', 'user', $user->actorId(), 'department_required', $scope->user, ['unit_id' => $user->unit_id]);

            throw new DomainError($error, 422);
        }

        return DB::transaction(function () use ($scope, $user, $unit, $department): array {
            $before = ['unit_id' => (int) $user->unit_id, 'department_id' => $user->department_id === null ? null : (int) $user->department_id];
            $after = ['unit_id' => (int) $unit->id, 'department_id' => $department?->id];

            $user->forceFill($after)->save();

            if ($before !== $after) {
                $user->markRolesChanged();
            }

            $this->audit->record([
                'action' => 'user.unit.change',
                'entity_type' => 'user',
                'entity_id' => $user->actorId(),
                'unit_id' => $after['unit_id'],
                'before' => $before,
                'after' => $after,
            ], $scope->user);

            return [
                'uuid' => $user->uuid,
                'unit_id' => $after['unit_id'],
                'unit_name' => $unit->displayName(),
                'department_id' => $after['department_id'],
                'department_name' => $department?->name,
            ];
        });
    }

    /**
     * A person's phone, and their rank while Vatican gives none (is_rank_from_vatican). Only the keys present change.
     * @param array{phone?: ?string, rank_id?: ?int} $changes
     */
    public function setDetails(AccessScope $scope, string $userUuid, array $changes): array
    {
        $user = User::query()->where('uuid', $userUuid)->where('is_deleted', false)->first();

        if ($user === null) {
            throw new DomainError('הקריאה לא ניתנת לביצוע.', 404);
        }

        if (!$scope->can('users.manage') || (!$scope->isSuperAdmin() && (int) $user->unit_id !== (int) $scope->user->unit_id) || !$user->detailsEditableBy($scope->user)) {
            $this->audit->denied('user.details.change', 'user', $user->actorId(), 'no_permission', $scope->user, ['unit_id' => $user->unit_id]);

            throw new DomainError('אין לך הרשאה לשנות את פרטי המשתמש', 403);
        }

        // A phone already there (Vatican's, which its nightly sync writes) stays as it is; only an empty one is filled here (2026-12-22).
        $phoneChanges = array_key_exists('phone', $changes) && (string) ($changes['phone'] ?? '') !== (string) (PhoneNumber::clean($user->phone) ?? $user->phone ?? '');

        if ($phoneChanges && trim((string) $user->phone) !== '') {
            $this->audit->denied('user.details.change', 'user', $user->actorId(), 'phone_already_set', $scope->user, ['unit_id' => $user->unit_id]);

            throw new DomainError('הטלפון כבר קיים (מ־Vatican) ואינו ניתן לעריכה; ניתן להזין טלפון רק כשהשדה ריק', 422);
        }

        $rankChanges = array_key_exists('rank_id', $changes)
            && ($changes['rank_id'] === null ? null : (int) $changes['rank_id']) !== ($user->rank_id === null ? null : (int) $user->rank_id);

        if ($rankChanges && $user->is_rank_from_vatican) {
            $this->audit->denied('user.details.change', 'user', $user->actorId(), 'is_rank_from_vatican', $scope->user, ['unit_id' => $user->unit_id]);

            throw new DomainError('הדרגה מגיעה מ־Vatican ואינה ניתנת לעריכה', 422);
        }

        return DB::transaction(function () use ($scope, $user, $changes, $rankChanges): array {
            $before = ['phone' => $user->phone, 'rank_id' => $user->rank_id === null ? null : (int) $user->rank_id];

            if (array_key_exists('phone', $changes)) {
                $user->phone = $changes['phone'];
            }

            if ($rankChanges) {
                $user->rank_id = $changes['rank_id'] === null ? null : (int) $changes['rank_id'];
                $user->is_rank_from_vatican = false;
            }

            if ($user->isDirty()) {
                $user->save();

                $this->audit->record([
                    'action' => 'user.details.change',
                    'entity_type' => 'user',
                    'entity_id' => $user->actorId(),
                    'unit_id' => $user->unit_id,
                    'before' => $before,
                    'after' => ['phone' => $user->phone, 'rank_id' => $user->rank_id === null ? null : (int) $user->rank_id],
                ], $scope->user);
            }

            $rank = $user->rank()->first();

            return [
                'uuid' => $user->uuid,
                'phone' => $user->phone,
                'rank_id' => $rank?->id,
                'rank_name' => $rank?->name,
                'is_rank_from_vatican' => (bool) $user->is_rank_from_vatican,
            ];
        });
    }

    /** @return array<int, array{id: int, name: string}> the active ranks, for the rank select */
    public function ranks(AccessScope $scope): array
    {
        if (!$scope->can('users.manage')) {
            throw new DomainError('אין לך הרשאה לצפות בדרגות', 403);
        }

        return Rank::query()->where('is_active', true)->orderBy('id')->get(['id', 'name'])
            ->map(fn (Rank $rank): array => ['id' => (int) $rank->id, 'name' => (string) $rank->name])
            ->values()
            ->all();
    }
}
