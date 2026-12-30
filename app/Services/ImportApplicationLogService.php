<?php

namespace App\Services;

use App\Domain\Workflow\Workflow;
use App\Enums\ActionTypeEnum;
use App\Enums\JsonModelTypeEnum;
use App\Enums\StatusBookingEnum;
use App\Jobs\ImportApplicationLogJsonChunkJob;
use App\Models\ApplicationLog;
use App\Models\Booking;
use App\Models\User;
use App\Models\ViceApproverHasBooking;
use App\Support\JsonTimestamp;
use App\Traits\ReadsImportJsonFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ImportApplicationLogService
{
    use ReadsImportJsonFiles;

    public function __construct(
        private readonly StorageService $storageService,
        private readonly UserService $userService,
    ) {
    }

    protected function jsonModelType(): JsonModelTypeEnum
    {
        return JsonModelTypeEnum::APPLICATION_LOG;
    }

    protected function chunkSize(): int
    {
        return max(1, (int) config('app.import_json.application_log_chunk_size', 500));
    }

    protected function makeChunkJob(array $rows, int $chunkIndex): object
    {
        return new ImportApplicationLogJsonChunkJob($rows, $chunkIndex);
    }

    protected function pendingReason(array $stats, string $directory): ?string
    {
        $waiting = (int) ($stats['booking_not_found'] ?? 0);

        return $waiting === 0
            ? null
            : "{$waiting} logs have no booking saved yet: import the bookings first and run this again (the logs whose booking is saved were saved; the file stays in {$directory})";
    }

    public function importChunk(array $logsChunk, int $chunkIndex): array
    {
        $stats = ['created' => 0, 'already_saved' => 0, 'skipped' => 0, 'booking_not_found' => 0];

        $valid = [];

        foreach ($logsChunk as $index => $logData) {
            $row = $this->prepareRow($logData);

            if (is_string($row)) {
                Log::warning("ImportApplicationLogService: chunk {$chunkIndex} row {$index} skipped: {$row}.");
                $stats['skipped']++;
                continue;
            }

            $valid[$index] = $row;
        }

        $bookings = Booking::whereIn('serial_number', array_values(array_unique(array_column($valid, 'serial_number'))))
            ->get(['id', 'serial_number', 'unit_id', 'status_id', 'booking_type_id'])
            ->keyBy('serial_number');

        $unitIdByPersonalId = [];

        foreach ($valid as $row) {
            if ($bookings->has($row['serial_number'])) {
                $unitIdByPersonalId[$row['personal_id']] ??= $bookings->get($row['serial_number'])->unit_id;
            }
        }

        $userIds = $this->userService->idsByPersonalId($unitIdByPersonalId);
        $savedKeys = $this->savedLogKeys($bookings->pluck('id')->all());

        $inserts = [];
        $answers = [];

        foreach ($valid as $index => $row) {
            $booking = $bookings->get($row['serial_number']);

            if ($booking === null) {
                Log::warning("ImportApplicationLogService: chunk {$chunkIndex} row {$index}: booking {$row['serial_number']} is not saved (yet).");
                $stats['booking_not_found']++;
                continue;
            }

            $userId = $userIds[$row['personal_id']];
            $key = $this->logKey($booking->id, $row['action_type_id'], $userId, $row['created_at']->getTimestamp());

            if (isset($savedKeys[$key])) {
                $stats['already_saved']++;
                continue;
            }

            $savedKeys[$key] = true;
            $timestamp = $row['created_at']->format('Y-m-d H:i:s');

            $inserts[] = [
                'booking_id' => $booking->id,
                'action_type_id' => $row['action_type_id'],
                'status_id' => $row['status_id'],
                'source' => 'external',
                'user_id' => $userId,
                'is_exported' => true,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];

            if ($row['status_id'] !== null) {
                $answers[] = ['booking' => $booking, 'user_id' => $userId, 'status' => StatusBookingEnum::from($row['status_id']), 'answered_at' => $row['created_at']];
            }
        }

        if ($inserts !== []) {
            DB::transaction(function () use ($inserts, $answers): void {
                ApplicationLog::insert($inserts);
                $this->rememberViceApprovers($answers);
            });
        }

        foreach ($bookings->filter(fn (Booking $booking): bool => $booking->remembersItsStation()) as $booking) {
            DB::transaction(fn () => Booking::query()->lockForUpdate()->find($booking->id)?->keepFurtherStation());
        }

        $stats['created'] = count($inserts);

        Log::info("ImportApplicationLogService: chunk {$chunkIndex} done - " . count($logsChunk) . " rows: {$stats['created']} created, {$stats['already_saved']} already saved, "
            . "{$stats['skipped']} skipped, {$stats['booking_not_found']} without a saved booking.");

        return $stats;
    }

    private function rememberViceApprovers(array $answers): void
    {
        $answers = array_filter($answers, fn (array $answer): bool => $answer['status']->isAnswerOfViceApprover());
        $users = User::query()->whereKey(array_values(array_unique(array_column($answers, 'user_id'))))->get()->keyBy('id');

        foreach ($answers as $answer) {
            $permissionNames = $users->get($answer['user_id'])?->workflowPermissionNames() ?? [];
            $approved = Workflow::viceApproverAnswer($answer['status'], $permissionNames, (int) $answer['booking']->booking_type_id);

            if ($approved !== null) {
                ViceApproverHasBooking::remember($answer['booking']->id, $answer['user_id'], $approved, $answer['answered_at']);
            }
        }
    }

    private function prepareRow(mixed $logData): array|string
    {
        if (!is_array($logData)) {
            return 'row is not an object';
        }

        if (!is_numeric($logData['serial_number'] ?? null) || (int) $logData['serial_number'] <= 0) {
            return 'missing or invalid serial_number';
        }

        if (!is_numeric($logData['action_type_id'] ?? null) || !ActionTypeEnum::tryFrom((int) $logData['action_type_id'])) {
            return 'missing or unknown action_type_id ' . json_encode($logData['action_type_id'] ?? null);
        }

        $personalId = UserService::normalizePersonalId($logData['personal_id'] ?? null);

        if ($personalId === null) {
            return 'missing or invalid personal_id';
        }

        $createdAt = JsonTimestamp::parse($logData['created_at'] ?? null);

        if ($createdAt === null) {
            return 'missing or invalid created_at ' . json_encode($logData['created_at'] ?? null);
        }

        $statusId = is_numeric($logData['status_id'] ?? null) && StatusBookingEnum::tryFrom((int) $logData['status_id']) !== null
            ? (int) $logData['status_id']
            : null;

        return [
            'serial_number' => (int) $logData['serial_number'],
            'action_type_id' => (int) $logData['action_type_id'],
            'status_id' => $statusId,
            'personal_id' => $personalId,
            'created_at' => $createdAt,
        ];
    }

    private function savedLogKeys(array $bookingIds): array
    {
        if ($bookingIds === []) {
            return [];
        }

        $keys = [];

        foreach (ApplicationLog::whereIn('booking_id', $bookingIds)->get(['booking_id', 'action_type_id', 'user_id', 'created_at']) as $log) {
            $keys[$this->logKey($log->booking_id, $log->action_type_id, $log->user_id, $log->created_at->getTimestamp())] = true;
        }

        return $keys;
    }

    private function logKey(int $bookingId, int $actionTypeId, int $userId, int $timestamp): string
    {
        return "{$bookingId}|{$actionTypeId}|{$userId}|{$timestamp}";
    }
}
