<?php

namespace App\Jobs;

use App\Services\ImportFileService;

class ImportFileBucketJob extends ImportJob
{
    protected function import(): void
    {
        app(ImportFileService::class)->importFromBucket();
    }
}
