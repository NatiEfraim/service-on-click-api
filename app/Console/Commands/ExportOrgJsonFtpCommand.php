<?php

namespace App\Console\Commands;

use App\Jobs\SendHatchOrgJob;
use App\Services\OrgExportService;

class ExportOrgJsonFtpCommand extends DigitalHatchSendCommand
{
    protected $signature = 'exportOrgJson:ftp {--force} {--sync}';

    protected $description = 'Send the r2b organization file (units with their departments) to the digital hatch FTP: the rows with is_exported false, which then turn true.';

    protected function runService(bool $force): array
    {
        return app(OrgExportService::class)->export($force);
    }

    protected function jobClass(): string
    {
        return SendHatchOrgJob::class;
    }
}
