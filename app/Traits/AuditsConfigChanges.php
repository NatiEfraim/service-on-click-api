<?php

namespace App\Traits;

use App\Exceptions\DomainError;
use App\Services\AuditService;
use App\Services\ConfigOutboxService;
use Illuminate\Support\Facades\Auth;

trait AuditsConfigChanges
{
    protected function auditConfigChange(
        string $action,
        string $entityType,
        mixed $entityId,
        array $before,
        array $after,
        ?int $unitId = null,
        ?int $bookingTypeId = null,
    ): void {
        if ($before === $after) {
            return;
        }

        app(AuditService::class)->record([
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'unit_id' => $unitId,
            'booking_type_id' => $bookingTypeId,
            'before' => $before,
            'after' => $after,
        ], Auth::user());
    }

    protected function queueConfigChange(string $entity, string $op, array $payload): void
    {
        app(ConfigOutboxService::class)->queue($entity, $op, $payload);
    }

    protected function queueConfigChanges(array $changes): void
    {
        if ($changes !== []) {
            app(ConfigOutboxService::class)->queueMany($changes);
        }
    }
}
