<?php

namespace App\Services;

use App\Domain\Sync\ExportFileNames;
use App\Domain\Sync\PayloadGuard;
use App\Domain\Workflow\Workflow;
use App\Enums\BookingTypeEnum;
use App\Enums\DigitalHatchFileEnum;
use App\Exceptions\DomainError;
use App\Models\ApplicationLog;
use App\Models\Booking;
use App\Models\Comment;
use App\Models\SyncConflict;
use App\Models\SyncFile;
use App\Support\AccessScope;
use App\Support\JsonTimestamp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The bucket export (exportBookingStatusJson:bucket): the booking status file, the corrected values and the config changes.
 *
 * The status file holds the bookings whose bookings.is_status_exported is false, and leaves them so: only the FTP export
 * (BookingStatusSnapshotService) turns the flag to true, so it still finds whatever the bucket export took.
 */
class BookingStatusExportService
{
    private const COMMENT_WINDOW_SECONDS = 5;

    public function __construct(
        private readonly StorageService $storageService,
        private readonly AuditService $audit,
        private readonly ConfigOutboxService $configOutbox,
    ) {
    }

    public function run(): array
    {
        if (!config('app.export_json.enabled', true)) {
            return ['enabled' => false];
        }

        $lock = Cache::lock('export-json', 300);

        if (!$lock->get()) {
            return ['enabled' => true, 'busy' => true];
        }

        try {
            return ['enabled' => true, 'status' => $this->exportStatus(), 'values' => $this->exportValues(), 'config' => $this->exportConfig()];
        } finally {
            $lock->release();
        }
    }

