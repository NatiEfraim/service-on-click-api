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
    public function __construct(
        private readonly AuditService $audit,
        private readonly OpenBookingCancellationService $openBookings,
        private readonly UserService $users,
    ) {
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

        if ($user->hasUnitFromVatican() && (int) $user->unit_id !== $unitId) {
            $this->audit->denied('user.unit.change', 'user', $user->actorId(), 'unit_from_vatican', $scope->user, ['unit_id' => $user->unit_id]);

            throw new DomainError('היחידה מגיעה מ־Vatican ואינה ניתנת לעריכה', 422);
        }

        $unit = Unit::query()->where('id', $unitId)->where('is_deleted', false)->first()
            ?? throw new DomainError('היחידה אינה קיימת', 422);

        if ((int) $user->unit_id !== (int) $unit->id && ($refusal = $unit->refusalForPeople()) !== null) {
            $this->audit->denied('user.unit.change', 'user', $user->actorId(), 'unit_not_ready', $scope->user, ['unit_id' => $user->unit_id]);

            throw new DomainError($refusal, 422);
        }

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
            $fromUnitId = $user->unit_id === null ? null : (int) $user->unit_id;
            $before = ['unit_id' => (int) $user->unit_id, 'department_id' => $user->department_id === null ? null : (int) $user->department_id];
            $after = ['unit_id' => (int) $unit->id, 'department_id' => $department?->id];
            $moved = $fromUnitId !== null && $fromUnitId !== $after['unit_id'];
            $permissions = fn (): array => $user->getDirectPermissions()->pluck('name')->sort()->values()->all();
            $had = $permissions();

            $user->forceFill($after)->save();

            if ($before !== $after) {
                $user->markRolesChanged();
            }

            $canceled = $moved ? $this->openBookings->cancelOfWhoMoved($user, $unit) : [];

            if ($fromUnitId !== $after['unit_id']) {
                $this->users->moveRequesterPermissions($user, $fromUnitId);
            }

            $has = $permissions();

            $this->audit->record([
                'action' => 'user.unit.change',
                'entity_type' => 'user',
                'entity_id' => $user->actorId(),
                'unit_id' => $after['unit_id'],
                'before' => $had === $has ? $before : $before + ['permissions' => $had],
                'after' => $after + ($had === $has ? [] : ['permissions' => $has]) + ($canceled === [] ? [] : ['canceled_bookings' => $canceled]),
            ], $scope->user);

            return [
                'uuid' => $user->uuid,
                'unit_id' => $after['unit_id'],
                'unit_name' => $unit->displayName(),
                'department_id' => $after['department_id'],
                'department_name' => $department?->name,
                'canceled_bookings' => count($canceled),
            ];
        });
    }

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

        $idNumberChanges = array_key_exists('personal_id', $changes) && (string) $changes['personal_id'] !== (string) $user->personal_id;

        if ($idNumberChanges && filled($user->personal_id)) {
            $this->audit->denied('user.details.change', 'user', $user->actorId(), 'id_number_already_set', $scope->user, ['unit_id' => $user->unit_id]);

            throw new DomainError('תעודת הזהות כבר קיימת ואינה ניתנת לעריכה; ניתן להזין אותה רק כשהשדה ריק', 422);
        }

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

        return DB::transaction(function () use ($scope, $user, $changes, $idNumberChanges, $rankChanges): array {
            $details = fn (): array => [
                ...($idNumberChanges ? ['personal_id' => $user->personal_id] : []),
                'phone' => $user->phone,
                'rank_id' => $user->rank_id === null ? null : (int) $user->rank_id,
            ];
            $before = $details();

            if ($idNumberChanges) {
                $user->personal_id = $changes['personal_id'];
            }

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
                    'after' => $details(),
                ], $scope->user);
            }

            $rank = $user->rank()->first();

            return [
                'uuid' => $user->uuid,
                'personal_id' => $user->personal_id,
                'phone' => $user->phone,
                'rank_id' => $rank?->id,
                'rank_name' => $rank?->name,
                'is_rank_from_vatican' => (bool) $user->is_rank_from_vatican,
            ];
        });
    }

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
