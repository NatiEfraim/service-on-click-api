<?php

namespace App\Traits;

use App\Enums\DigitalHatchFileEnum;
use App\Enums\DigitalHatchFormatEnum;
use App\Models\DigitalHatchFetchedFile;
use App\Services\AttachmentService;
use App\Services\HatchZipExpander;
use App\Services\StorageService;
use App\Support\HatchArchive;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

trait HatchImportable
{
    use ResolvesAttachmentStoragePath;

    public function downloadFiles(DigitalHatchFileEnum $stream, bool $force = false): int
    {
        try {
            $source = $this->hatchSource('black_to_red_ftp_path', 'path');
        } catch (\Throwable $e) {
            return $this->hatchFailed('source', $e);
        }

        try {
            $names = $this->hatchFileNames($source['disk'], $source['folder']);
        } catch (\Throwable $e) {
            return $this->hatchFailed("listing {$source['label']}", $e);
        }

        $prefix = $stream->fileNamePrefix();
        $extension = '.' . DigitalHatchFormatEnum::current()->extension();

        $names = array_values(array_filter($names, fn (string $fileName): bool => str_starts_with($fileName, $prefix)
            && Str::endsWith(Str::lower($fileName), $extension)));

        $fetched = $force ? [] : $this->alreadyFetched($names);
        $storage = app(StorageService::class);
        $landed = 0;
        $failed = 0;

        foreach ($names as $fileName) {
            if (isset($fetched[$fileName])) {
                continue;
            }

            try {
                $content = (string) $source['disk']->get($source['folder'] . $fileName);

                if (!is_array(json_decode((string) preg_replace('/^\xEF\xBB\xBF/', '', $content), true))) {
                    Log::warning("HatchImportable: {$fileName} is not valid json (yet), left in the source for the next run.");
                    $failed++;
                    continue;
                }

                static::markProcessed($fileName, $stream->value, $source['kind']);

                // The record of what crossed, kept apart from import-json where it waits to be imported.
                HatchArchive::keep(HatchArchive::IMPORT, HatchArchive::JSON, $fileName, $content);

                try {
                    $storage->putJsonToBucket($fileName, $stream->bucketDirectory(), $content);
                } catch (\Throwable $e) {
                    DigitalHatchFetchedFile::where('file_name', $fileName)->delete();

                    throw $e;
                }

                $landed++;
            } catch (\Throwable $e) {
                $failed += $this->hatchFailed($fileName, $e);
            }
        }

        Log::info("Digital hatch {$stream->value}: {$landed} files landed from {$source['label']}" . ($failed > 0 ? ", {$failed} failed" : '') . '.');

        return $failed;
    }

    public function downloadAttachments(bool $force = false): int
    {
        try {
            $source = $this->hatchSource('black_to_red_ftp_attachments_path', 'files_path');
        } catch (\Throwable $e) {
            return $this->hatchFailed('source', $e);
        }

        try {
            $names = array_values(array_filter(
                $this->hatchFileNames($source['disk'], $source['folder']),
                // A zip too: the attachments of a booking come packed in one, and HatchZipExpander opens it once it
                // has landed in the bucket inbox, together with the files that came loose.
                fn (string $fileName): bool => $this->isAttachmentName($fileName)
                    || $this->isAttachmentBaseName($fileName)
                    || $this->isHatchZipName($fileName),
            ));
        } catch (\Throwable $e) {
            return $this->hatchFailed("listing {$source['label']}", $e);
        }

        $fetched = $force ? [] : $this->alreadyFetched($names);
        $disk = Storage::disk(config('filesystems.storage_service'));
        $landed = 0;
        $failed = 0;

        foreach ($names as $fileName) {
            if (isset($fetched[$fileName])) {
                continue;
            }

            try {
                $content = $source['disk']->get($source['folder'] . $fileName);

                if ($content === null || $content === '') {
                    Log::warning("HatchImportable: {$fileName} is empty, left in the source for the next run.");
                    $failed++;
                    continue;
                }

                $saveFileName = $fileName;
                $saveContent = $content;

                // A zip travels to the bucket as it is - it is opened there, not here.
                if (!$this->isHatchZipName($fileName) && AttachmentService::servedExtension($fileName) === null) {
                    $detected = $this->detectOrConvert($content);

                    if ($detected === null) {
                        Log::error("HatchImportable: {$fileName}: could not determine the file type from the bytes, skipped.");
                        $failed++;
                        continue;
                    }

                    $stem = pathinfo($fileName, PATHINFO_FILENAME);
                    $saveFileName = "{$stem}.{$detected['extension']}";
                    $saveContent = $detected['content'];
                }

                static::markProcessed($fileName, DigitalHatchFetchedFile::STREAM_ATTACHMENTS, $source['kind']);

                // The bytes as they arrived, under their own name - before any conversion the bucket copy may get.
                HatchArchive::keep(HatchArchive::IMPORT, HatchArchive::FILES, $fileName, $content);

                try {
                    if (!$disk->put($this->attachmentStoragePathFor($saveFileName), $saveContent)) {
                        throw new \RuntimeException('could not write it to the bucket');
                    }
                } catch (\Throwable $e) {
                    DigitalHatchFetchedFile::where('file_name', $fileName)->delete();

                    throw $e;
                }

                $landed++;
            } catch (\Throwable $e) {
                $failed += $this->hatchFailed($fileName, $e);
            }
        }

        Log::info("Digital hatch attachments: {$landed} files landed from {$source['label']}" . ($failed > 0 ? ", {$failed} failed" : '') . '.');

        return $failed;
    }

