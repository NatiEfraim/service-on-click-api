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

/** Queues config changes as one {"changes":[...]} file per request; BookingStatusExportService sends them oldest-first. Payloads may not name a unit or department (PayloadGuard). */
class ConfigOutboxService
{
    /**
     * Queues one change; null when it concerns a web-only booking type (the mobile app does not know it, nothing is sent).
     * @param array<string, mixed> $payload everything except entity, op, correlation_id and changed_at
     * @throws DomainError 422 when the change names a unit or a department
     */
    public function queue(string $entity, string $op, array $payload, ?string $correlationId = null): ?SyncFile
    {
        return $this->queueMany([['entity' => $entity, 'op' => $op, ...$payload]], $correlationId);
    }

    /**
     * Queues several changes of one request as one file, in order; changes of web-only booking types are dropped, and null is returned when
     * nothing is left to send.
     * @param array<int, array<string, mixed>> $changes each with entity and op
     */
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
            // The final name carries the id (the change order), known only now.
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

    /** @return string[] where the payload holds something that must not leave */
    public function violations(mixed $payload): array
    {
        return PayloadGuard::violations($payload, $this->internalNames());
    }

    /** @return string[] unit display names and department names (except the six shared with the mobile app), which the mobile app must never be told */
    public function internalNames(): array
    {
        return PayloadGuard::usableNames(
            [
                ...Unit::query()->whereNotNull('internal_name')->pluck('internal_name')->all(),
                // The רמ"ד תו"ב departments (DepartmentEnum) are shared with the mobile app - their names are its option names.
                ...Department::query()->whereNotIn('id', array_map(fn (DepartmentEnum $department): int => $department->value, DepartmentEnum::cases()))->pluck('name')->all(),
            ],
            Unit::query()->pluck('name')->all(),
        );
    }
}
