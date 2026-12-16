<?php

namespace App\Console\Commands;

use App\Jobs\ExportOrgJsonBucketJob;
use App\Services\OrgExportService;
use App\Services\StorageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ExportOrgJsonBucketCommand extends Command
{
    protected $signature = 'exportOrgJson:bucket {--sync : Write the file here, instead of queueing a job}';

    protected $description = 'Write the r2b organization file (units with their departments) to the bucket: the rows with is_exported false, which stay false for the FTP export.';

    public function handle(): int
    {
        try {
            if (!$this->option('sync')) {
                ExportOrgJsonBucketJob::dispatch();

                return self::SUCCESS;
            }

            $result = app(OrgExportService::class)->exportToBucket();

            foreach ($result['errors'] ?? [] as $error) {
                Log::error('ExportOrgJsonBucketCommand: ' . $error);
                $this->error($error);
            }

            return ($result['errors'] ?? []) === [] ? self::SUCCESS : self::FAILURE;
        } catch (\Exception $e) {
            Log::error('ExportOrgJsonBucketCommand: ' . $e->getMessage());
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            app(StorageService::class)->logToS3();
        }
    }
}
