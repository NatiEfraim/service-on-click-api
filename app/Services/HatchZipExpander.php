<?php

namespace App\Services;

use App\Enums\DigitalHatchFileEnum;
use App\Models\DigitalHatchFetchedFile;
use Illuminate\Support\Facades\Log;

class HatchZipExpander
{
    public const MAX_ENTRY_BYTES = 20 * 1024 * 1024;

    public const MAX_TOTAL_BYTES = 200 * 1024 * 1024;

    public const MAX_ENTRIES = 500;

    private const KIND_ATTACHMENT = 'attachments';

    private const KIND_JSON = 'json';

    public function __construct(private readonly StorageService $storage)
    {
    }

    public function expandInbox(): array
    {
        $inbox = (string) config('filesystems.folder_name.import_files');
        $counts = ['zips' => 0, 'attachments' => 0, 'json' => 0, 'skipped' => 0, 'failed' => 0, 'entries' => []];
        $waiting = $this->zipsWaiting($inbox);

        if ($waiting === []) {
            return $counts;
        }

        foreach ($waiting as $zipName) {
            try {
                $this->expand($zipName, $inbox, $counts);
                $counts['zips']++;
            } catch (\Throwable $e) {
                Log::error("HatchZipExpander: {$zipName} could not be opened: {$e->getMessage()}");
                $counts['failed']++;
            }
        }

        Log::info("Digital hatch zips: {$counts['zips']} opened, {$counts['attachments']} attachments and {$counts['json']} json files laid out, "
            . "{$counts['skipped']} entries skipped" . ($counts['failed'] > 0 ? ", {$counts['failed']} zips failed" : '') . '.');

        return $counts;
    }

    private function zipsWaiting(string $inbox): array
    {
        $names = [];

        foreach ($this->storage->listBucketFiles($inbox) as $key) {
            $fileName = basename($key);

            if ($this->isZipName($fileName)) {
                $names[] = $fileName;
            }
        }

        sort($names, SORT_STRING);

        return $names;
    }

    public function isZipName(string $fileName): bool
    {
        return AttachmentService::isValidName($fileName) && str_ends_with(strtolower($fileName), '.zip');
    }

    private function expand(string $zipName, string $inbox, array &$counts): void
    {
        $temp = tempnam(sys_get_temp_dir(), 'hatch-zip-');

        if ($temp === false) {
            throw new \RuntimeException('no temporary file could be made to read it into');
        }

        try {
            if (!$this->storage->copyBucketFileToLocal($zipName, $inbox, $temp)) {
                return;
            }

            $this->readEntries($zipName, $temp, $counts);
        } finally {
            @unlink($temp);
        }

        DigitalHatchFetchedFile::record($zipName, DigitalHatchFetchedFile::STREAM_ATTACHMENTS, DigitalHatchFetchedFile::SOURCE_BUCKET);

        $this->storage->moveBucketFile($zipName, $inbox, (string) config('filesystems.folder_name.loaded_files'));
    }

    private function readEntries(string $zipName, string $localPath, array &$counts): void
    {
        $zip = new \ZipArchive();

        if ($zip->open($localPath) !== true) {
            throw new \RuntimeException('it is not a readable zip file');
        }

        try {
            $this->assertWithinLimits($zip);

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $this->layOutEntry($zip, $index, $zipName, $counts);
            }
        } finally {
            $zip->close();
        }
    }

    private function assertWithinLimits(\ZipArchive $zip): void
    {
        if ($zip->numFiles > self::MAX_ENTRIES) {
            throw new \RuntimeException("it holds {$zip->numFiles} entries, more than the " . self::MAX_ENTRIES . ' allowed');
        }

        $total = 0;

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            $total += $stat === false ? 0 : (int) $stat['size'];
        }

        if ($total > self::MAX_TOTAL_BYTES) {
            $megabytes = (int) round($total / 1024 / 1024);

            throw new \RuntimeException("unpacked it would be {$megabytes}MB, over the " . (int) (self::MAX_TOTAL_BYTES / 1024 / 1024) . 'MB allowed');
        }
    }

    private function layOutEntry(\ZipArchive $zip, int $index, string $zipName, array &$counts): void
    {
        $stat = $zip->statIndex($index);

        if ($stat === false) {
            return;
        }

        $entry = str_replace('\\', '/', (string) $stat['name']);

        if ($entry === '' || str_ends_with($entry, '/') || str_starts_with($entry, '__MACOSX/')) {
            return;
        }

        $name = basename($entry);

        if ($name === '' || str_starts_with($name, '.')) {
            return;
        }

        $target = $this->targetFor($name);

        if ($target === null) {
            $this->turnedAway($counts, $zipName, $name, 'סוג קובץ לא נתמך');

            return;
        }

        if ((int) $stat['size'] > self::MAX_ENTRY_BYTES) {
            $this->turnedAway($counts, $zipName, $name, 'הקובץ גדול מ-' . (int) (self::MAX_ENTRY_BYTES / 1024 / 1024) . 'MB');

            return;
        }

        $content = $zip->getFromIndex($index, self::MAX_ENTRY_BYTES + 1);

        if ($content === false || $content === '' || strlen($content) > self::MAX_ENTRY_BYTES) {
            $this->turnedAway($counts, $zipName, $name, 'לא ניתן לקרוא את הקובץ מתוך ה-ZIP');

            return;
        }

        if (!$this->contentFits($name, $content, $target['kind'])) {
            $this->turnedAway($counts, $zipName, $name, 'תוכן הקובץ אינו תואם לסיומת שלו');

            return;
        }

        if ($this->storage->bucketFileContents($name, $target['directory']) !== null) {
            $this->turnedAway($counts, $zipName, $name, 'קובץ בשם זה כבר ממתין לייבוא');

            return;
        }

        $this->storage->putBucketFile($name, $target['directory'], $content);

        $counts[$target['kind']]++;
        $counts['entries'][] = ['name' => $name, 'from_zip' => $zipName, 'ok' => true, 'reason' => null];
    }

    private function turnedAway(array &$counts, string $zipName, string $name, string $reason): void
    {
        $counts['skipped']++;
        $counts['entries'][] = ['name' => $name, 'from_zip' => $zipName, 'ok' => false, 'reason' => $reason];

        Log::warning("HatchZipExpander: {$zipName}: {$name} was not laid out - {$reason}");
    }

    private function targetFor(string $name): ?array
    {
        if (!AttachmentService::isValidName($name) || $this->isZipName($name)) {
            return null;
        }

        if (str_starts_with($name, DigitalHatchFileEnum::attachmentFileNamePrefix())
            && AttachmentService::servedExtension($name) !== null) {
            return ['kind' => self::KIND_ATTACHMENT, 'directory' => (string) config('filesystems.folder_name.import_files')];
        }

        if (str_ends_with(strtolower($name), '.json')) {
            foreach (DigitalHatchFileEnum::importable() as $stream) {
                if (str_starts_with($name, $stream->fileNamePrefix())) {
                    return ['kind' => self::KIND_JSON, 'directory' => $stream->bucketDirectory()];
                }
            }
        }

        return null;
    }

    private function contentFits(string $name, string $content, string $kind): bool
    {
        if ($kind === self::KIND_JSON) {
            return is_array(json_decode((string) preg_replace('/^\xEF\xBB\xBF/', '', $content), true));
        }

        $extension = AttachmentService::servedExtension($name);

        if ($extension === null) {
            return false;
        }

        [$expected] = AttachmentService::TYPES[$extension];

        return (new \finfo(FILEINFO_MIME_TYPE))->buffer($content) === $expected;
    }
}
