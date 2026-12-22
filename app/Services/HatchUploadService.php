<?php

namespace App\Services;

use App\Enums\DigitalHatchFileEnum;
use App\Models\DigitalHatchFetchedFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

class HatchUploadService
{
    public const KIND_BOOKINGS = 'bookings';

    public const KIND_APPLICATION_LOG = 'application_log';

    public const KIND_FILES = 'files';

    public const MAX_FILE_BYTES = 50 * 1024 * 1024;

    public const MAX_REQUEST_BYTES = 200 * 1024 * 1024;

    public static function kinds(): array
    {
        return [self::KIND_BOOKINGS, self::KIND_APPLICATION_LOG, self::KIND_FILES];
    }

    public function __construct(private readonly StorageService $storage)
    {
    }

    public function receive(string $kind, array $files): array
    {
        $directory = $this->directoryFor($kind);
        $accepted = [];
        $rejected = [];

        foreach ($files as $file) {
            $name = basename(str_replace('\\', '/', (string) $file->getClientOriginalName()));
            $reason = $this->refuse($kind, $name, $file, $directory);

            if ($reason !== null) {
                $rejected[] = ['name' => $name, 'from_zip' => null, 'reason' => $reason];

                continue;
            }

            try {
                $this->storage->putLocalFileToBucket((string) $file->getRealPath(), $name, $directory);
                $accepted[] = ['name' => $name, 'from_zip' => null];
            } catch (\Throwable $e) {
                Log::error("HatchUploadService: {$name} could not be laid in {$directory}: {$e->getMessage()}");
                $rejected[] = ['name' => $name, 'from_zip' => null, 'reason' => 'הקובץ לא נשמר, יש לנסות שוב'];
            }
        }

        if ($accepted === []) {
            return $this->answer($kind, false, $accepted, $rejected);
        }

        foreach ($this->runImport($kind) as $entry) {
            if ($entry['ok']) {
                $accepted[] = ['name' => $entry['name'], 'from_zip' => $entry['from_zip']];
            } else {
                $rejected[] = ['name' => $entry['name'], 'from_zip' => $entry['from_zip'], 'reason' => $entry['reason']];
            }
        }

        $this->noteAsUploaded($accepted);

        return $this->answer($kind, true, $accepted, $rejected);
    }

    private function refuse(string $kind, string $name, UploadedFile $file, string $directory): ?string
    {
        if ($name === '' || str_starts_with($name, '.') || !AttachmentService::isValidName($name)) {
            return 'שם הקובץ אינו תקין';
        }

        if ($file->getSize() > self::MAX_FILE_BYTES) {
            return 'הקובץ גדול מ-' . (int) (self::MAX_FILE_BYTES / 1024 / 1024) . 'MB';
        }

        $extension = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));

        if (!in_array($extension, $this->extensionsFor($kind), true)) {
            return 'סוג קובץ לא נתמך';
        }

        if (!$this->namedForItsKind($kind, $name, $extension)) {
            return 'שם הקובץ אינו בתבנית של הצוהר';
        }

        if (!$this->contentFits($file, $extension)) {
            return 'תוכן הקובץ אינו תואם לסיומת שלו';
        }

        if (DigitalHatchFetchedFile::where('file_name', $name)->exists()) {
            return 'הקובץ כבר יובא בעבר';
        }

        if ($this->storage->bucketFileContents($name, $directory) !== null) {
            return 'קובץ בשם זה כבר ממתין לייבוא';
        }

        return null;
    }

    private function extensionsFor(string $kind): array
    {
        return $kind === self::KIND_FILES ? ['jpg', 'jpeg', 'png', 'pdf', 'zip'] : ['json'];
    }

    private function namedForItsKind(string $kind, string $name, string $extension): bool
    {
        if ($kind === self::KIND_FILES) {
            return $extension === 'zip' || str_starts_with($name, DigitalHatchFileEnum::attachmentFileNamePrefix());
        }

        return str_starts_with($name, $this->streamFor($kind)->fileNamePrefix());
    }

    private function contentFits(UploadedFile $file, string $extension): bool
    {
        $path = (string) $file->getRealPath();

        if ($extension === 'json') {
            $contents = (string) preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($path));

            return is_array(json_decode($contents, true));
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);

        if ($extension === 'zip') {
            return in_array($mime, ['application/zip', 'application/x-zip-compressed'], true);
        }

        [$expected] = AttachmentService::TYPES[$extension];

        return $mime === $expected;
    }

    private function directoryFor(string $kind): string
    {
        return $kind === self::KIND_FILES
            ? (string) config('filesystems.folder_name.import_files')
            : $this->streamFor($kind)->bucketDirectory();
    }

    private function streamFor(string $kind): DigitalHatchFileEnum
    {
        return match ($kind) {
            self::KIND_BOOKINGS => DigitalHatchFileEnum::EXPORT_BOOKINGS,
            self::KIND_APPLICATION_LOG => DigitalHatchFileEnum::APPLICATION_LOGS,
            default => throw new \LogicException("{$kind} is not a json stream"),
        };
    }

    private function runImport(string $kind): array
    {
        if ($kind === self::KIND_FILES) {
            return app(ImportFileService::class)->importFromBucket();
        }

        match ($kind) {
            self::KIND_BOOKINGS => app(ImportBookingService::class)->importFromBucket(sync: true),
            default => app(ImportApplicationLogService::class)->importFromBucket(sync: true),
        };

        return [];
    }

    private function noteAsUploaded(array $accepted): void
    {
        $names = array_values(array_unique(array_map(fn (array $row): string => (string) $row['name'], $accepted)));

        if ($names === []) {
            return;
        }

        try {
            DigitalHatchFetchedFile::query()
                ->whereIn('file_name', $names)
                ->where('source', DigitalHatchFetchedFile::SOURCE_BUCKET)
                ->update(['source' => DigitalHatchFetchedFile::SOURCE_UPLOAD]);
        } catch (\Throwable $e) {
            Log::warning('HatchUploadService: the files were imported but the ledger could not be marked: ' . $e->getMessage());
        }
    }

    private function answer(string $kind, bool $ran, array $accepted, array $rejected): array
    {
        return [
            'ok' => true,
            'ran' => $ran,
            'channel' => 'upload',
            'kind' => $kind,
            'accepted' => array_values($accepted),
            'rejected' => array_values($rejected),
        ];
    }
}
