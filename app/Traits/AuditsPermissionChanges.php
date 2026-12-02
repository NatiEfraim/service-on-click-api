<?php

namespace App\Traits;

use App\Enums\BookingTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Exceptions\DomainError;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Support\Facades\Auth;

/** Audit helpers for services that grant or revoke roles. */
trait AuditsPermissionChanges
{
    protected function grantTargetOf(array $validated): ?User
    {
        return !empty($validated['uuid'])
            ? User::query()->where('uuid', $validated['uuid'])->first()
            : User::query()->where('personal_number', $validated['personal_number'] ?? null)->first();
    }

    protected function assertTargetManageable(?User $target): void
    {
        $actor = Auth::user();

        if ($target === null || $target->isManageableBy($actor)) {
            return;
        }

        app(AuditService::class)->denied('user.permissions.change', 'user', $target->actorId(), 'protected_role', $actor, ['unit_id' => $target->unit_id]);

        throw new DomainError('לא ניתן לשנות הרשאות של מנהל מערכת' . ($actor->hasRole(RoleEnum::SUPER_ADMIN->toSpatieRoleName()) ? '' : ' או של מפקד מחנה'), 403);
    }

    protected function permissionNamesOf(User $user): array
    {
        return $user->fresh()->getAllPermissions()->pluck('name')->sort()->values()->all();
    }

    protected function mobileFacing(array $names): array
    {
        return array_values(array_filter($names, function (string $name): bool {
            $parsed = PermissionEnum::parsePermissionName($name);

            return $parsed === null
                || (!$parsed['permission']->toRoleEnum()->isWebOnly() && !BookingTypeEnum::isWebOnlyId($parsed['booking_type_id']));
        }));
    }

    protected function auditPermissionChange(User $user, array $before, ?string $reason = null): void
    {
        $after = $this->permissionNamesOf($user);

        if ($before === $after) {
            return;
        }

        if ($this->mobileFacing($before) !== $this->mobileFacing($after)) {
            $user->markRolesChanged();
        }

        app(AuditService::class)->record([
            'action' => 'user.permissions.change',
            'entity_type' => 'user',
            'entity_id' => $user->actorId(),
            'unit_id' => $user->unit_id,
            'before' => ['permissions' => $before],
            'after' => ['permissions' => $after],
            'reason' => $reason,
        ], Auth::user());
    }
}
