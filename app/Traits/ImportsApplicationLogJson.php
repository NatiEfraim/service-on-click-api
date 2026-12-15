<?php

namespace App\Traits;

use App\Services\DigitalHatchService;
use App\Services\ImportApplicationLogService;
use Illuminate\Support\Facades\Log;

trait ImportsApplicationLogJson
{
    protected function importApplicationLogJsonFromBucket(bool $sync = false): bool
    {
        if (!config('app.import_json.enabled', true)) {
            Log::info('Application log import is disabled (IMPORT_JSON_ENABLED=false).');

            return false;
        }

        app(ImportApplicationLogService::class)->importFromBucket($sync);

        return true;
    }

    protected function importApplicationLogJsonFromFtp(bool $force = false, bool $sync = false): bool
    {
        if (!config('services.digital-hatch.enabled')) {
            Log::info('Application log import from the digital hatch is disabled (HATCH_ENABLED=false).');

            return false;
        }

        return app(DigitalHatchService::class)->importApplicationLogs($force, $sync);
    }
}
