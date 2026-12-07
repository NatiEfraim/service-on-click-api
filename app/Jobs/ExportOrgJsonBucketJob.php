<?php

namespace App\Jobs;

use App\Services\OrgExportService;
use App\Services\StorageService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ExportOrgJsonBucketJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries;

    public int $backoff;

    public int $timeout;

    public function __construct()
    {
        $this->tries = (int) config('app.jobs.digital_hatch_send_org.tries');
        $this->backoff = (int) config('app.jobs.digital_hatch_send_org.backoff');
        $this->timeout = (int) config('app.jobs.digital_hatch_send_org.timeout');
    }

    public function handle(): void
    {
        try {
            $result = app(OrgExportService::class)->exportToBucket();

            if (($result['errors'] ?? []) !== []) {
                throw new \RuntimeException(implode('; ', $result['errors']));
            }
        } catch (\Exception $e) {
            Log::error('ExportOrgJsonBucketJob: failed, will retry: ' . $e->getMessage());
            throw $e;
        } finally {
            app(StorageService::class)->logToS3();
        }
    }
}
