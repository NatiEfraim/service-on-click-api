<?php

namespace App\Services;

use App\Domain\Sync\ExportFileNames;
use App\Enums\BookingTypeEnum;
use App\Enums\DigitalHatchFileEnum;
use App\Enums\SystemReferenceEnum;
use App\Models\SystemReference;
use App\Traits\GuardsDigitalHatchRuns;
use App\Traits\HatchExportable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The system references file (r2b): the settings whose system_references.is_exported is false, each with its whole value.
 *
 *   export()          to the FTP (exportSysRefJson:ftp), and then their flag turns true
 *   exportToBucket()  to the bucket (exportSysRefJson:bucket); the flag stays false, so the FTP export still finds them
 *
 * A change to a field of the file turns the flag back to false (MarksExportedRows).
 */
class SystemReferencesExportService
{
    use GuardsDigitalHatchRuns, HatchExportable;

    public function __construct(private readonly StorageService $storageService)
    {
    }

    public function export(bool $force = false): array
    {
        return $this->locked('send-system-references', function () use ($force): array {
            $waiting = [];
            $errors = [];

            try {
                $built = $this->run($waiting, forFtp: true);
            } catch (\Throwable $e) {
                Log::error('SystemReferencesExportService: could not build system references file: ' . $e->getMessage());

                return ['destination' => $this->exportDestination(), 'built' => ['written' => false, 'reason' => 'error'], 'file' => null, 'marked' => 0, 'errors' => [$e->getMessage()]];
            }

            $sentFile = null;

            if (($built['written'] ?? false) || ($built['reason'] ?? '') === 'unchanged') {
                try {
                    $this->send($built['bucket_key'], $force);
                    $sentFile = $built['file'];
                } catch (\Throwable $e) {
                    Log::error('SystemReferencesExportService: could not send system references file: ' . $e->getMessage());
                    $errors[] = $e->getMessage();
                }
            }

            $marked = $errors === [] ? SystemReference::markExported($waiting) : 0;

            return ['destination' => $this->exportDestination(), 'built' => $built, 'file' => $sentFile, 'marked' => $marked, 'errors' => $errors];
        });
    }

    public function exportToBucket(): array
    {
        if (!config('app.export_json.enabled', true)) {
            return ['skipped' => 'export_json_disabled'];
        }

        $lock = Cache::lock('digital-hatch:send-system-references', 600);

        if (!$lock->get()) {
            Log::info('Digital hatch system references export to the bucket skipped: another run is working.');

            return ['skipped' => 'busy'];
        }

        try {
            return ['built' => $this->run(), 'errors' => []];
        } catch (\Throwable $e) {
            Log::error('SystemReferencesExportService: could not build system references file for bucket: ' . $e->getMessage());

            return ['built' => ['written' => false, 'reason' => 'error'], 'errors' => [$e->getMessage()]];
        } finally {
            $lock->release();
        }
    }

    /** Writes the day's file: for the bucket the settings waiting now, for the FTP those beside the ones it already sent today. */
    public function run(array &$waiting = [], bool $forFtp = false): array
    {
        $rows = $this->payload($waiting);

        if ($rows === []) {
            return ['written' => false, 'reason' => 'nothing_waiting'];
        }

        $fileName = ExportFileNames::systemReferencesFile(now(config('app.export_json.timezone')), DigitalHatchFileEnum::SYSTEM_REFERENCES->fileNamePrefix());
        $directory = $forFtp ? DigitalHatchFileEnum::SYSTEM_REFERENCES->ftpBucketDirectory() : DigitalHatchFileEnum::SYSTEM_REFERENCES->bucketDirectory();
        $existing = $forFtp ? $this->sentToday($fileName, $directory) : null;

        $inFile = [];
        foreach ((json_decode((string) $existing, true)['system_references'] ?? []) as $row) {
            if (is_array($row) && isset($row['booking_type_id'], $row['name'])) {
                $unitKey = $row['unit_id'] ?? 0;
                $inFile[$row['booking_type_id'] . '_' . $unitKey . '_' . $row['name']] = $row;
            }
        }

        // A record updated again replaces its row.
        foreach ($rows as $row) {
            $unitKey = $row['unit_id'] ?? 0;
            $inFile[$row['booking_type_id'] . '_' . $unitKey . '_' . $row['name']] = $row;
        }

        $refs = array_values($inFile);
        usort($refs, fn (array $a, array $b): int => $a['booking_type_id'] <=> $b['booking_type_id'] ?: strcmp($a['name'], $b['name']));

        $json = json_encode(['system_references' => $refs], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $result = ['file' => $fileName, 'records' => count($rows), 'in_file' => count($refs)];

        if ($existing === $json) {
            return ['written' => false, ...$result, 'reason' => 'unchanged', 'bucket_key' => $this->storageService->buildBucketKey($directory, $fileName)];
        }

        $bucketKey = $this->storageService->putJsonToBucket($fileName, $directory, $json);
        $this->noteBucketWrite($fileName, $json);

        return ['written' => true, 'bucket_key' => $bucketKey, ...$result];
    }

    public function payload(array &$waiting = []): array
    {
        $records = SystemReference::query()
            ->where('is_exported', false)
            // Only the booking types of the mobile app - ICT and ביטחון מידע references stay here.
            ->whereIn('booking_type_id', BookingTypeEnum::mobileSyncedIds())
            ->get(['id', 'booking_type_id', 'unit_id', 'name', 'value', 'updated_at']);

        if ($records->isEmpty()) {
            $waiting = [];

            return [];
        }

        $typeIds = $records->pluck('booking_type_id')->unique()->values()->all();
        $keysByType = [];
        foreach (
            SystemReference::query()
                ->whereIn('booking_type_id', $typeIds)
                ->get(['id', 'booking_type_id', 'value']) as $r
        ) {
            foreach (array_keys($r->decodedValue()) as $key) {
                $keysByType[(int) $r->booking_type_id][$key] = true;
            }
        }

        $rows = [];
        $waiting = [];

        foreach ($records as $record) {
            $typeId = (int) $record->booking_type_id;
            $isRestrictionDates = SystemReferenceEnum::isRestrictionDatesReference($typeId, (int) $record->id);

            $ownValue = $isRestrictionDates
                ? ['dates' => SystemReferenceEnum::getBookingRestrictionDates($typeId)]
                : $record->decodedValue();

            $allKeys = array_keys($keysByType[$typeId] ?? []);
            $value = array_merge(array_fill_keys($allKeys, null), $ownValue);

            $rows[] = [
                'booking_type_id' => $typeId,
                'unit_id' => $record->unit_id !== null ? (int) $record->unit_id : null,
                'id' => (int) $record->id,
                'name' => (string) $record->name,
                'value' => $value,
            ];
            $waiting[$record->id] = $record->getRawOriginal('updated_at');
        }

        usort($rows, fn (array $a, array $b): int => $a['booking_type_id'] <=> $b['booking_type_id'] ?: strcmp($a['name'], $b['name']));

        return $rows;
    }
}
