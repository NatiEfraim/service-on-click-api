<?php

namespace App\Services;

use App\Domain\Org\DepartmentRules;
use App\Exceptions\DomainError;
use App\Models\Department;
use App\Models\Unit;
use App\Models\User;
use App\Support\AccessScope;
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

        if (!$user->isManageableBy($scope->user)) {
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

        if (!$user->isManageableBy($scope->user)) {
            $this->audit->denied('user.unit.change', 'user', $user->actorId(), 'protected_role', $scope->user, ['unit_id' => $user->unit_id]);

            throw new DomainError('אין לך הרשאה לשנות שיוך של משתמש זה', 403);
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
}
