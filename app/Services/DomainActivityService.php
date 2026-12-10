<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\User;
use App\Support\AccessScope;
use Spatie\Permission\Models\Permission;

class DomainActivityService
{
    private const VIEW = 'dashboard.view';

    private const ACTIONS = ['booking.status_change', 'booking.values.update'];

    private const VIEW_EVERY_MINUTES = 5;

    private const ROLES = ['approver', 'vice_approver'];

    public function __construct(private readonly AuditService $audit)
    {
    }

    public function recordView(AccessScope $scope, array $typeIds): void
    {
        if ($scope->isSuperAdmin() || $scope->isCommander()) {
            return;
        }

        $actorId = $scope->user->actorId();

        foreach ($typeIds as $typeId) {
            $recent = AuditLog::query()
                ->where('action', self::VIEW)
                ->where('actor_id', $actorId)
                ->where('booking_type_id', $typeId)
                ->where('occurred_at', '>=', now()->subMinutes(self::VIEW_EVERY_MINUTES))
                ->exists();

            if (! $recent) {
                $this->audit->record([
                    'action' => self::VIEW,
                    'entity_type' => 'booking_type',
                    'entity_id' => $typeId,
                    'booking_type_id' => $typeId,
                    'unit_id' => $scope->user->unit_id,
                ], $scope->user);
            }
        }
    }

    public function lastActivity(AccessScope $scope, int $typeId): ?array
    {
        if ($scope->isSuperAdmin() || ! $scope->isCommander()) {
            return null;
        }

        $result = [];

        foreach (self::ROLES as $role) {
            // A type without the role has no such permission (the תקשוב and ביטחון מידע types have no approver, the
            // barber no vice approver), and Spatie throws on a permission that does not exist.
            if (!Permission::query()->where('name', "{$role}_{$typeId}")->exists()) {
                $result[$role] = ['last_view' => null, 'last_action' => null];
                continue;
            }

            $actorIds = User::permission("{$role}_{$typeId}")
                ->where('unit_id', $scope->user->unit_id)
                ->get()
                ->map(fn (User $user): ?string => $user->actorId())
                ->filter()
                ->values()
                ->all();

            if ($actorIds === []) {
                $result[$role] = ['last_view' => null, 'last_action' => null];
                continue;
            }

            $base = fn () => AuditLog::query()
                ->where('booking_type_id', $typeId)
                ->whereIn('actor_id', $actorIds)
                ->where('result', 'success')
                ->orderByDesc('occurred_at');

            $view = $base()->where('action', self::VIEW)->first();
            $action = $base()->whereIn('action', self::ACTIONS)->first();

            $result[$role] = [
                'last_view' => $view ? ['name' => $view->actor_name, 'at' => $view->occurred_at] : null,
                'last_action' => $action ? [
                    'name' => $action->actor_name,
                    'at' => $action->occurred_at,
                    'action' => $action->action,
                    'serial' => $action->booking_serial,
                    'uuid' => $action->booking_serial !== null
                        ? Booking::query()->where('serial_number', $action->booking_serial)->value('uuid')
                        : null,
                    'status_id' => $action->after['status_id'] ?? null,
                ] : null,
            ];
        }

        return $result;
    }
}