    public function exportStatus(): array
    {
        [$rows] = $this->waitingRows();

        if ($rows === []) {
            return ['sent' => false, 'reason' => 'no_decisions'];
        }

        $fileName = ExportFileNames::bookingStatusFile(now(config('app.export_json.timezone')), (string) config('app.export_json.booking_status_prefix'));
        $json = json_encode(['bookings' => array_values($rows)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        $file = SyncFile::query()->firstOrCreate(
            ['direction' => 'outbound', 'sha256' => hash('sha256', $fileName . "\n" . $json)],
            ['kind' => SyncFile::KIND_BOOKING_STATUS, 'file_name' => $fileName, 'state' => SyncFile::STATE_QUEUED, 'record_count' => count($rows), 'payload' => $json]
        );

        // The bookings keep waiting, so most runs build the file that is already there.
        if ($file->state === SyncFile::STATE_SENT && $this->isInBucket($file)) {
            return ['sent' => false, 'reason' => 'nothing_new'];
        }

        // Same snapshot failed before: respect back-off.
        if ($file->state === SyncFile::STATE_FAILED) {
            if ($file->next_attempt_at === null) {
                return ['sent' => false, 'reason' => 'needs_manual_retry', 'file_id' => $file->id];
            }

            if ($file->next_attempt_at->isFuture()) {
                return ['sent' => false, 'reason' => 'waiting_to_retry', 'file_id' => $file->id];
            }
        }

        $result = $this->attempt($file);

        if (!$result['sent']) {
            return $result;
        }

        SyncFile::query()
            ->where('direction', 'outbound')->where('kind', SyncFile::KIND_BOOKING_STATUS)
            ->whereIn('state', [SyncFile::STATE_QUEUED, SyncFile::STATE_FAILED])->where('id', '!=', $file->id)
            ->update(['state' => SyncFile::STATE_SUPERSEDED, 'next_attempt_at' => null]);

        return ['sent' => true, 'file_id' => $file->id];
    }

    /** Whether the bucket holds this very file: another one of the same day has the same name, and somebody may have removed it. */
    private function isInBucket(SyncFile $file): bool
    {
        try {
            return $this->storageService->bucketFileContents($file->file_name, DigitalHatchFileEnum::BOOKING_STATUS->bucketDirectory()) === $file->payload;
        } catch (\Throwable) {
            // The bucket does not answer: the attempt to write says so, and is retried.
            return false;
        }
    }

    public function exportValues(): array
    {
        $files = SyncFile::query()
            ->where('direction', 'outbound')->where('kind', SyncFile::KIND_BOOKING_VALUES)
            ->whereIn('state', [SyncFile::STATE_QUEUED, SyncFile::STATE_FAILED])
            ->orderBy('id')
            ->limit(50)
            ->get();

        $sent = 0;
        $held = [];

        foreach ($files as $file) {
            $serials = $this->serialsOf($file);
            $waiting = $file->state === SyncFile::STATE_FAILED && ($file->next_attempt_at === null || $file->next_attempt_at->isFuture());

            if ($waiting || array_intersect($serials, $held) !== []) {
                $held = [...$held, ...$serials];
                continue;
            }

            if (!$this->attempt($file)['sent']) {
                break;
            }

            $this->clearUpdatedValueFlags($file);
            $sent++;
        }

        return ['sent' => $sent];
    }

    public function exportConfig(): array
    {
        if (config('app.export_json.config_channel_enabled', true)) {
            SyncFile::query()
                ->where('direction', 'outbound')->where('kind', SyncFile::KIND_SYSTEM_CONFIG)->where('state', SyncFile::STATE_AWAITING_SUPPORT)
                ->update(['state' => SyncFile::STATE_QUEUED]);
        }

        $files = SyncFile::query()
            ->where('direction', 'outbound')->where('kind', SyncFile::KIND_SYSTEM_CONFIG)
            ->whereIn('state', [SyncFile::STATE_QUEUED, SyncFile::STATE_FAILED, SyncFile::STATE_BLOCKED])
            ->orderBy('id')
            ->limit(50)
            ->get();

        $sent = 0;

        foreach ($files as $file) {
            if ($file->state === SyncFile::STATE_FAILED && $file->next_attempt_at === null) {
                return ['sent' => $sent, 'stopped_at' => (int) $file->id, 'reason' => 'needs_manual_retry'];
            }

            if ($file->state === SyncFile::STATE_FAILED && $file->next_attempt_at->isFuture()) {
                return ['sent' => $sent, 'stopped_at' => (int) $file->id, 'reason' => 'waiting_to_retry'];
            }

            $result = $this->attempt($file);

            if (!$result['sent']) {
                return ['sent' => $sent, 'stopped_at' => (int) $file->id, 'reason' => $file->fresh()->state === SyncFile::STATE_BLOCKED ? 'blocked' : 'failed', 'error' => $result['error'] ?? ''];
            }

            $sent++;
        }

        return ['sent' => $sent];
    }

    public function attempt(SyncFile $file): array
    {
        // What leaves must not name a unit or a department.
        $leaks = $this->configOutbox->violations(json_decode((string) $file->payload, true));

        if ($leaks !== []) {
            return $this->block($file, $leaks);
        }

        $file->increment('attempts');

        try {
            $directory = trim((string) config('filesystems.folder_name.export_json.base'), '/') . '/' . config('filesystems.folder_name.export_json.' . match ($file->kind) {
                SyncFile::KIND_BOOKING_STATUS => 'booking_status',
                SyncFile::KIND_SYSTEM_CONFIG => 'system_config',
                default => 'booking_values',
            });

            $this->storageService->putJsonToBucket($file->file_name, $directory, (string) $file->payload);

            $file->update(['state' => SyncFile::STATE_SENT, 'last_error' => null, 'completed_at' => now(), 'next_attempt_at' => null]);
            $this->audit->record([
                'actor_type' => 'system', 'actor_id' => 'sync:export', 'source' => 'automation', 'action' => 'sync.outbound.sent',
                'entity_type' => 'sync_file', 'entity_id' => $file->id,
                'after' => ['file' => $file->file_name, 'records' => $file->record_count, 'attempt' => $file->attempts],
            ]);

            return ['sent' => true, 'file_id' => $file->id];
        } catch (\Throwable $e) {
            $maxAttempts = (int) config('app.export_json.max_attempts', 8);
            $delay = min(3600, 60 * (2 ** min((int) $file->attempts, 6)));
            $error = mb_substr((string) preg_replace('/\?\S+/', '?<redacted>', $e->getMessage()), 0, 500);

            $file->update([
                'state' => SyncFile::STATE_FAILED,
                'last_error' => $error,
                'next_attempt_at' => $file->attempts >= $maxAttempts ? null : now()->addSeconds($delay),
            ]);

            Log::error("BookingStatusExportService: {$file->file_name} failed (attempt {$file->attempts}): {$error}");
            $this->audit->record([
                'actor_type' => 'system', 'actor_id' => 'sync:export', 'source' => 'automation', 'action' => 'sync.outbound.failed',
                'entity_type' => 'sync_file', 'entity_id' => $file->id, 'result' => 'failed', 'reason' => $error,
            ]);

            return ['sent' => false, 'file_id' => $file->id, 'error' => $error];
        }
    }

    public function retry(AccessScope $scope, int $fileId): array
    {
        if (!$scope->can('sync.operate')) {
            $this->audit->denied('sync.outbound.retry', 'sync_file', $fileId, 'no_permission', $scope->user);

            throw new DomainError('אין לך הרשאה לשליחה חוזרת', 403);
        }

        $file = SyncFile::query()->where('direction', 'outbound')->findOrFail($fileId);

        if ($file->state === SyncFile::STATE_SENT) {
            throw new DomainError('הקובץ כבר נשלח בהצלחה', 409);
        }

        if ($file->state === SyncFile::STATE_SUPERSEDED) {
            throw new DomainError('הקובץ הוחלף בקובץ עדכני יותר', 409);
        }

        if ($file->state === SyncFile::STATE_AWAITING_SUPPORT && !config('app.export_json.config_channel_enabled', true)) {
            throw new DomainError('ערוץ ההגדרות כבוי', 409);
        }

        $this->audit->record(['action' => 'sync.outbound.manual_retry', 'entity_type' => 'sync_file', 'entity_id' => $fileId], $scope->user);

        return $this->attempt($file);
    }

    private function block(SyncFile $file, array $leaks): array
    {
        $error = 'internal name in ' . implode(', ', array_slice($leaks, 0, 5));

        if ($file->state !== SyncFile::STATE_BLOCKED) {
            $file->update(['state' => SyncFile::STATE_BLOCKED, 'last_error' => $error, 'next_attempt_at' => null]);

            Log::warning("BookingStatusExportService: {$file->file_name} is blocked: {$error}");
            $this->audit->record([
                'actor_type' => 'system', 'actor_id' => 'sync:export', 'source' => 'automation', 'action' => 'sync.outbound.blocked',
                'entity_type' => 'sync_file', 'entity_id' => $file->id, 'result' => 'denied', 'reason' => $error,
            ]);
        }

        return ['sent' => false, 'file_id' => $file->id, 'error' => $error];
    }

    /**
     * The bookings whose status waits (is_status_exported false), for the bucket export and the FTP export alike. One with an
     * open sync conflict is left out until a person settles it.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, int>} the rows of the file by serial number, and the version of each booking by id
     */
    public function waitingRows(?int $bookingTypeId = null, ?int $statusId = null): array
    {
        $rows = [];
        $waiting = [];

        // Only the booking types of the mobile app - ICT and ביטחון מידע bookings never go out. Allowing exactly the
        // nine (rather than excluding the web-only ones) means a web-only type added later can never slip in.
        Booking::query()
            ->whereNotNull('serial_number')
            ->where('is_status_exported', false)
            ->whereIn('booking_type_id', BookingTypeEnum::mobileSyncedIds())
            ->when($bookingTypeId !== null, fn ($q) => $q->where('booking_type_id', $bookingTypeId))
            ->when($statusId !== null, fn ($q) => $q->where('status_id', $statusId))
            ->whereDoesntHave('syncConflicts', fn ($conflicts) => $conflicts->where('state', SyncConflict::STATE_OPEN))
            ->orderBy('id')
            ->chunkById(2000, function ($bookings) use (&$rows, &$waiting): void {
                $rows = array_replace($rows, $this->statusRows($bookings));

                foreach ($bookings as $booking) {
                    $waiting[$booking->id] = (int) $booking->version;
                }
            });

        return [$rows, $waiting];
    }

    public function statusRows($bookings): array
    {
        $decisions = $this->decisions($bookings->modelKeys());
        $comments = $this->decisionComments($decisions);
        // Read once per run, not once per booking: two queries.
        $internalNames = $this->configOutbox->internalNames();
        $rows = [];
        $dropped = 0;

        foreach ($bookings as $booking) {
            $comment = $this->exportableComment($comments[$booking->id] ?? null, $internalNames, $dropped);

            $rows[(int) $booking->serial_number] = [
                'serial_number' => (int) $booking->serial_number,
                'status_id' => (int) $booking->status_id,
                'personal_id' => isset($decisions[$booking->id]['personal_id']) ? preg_replace('/\D/', '', $decisions[$booking->id]['personal_id']) : null,
                'comment' => $comment,
                'updated_at' => JsonTimestamp::format($booking->statusSince()),
            ];
        }

        if ($dropped > 0) {
            Log::warning("BookingStatusExportService: {$dropped} comment(s) left out of the booking status file - they name a unit or a department, which must not reach the mobile app.");
        }

        return $rows;
    }

    private function decisions(array $bookingIds): array
    {
        $decisions = [];

        $logs = ApplicationLog::query()
            ->whereIn('booking_id', $bookingIds)
            ->whereIn('source', ['internal', 'system'])
            ->with('user:id,personal_id')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['id', 'booking_id', 'user_id', 'created_at']);

        foreach ($logs as $log) {
            $decisions[$log->booking_id] ??= [
                'personal_id' => $log->user?->personal_id,
                'user_id' => $log->user_id === null ? null : (int) $log->user_id,
                'at' => $log->created_at === null ? null : Carbon::parse($log->created_at),
            ];
        }

        return $decisions;
    }

    private function decisionComments(array $decisions): array
    {
        $withAuthor = array_filter($decisions, fn (array $decision): bool => $decision['user_id'] !== null && $decision['at'] !== null);

        if ($withAuthor === []) {
            return [];
        }

        $comments = [];

        $rows = Comment::query()->toBase()
            ->whereIn('booking_id', array_keys($withAuthor))
            ->orderBy('id')
            ->get(['booking_id', 'user_id', 'comment', 'created_at']);

        foreach ($rows as $row) {
            $decision = $withAuthor[(int) $row->booking_id] ?? null;

            if ($decision === null || (int) $row->user_id !== $decision['user_id']) {
                continue;
            }

            if (Carbon::parse($row->created_at)->gte($decision['at']->copy()->subSeconds(self::COMMENT_WINDOW_SECONDS))) {
                $comments[(int) $row->booking_id] = (string) $row->comment;
            }
        }

        return $comments;
    }

    private function exportableComment(?string $comment, array $internalNames, int &$dropped): ?string
    {
        $comment = Workflow::sanitizeComment($comment);

        if ($comment === null) {
            return null;
        }

        if (PayloadGuard::violations($comment, $internalNames) !== []) {
            $dropped++;

            return null;
        }

        return $comment;
    }

    private function serialsOf(SyncFile $file): array
    {
        return array_values(array_unique(array_column(json_decode((string) $file->payload, true)['changes'] ?? [], 'serial_number')));
    }

    private function clearUpdatedValueFlags(SyncFile $file): void
    {
        $serials = $this->serialsOf($file);

        $stillQueued = SyncFile::query()
            ->where('direction', 'outbound')->where('kind', SyncFile::KIND_BOOKING_VALUES)
            ->whereIn('state', [SyncFile::STATE_QUEUED, SyncFile::STATE_FAILED])
            ->get(['payload'])
            ->flatMap(fn (SyncFile $queued): array => $this->serialsOf($queued))
            ->all();

        $done = array_values(array_diff($serials, $stillQueued));

        if ($done !== []) {
            Booking::query()->whereIn('serial_number', $done)->toBase()->update(['is_updated_value' => false]);
        }
    }
}
