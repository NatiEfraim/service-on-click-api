<?php

namespace App\Traits;

use App\Services\DigitalHatchService;
use App\Services\ImportBookingService;
use Illuminate\Support\Facades\Log;

trait ImportsBookingJson
{
    protected function importBookingJsonFromBucket(bool $sync = false): bool
    {
        if (!config('app.import_json.enabled', true)) {
            Log::info('Booking import is disabled (IMPORT_JSON_ENABLED=false).');

            return false;
        }

        app(ImportBookingService::class)->importFromBucket($sync);

        return true;
    }

    protected function importBookingJsonFromFtp(bool $force = false, bool $sync = false): bool
    {
        if (!config('services.digital-hatch.enabled')) {
            Log::info('Booking import from the digital hatch is disabled (HATCH_ENABLED=false).');

            return false;
        }

        return app(DigitalHatchService::class)->importBookings($force, $sync);
    }
}
