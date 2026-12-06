<?php

namespace App\Support;

use App\Services\StorageService;
use Illuminate\Support\Facades\Log;

/**
 * A copy of everything that crosses the FTP, kept in one place and apart from the working folders:
 *
 *   digital-hatch/export/json    the r2b files this system sent out
 *   digital-hatch/import/json    the b2r files it took in
 *   digital-hatch/import/files   the attachments it took in
 *
 * The working folders are untouched - import-json and import-files are still where a file lands to be imported,
 * loaded-json and loaded-files are still where it goes afterwards. This is only the record of what crossed.
 *
 * Keeping the copy must never cost a crossing: every failure here is logged and swallowed, because a file that
 * reached the other side and was not archived is a far smaller problem than one that never went.
 */
final class HatchArchive
{
    public const EXPORT = 'export';

    public const IMPORT = 'import';

    public const JSON = 'json';

    public const FILES = 'files';

    /** digital-hatch/export/json, and the other three. */
    public static function directory(string $direction, string $kind): string
    {
        $folders = (array) config('filesystems.folder_name.digital_hatch', []);

        $part = static fn (string $key, string $fallback): string => trim((string) ($folders[$key] ?? $fallback), '/');

        return $part('base', 'digital-hatch') . '/' . $part($direction, $direction) . '/' . $part($kind, $kind);
    }

    public static function keep(string $direction, string $kind, string $fileName, string $contents): void
    {
        if ($fileName === '' || $contents === '') {
            return;
        }

        try {
            app(StorageService::class)->putBucketFile($fileName, self::directory($direction, $kind), $contents);
        } catch (\Throwable $e) {
            Log::warning("HatchArchive: {$fileName} crossed the hatch but no copy was kept: {$e->getMessage()}");
        }
    }
}