    public static function markProcessed(string $fileName, string $stream, string $source): void
    {
        DigitalHatchFetchedFile::record($fileName, $stream, $source, replace: true);
    }

    private function hatchSource(string $ftpFolderKey, string $localKey): array
    {
        $local = trim((string) config("services.digital-hatch.local.import.{$localKey}"));

        if ($local !== '' && !config('services.digital-hatch.force_ftp', false)) {
            if (!is_dir($local)) {
                $envKey = $localKey === 'path' ? 'DIGITAL_HATCH_IMPORT_PATH' : 'DIGITAL_HATCH_IMPORT_FILES_PATH';
                throw new \RuntimeException(
                    "the local folder {$local} does not exist " .
                    "(set by {$envKey} — clear it in .env to use the FTP instead)"
                );
            }

            return [
                'disk' => Storage::build(['driver' => 'local', 'root' => $local, 'throw' => true]),
                'folder' => '',
                'label' => "local folder {$local}",
                'kind' => DigitalHatchFetchedFile::SOURCE_LOCAL,
            ];
        }

        $folder = $this->hatchFolder($ftpFolderKey);

        return ['disk' => Storage::disk('digital-hatch'), 'folder' => $folder, 'label' => "FTP folder {$folder}", 'kind' => DigitalHatchFetchedFile::SOURCE_FTP];
    }

    /** The folder as configured, with exactly one slash at the end. */
    private function hatchFolder(string $configKey): string
    {
        return rtrim((string) config("services.digital-hatch.{$configKey}"), '/') . '/';
    }

    private function hatchFileNames(Filesystem $disk, string $folder): array
    {
        return collect($disk->files($folder))
            ->map(fn (string $file): string => basename($file))
            ->unique()
            ->sort(SORT_STRING)
            ->values()
            ->all();
    }

    private function isAttachmentName(string $fileName): bool
    {
        return str_starts_with($fileName, DigitalHatchFileEnum::attachmentFileNamePrefix())
            && AttachmentService::isValidName($fileName)
            && AttachmentService::servedExtension($fileName) !== null;
    }

    /** One answer for both channels: HatchZipExpander decides what counts as a zip. */
    private function isHatchZipName(string $fileName): bool
    {
        return app(HatchZipExpander::class)->isZipName($fileName);
    }

    private function isAttachmentBaseName(string $fileName): bool
    {
        return str_starts_with($fileName, DigitalHatchFileEnum::attachmentFileNamePrefix())
            && AttachmentService::isValidName($fileName)
            && AttachmentService::servedExtension($fileName) === null;
    }

    private function detectOrConvert(string $bytes): ?array
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->buffer($bytes);

        $direct = [
            'image/jpeg'                                                                  => 'jpg',
            'image/png'                                                                   => 'png',
            'image/gif'                                                                   => 'gif',
            'image/webp'                                                                  => 'webp',
            'application/pdf'                                                             => 'pdf',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document'   => 'docx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'         => 'xlsx',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        ];

        if (isset($direct[$mime])) {
            return ['extension' => $direct[$mime], 'content' => $bytes];
        }

        if (class_exists(\Imagick::class)) {
            try {
                $imagick = new \Imagick();
                $imagick->readImageBlob($bytes);
                $imagick->setImageFormat('png');

                return ['extension' => 'png', 'content' => $imagick->getImageBlob()];
            } catch (\Throwable) {
                // fall through — Imagick could not read the bytes
            }
        }

        return null;
    }

    private function alreadyFetched(array $names): array
    {
        $fetched = [];

        foreach (array_chunk($names, 1000) as $chunk) {
            foreach (DigitalHatchFetchedFile::whereIn('file_name', $chunk)->pluck('file_name') as $fileName) {
                $fetched[$fileName] = true;
            }
        }

        return $fetched;
    }

    /** Logs a failure; returns 1 so callers can count it. */
    private function hatchFailed(string $what, \Throwable $e): int
    {
        Log::error("HatchImportable error ({$what}): {$e->getMessage()}");

        return 1;
    }
}
