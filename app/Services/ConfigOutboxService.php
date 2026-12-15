<?php

namespace App\Services;

use App\Domain\Sync\ExportFileNames;
use App\Domain\Sync\PayloadGuard;
use App\Enums\BookingTypeEnum;
use App\Enums\DepartmentEnum;
use App\Exceptions\DomainError;
use App\Models\Department;
use App\Models\SyncFile;
use App\Models\Unit;
use Illuminate\Support\Str;

class ConfigOutboxService
{
    public function queue(string $entity, string $op, array $payload, ?string $correlationId = null): ?SyncFile
    {
        return $this->queueMany([['entity' => $entity, 'op' => $op, ...$payload]], $correlationId);
    }

    public function queueMany(array $changes, ?string $correlationId = null): ?SyncFile
    {
        $changes = array_values(array_filter($changes, fn (array $change): bool => !BookingTypeEnum::isWebOnlyId(
            isset($change['booking_type_id']) && is_numeric($change['booking_type_id']) ? (int) $change['booking_type_id'] : null
        )));

        if ($changes === []) {
            return null;
        }

        $correlationId ??= (string) Str::uuid();
        $stamped = array_map(fn (array $change): array => [...$change, 'correlation_id' => $correlationId, 'changed_at' => now()->getTimestamp()], $changes);

        $this->assertExportable($stamped);

        $json = json_encode(['changes' => $stamped], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        $file = SyncFile::query()->create([
            'direction' => 'outbound',
            'kind' => SyncFile::KIND_SYSTEM_CONFIG,
            'file_name' => 'pending',
            'sha256' => hash('sha256', $json),
            'state' => config('app.export_json.config_channel_enabled', true) ? SyncFile::STATE_QUEUED : SyncFile::STATE_AWAITING_SUPPORT,
            'record_count' => count($stamped),
            'payload' => $json,
        ]);

        $file->update(['file_name' => ExportFileNames::systemConfigFile(now(config('app.export_json.timezone')), (int) $file->id)]);

        return $file;
    }

    /** Refuses a payload that names a unit or a department. */
    public function assertExportable(mixed $payload): void
    {
        if ($this->violations($payload) !== []) {
            throw new DomainError('הטקסט מכיל שם פנימי של יחידה או מחלקה, והשינוי הזה מועבר לאפליקציה. יש להשתמש באות של היחידה בלבד.', 422);
        }
    }

    public function violations(mixed $payload): array
    {
        return PayloadGuard::violations($payload, $this->internalNames());
    }

    public function internalNames(): array
    {
        return PayloadGuard::usableNames(
            [
                ...Unit::query()->whereNotNull('internal_name')->pluck('internal_name')->all(),
                ...Department::query()->whereNotIn('id', array_map(fn (DepartmentEnum $department): int => $department->value, DepartmentEnum::cases()))->pluck('name')->all(),
            ],
            Unit::query()->pluck('name')->all(),
        );
    }
}
