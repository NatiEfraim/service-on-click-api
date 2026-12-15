<?php

namespace App\Traits;

use App\Jobs\ImportFileBucketJob;
use App\Jobs\ImportFileFtpJob;
use App\Services\DigitalHatchService;
use App\Services\ImportFileService;
use Illuminate\Support\Facades\Log;

trait ImportsFile
{
    protected function importFileFromBucket(bool $sync = false): bool
    {
        if (!config('app.import_json.enabled', true)) {
            Log::info('File import is disabled (IMPORT_JSON_ENABLED=false).');

            return false;
        }

        if (!$sync) {
            dispatch(new ImportFileBucketJob());

            return false;
        }

        app(ImportFileService::class)->importFromBucket();

        return true;
    }

    protected function importFileFromFtp(bool $force = false, bool $sync = false): bool
    {
        if (!config('services.digital-hatch.enabled')) {
            Log::info('File import from the digital hatch is disabled (HATCH_ENABLED=false).');

            return false;
        }

        if (!$sync) {
            dispatch(new ImportFileFtpJob($force));

            return false;
        }

        return app(DigitalHatchService::class)->importFiles($force);
    }
}
