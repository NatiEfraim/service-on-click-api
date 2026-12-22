<?php

namespace App\Support;

use App\Services\StorageService;
use Illuminate\Support\Facades\Log;

final class HatchArchive
{
    public const EXPORT = 'export';

    public const IMPORT = 'import';

    public const JSON = 'json';

    public const FILES = 'files';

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
