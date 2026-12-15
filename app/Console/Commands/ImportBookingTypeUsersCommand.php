<?php

namespace App\Console\Commands;

use App\Enums\BookingTypeEnum;
use App\Enums\RoleEnum;
use App\Services\ImportUsersXlsxService;
use App\Services\StorageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

abstract class ImportBookingTypeUsersCommand extends Command
{
    public const ARGS = ' {file? : Another file name in the bucket\'s import-xlsx folder (default: the file this command owns)}
        {--dry-run : Run and report, then roll everything back; the file stays in import-xlsx}
        {--force : Import even when the exact same file is already in loaded-xlsx}';

    abstract protected function bookingTypes(): array;

    /** The name of the xlsx this command owns in import-xlsx. */
    abstract protected function defaultFileName(): string;

    protected function fileRoles(): array
    {
        return [];
    }

    protected function withDepartment(): bool
    {
        return false;
    }

    public function handle(ImportUsersXlsxService $service): int
    {
        $fileName = trim((string) $this->argument('file')) ?: $this->defaultFileName();

        try {
            $result = $service->importFile(
                $fileName,
                $this->bookingTypes(),
                (bool) $this->option('dry-run'),
                (bool) $this->option('force'),
                $this->fileRoles(),
                $this->withDepartment(),
            );

            foreach ($result['messages'] as $message) {
                $this->line($message);
            }

            $this->info($result['summary']);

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
