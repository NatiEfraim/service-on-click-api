<?php

namespace App\Services;

use App\Enums\DigitalHatchFileEnum;
use App\Traits\GuardsDigitalHatchRuns;
use App\Traits\HatchImportable;
use Illuminate\Support\Facades\Log;

class DigitalHatchService
{
    use GuardsDigitalHatchRuns, HatchImportable;

    public function importBookings(bool $force = false, bool $sync = false): bool
    {
        return $this->lockedRun('import-bookings', fn () => $this->fetchAndImport(
            DigitalHatchFileEnum::EXPORT_BOOKINGS, app(ImportBookingService::class), $force, $sync,
        ));
    }

    public function importApplicationLogs(bool $force = false, bool $sync = false): bool
    {
        return $this->lockedRun('import-application-logs', fn () => $this->fetchAndImport(
            DigitalHatchFileEnum::APPLICATION_LOGS, app(ImportApplicationLogService::class), $force, $sync,
        ));
    }

    public function importFiles(bool $force = false): bool
    {
        return $this->lockedRun('import-files', function () use ($force): void {
            $failed = $this->downloadAttachments($force);

            app(ImportFileService::class)->importFromBucket();

            if ($failed > 0) {
                throw new \RuntimeException("{$failed} attachment files could not be taken from the hatch, see the log.");
            }
        });
    }

    private function fetchAndImport(DigitalHatchFileEnum $stream, ImportBookingService|ImportApplicationLogService $importer, bool $force, bool $sync): void
    {
        $failed = $this->downloadFiles($stream, $force);

        if (config('app.import_json.enabled', true)) {
            $importer->importFromBucket($sync);
        } else {
            Log::info("Import of the {$stream->value} files skipped (IMPORT_JSON_ENABLED=false); the files only landed in the bucket.");
        }

        if ($failed > 0) {
            throw new \RuntimeException("{$failed} {$stream->value} files could not be taken from the hatch, see the log.");
        }
    }
}
