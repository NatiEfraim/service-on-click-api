<?php

namespace App\Jobs;

use App\Services\DigitalHatchService;

class ImportFileFtpJob extends ImportJob
{
    public function __construct(public readonly bool $force = false)
    {
        parent::__construct();
    }

    protected function import(): void
    {
        app(DigitalHatchService::class)->importFiles($this->force);
    }
}
