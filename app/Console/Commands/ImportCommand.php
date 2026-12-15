<?php

namespace App\Console\Commands;

use App\Services\StorageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

abstract class ImportCommand extends Command
{
    abstract protected function importFrom(bool $force, bool $sync): bool;

    public function handle(): int
    {
        try {
            $this->importFrom($this->hasOption('force') && (bool) $this->option('force'), (bool) $this->option('sync'));

            return self::SUCCESS;
        } catch (\Exception $e) {
            Log::error(static::class . ': ' . $e->getMessage());
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            app(StorageService::class)->logToS3();
        }
    }
}
