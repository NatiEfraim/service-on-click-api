<?php

namespace App\Services;

use App\Domain\Sync\ExportFileNames;
use App\Enums\DigitalHatchFileEnum;
use App\Models\Booking;
use App\Traits\GuardsDigitalHatchRuns;
use App\Traits\HatchExportable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * The booking status file to the FTP (exportBookingStatusJson:ftp): the bookings whose bookings.is_status_exported is
 * false, and then their flag turns true. The bucket export of the same rows is BookingStatusExportService. A new status
 * turns the flag back to false, together with the booking's version (BookingStatusRecorder).
 */
class BookingStatusSnapshotService
{
    use GuardsDigitalHatchRuns, HatchExportable;

    public function __construct(
        private readonly StorageService $storageService,
        private readonly BookingStatusExportService $statusExport,
    ) {
    }

    public function export(bool $force = false, ?int $bookingTypeId = null, ?int $statusId = null): array
    {
        return $this->locked('send-booking-status', function () use ($force, $bookingTypeId, $statusId): array {
            $waiting = [];
            $errors = [];

            try {
                $built = $this->run($waiting, $bookingTypeId, $statusId);
            } catch (\Throwable $e) {
                Log::error('BookingStatusSnapshotService: could not build booking status file: ' . $e->getMessage());

                return ['destination' => $this->exportDestination(), 'built' => ['written' => false, 'reason' => 'error'], 'file' => null, 'marked' => 0, 'errors' => [$e->getMessage()]];
            }

            $sentFile = null;

            if (($built['written'] ?? false) || ($built['reason'] ?? '') === 'unchanged') {
                try {
                    $this->send($built['bucket_key'], $force);
                    $sentFile = $built['file'];
                } catch (\Throwable $e) {
                    Log::error('BookingStatusSnapshotService: could not send booking status file: ' . $e->getMessage());
                    $errors[] = $e->getMessage();
                }
            } elseif ($built['reason'] === 'nothing_waiting') {
                $directory = DigitalHatchFileEnum::BOOKING_STATUS->ftpBucketDirectory();
                $files = $this->storageService->listJsonFilesInBucket(DigitalHatchFileEnum::BOOKING_STATUS->fileNamePrefix(), $directory);

                if ($files !== []) {
                    $newestFileName = end($files);
                    $newestKey = $this->storageService->buildBucketKey($directory, $newestFileName);
                    $bucketContent = $this->storageService->bucketFileContents($newestFileName, $directory);
                    $ftpPath = rtrim((string) config('services.digital-hatch.red_to_black_ftp_path'), '/') . '/' . $newestFileName;

                    try {
                        $ftpContent = Storage::disk('digital-hatch')->exists($ftpPath)
                            ? Storage::disk('digital-hatch')->get($ftpPath)
                            : null;
                    } catch (\Throwable) {
                        $ftpContent = null;
                    }

                    if ($bucketContent !== $ftpContent) {
                        try {
                            $this->send($newestKey, $force);
                            $sentFile = $newestFileName;
                        } catch (\Throwable $e) {
                            Log::error('BookingStatusSnapshotService: could not send booking status file: ' . $e->getMessage());
                            $errors[] = $e->getMessage();
                        }
                    }
                }
            }

            $marked = $errors === [] ? $this->markExported($waiting) : 0;

            return ['destination' => $this->exportDestination(), 'built' => $built, 'file' => $sentFile, 'marked' => $marked, 'errors' => $errors];
        });
    }

    /** Writes the day's file: the bookings waiting now, beside the ones the FTP export already sent today. */
    public function run(array &$waiting = [], ?int $bookingTypeId = null, ?int $statusId = null): array
    {
        [$rows, $waiting] = $this->statusExport->waitingRows($bookingTypeId, $statusId);

        if ($rows === []) {
            return ['written' => false, 'reason' => 'nothing_waiting'];
        }

        $fileName = ExportFileNames::bookingStatusFile(now(config('app.export_json.timezone')), (string) config('app.export_json.booking_status_prefix'));
        $directory = DigitalHatchFileEnum::BOOKING_STATUS->ftpBucketDirectory();
        $existing = $this->sentToday($fileName, $directory);

        $inFile = [];
        foreach ((json_decode((string) $existing, true)['bookings'] ?? []) as $row) {
            if (is_array($row) && isset($row['serial_number'])) {
                $inFile[(int) $row['serial_number']] = $row + ['comment' => null];
            }
        }

        foreach ($rows as $serial => $row) {
            $inFile[$serial] = $row;
        }

        $json = json_encode(['bookings' => array_values($inFile)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $result = ['file' => $fileName, 'bookings' => count($rows), 'in_file' => count($inFile)];

        if ($existing === $json) {
            return ['written' => false, ...$result, 'reason' => 'unchanged', 'bucket_key' => $this->storageService->buildBucketKey($directory, $fileName)];
        }

        $bucketKey = $this->storageService->putJsonToBucket($fileName, $directory, $json);
        $this->noteBucketWrite($fileName, $json);

        return ['written' => true, 'bucket_key' => $bucketKey, ...$result];
    }

    private function markExported(array $waiting): int
    {
        $idsByVersion = [];

        foreach ($waiting as $id => $version) {
            $idsByVersion[$version][] = $id;
        }

        $marked = 0;

        foreach ($idsByVersion as $version => $ids) {
            foreach (array_chunk($ids, 2000) as $chunk) {
                $marked += Booking::query()->whereIn('id', $chunk)->where('version', $version)->toBase()->update(['is_status_exported' => true]);
            }
        }

        return $marked;
    }
}
