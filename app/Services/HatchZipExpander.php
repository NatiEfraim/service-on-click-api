<?php

namespace App\Services;

use App\Enums\DigitalHatchFileEnum;
use App\Models\DigitalHatchFetchedFile;
use Illuminate\Support\Facades\Log;

/**
 * The mobile side sends the attachments of a booking as one zip (files.zip, holding a files/ folder of
 * SrvOnClickFiles_... entries). Nothing downstream knows about zips, so this lays the entries out in the bucket as
 * though each had arrived on its own: the attachments next to the loose ones in the import-files inbox, and a booking
 * or application-log json in its own b2r folder - where only its own button imports it.
 *
 * Nothing inside a zip is trusted: the path of an entry is never used, only its bare name, and only after the name,
 * the size and the bytes themselves have been checked.
 */
class HatchZipExpander
{
    /** One entry, and the whole zip once unpacked - a zip that claims more is refused before anything is written. */
    public const MAX_ENTRY_BYTES = 20 * 1024 * 1024;

    public const MAX_TOTAL_BYTES = 200 * 1024 * 1024;

    public const MAX_ENTRIES = 500;

    private const KIND_ATTACHMENT = 'attachments';

    private const KIND_JSON = 'json';

    public function __construct(private readonly StorageService $storage)
    {
    }

    /**
     * Opens every zip waiting in the attachments inbox. The files it lays out are taken by the run that follows.
     * "entries" names each file that came out of a zip and what became of it, for a caller that has to answer to
     * somebody - the manual upload tells the person which of their files were taken and which were turned away.
     *
     * @return array{zips: int, attachments: int, json: int, skipped: int, failed: int, entries: array<int, array{name: string, from_zip: string, ok: bool, reason: ?string}>}
     */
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
                // A zip that cannot be opened is left where it is; the files that did come loose still go through.
                Log::error("HatchZipExpander: {$zipName} could not be opened: {$e->getMessage()}");
                $counts['failed']++;
            }
        }

        Log::info("Digital hatch zips: {$counts['zips']} opened, {$counts['attachments']} attachments and {$counts['json']} json files laid out, "
            . "{$counts['skipped']} entries skipped" . ($counts['failed'] > 0 ? ", {$counts['failed']} zips failed" : '') . '.');

        return $counts;
    }

    /** @return array<int, string> */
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
                // Another run took it in the meantime.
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

    /** Refuses a zip bomb before a single byte is written, by what the zip itself says it holds. */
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

        // Folders, the folder macOS adds to every archive it makes, and hidden files: nothing to say about them.
        if ($entry === '' || str_ends_with($entry, '/') || str_starts_with($entry, '__MACOSX/')) {
            return;
        }

        // The path inside the zip is never used - only the bare name - so an entry named ../../evil cannot escape.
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

        // Read no further than the limit: an entry whose header understates its size cannot fill the memory here,
        // it simply comes out one byte too long and is turned away just below.
        $content = $zip->getFromIndex($index, self::MAX_ENTRY_BYTES + 1);

        // Checked again against what actually came out, not only against what the zip claimed.
        if ($content === false || $content === '' || strlen($content) > self::MAX_ENTRY_BYTES) {
            $this->turnedAway($counts, $zipName, $name, 'לא ניתן לקרוא את הקובץ מתוך ה-ZIP');

            return;
        }

        if (!$this->contentFits($name, $content, $target['kind'])) {
            $this->turnedAway($counts, $zipName, $name, 'תוכן הקובץ אינו תואם לסיומת שלו');

            return;
        }

        // A name already waiting is never written over: the one that is there may be another booking's.
        if ($this->storage->bucketFileContents($name, $target['directory']) !== null) {
            $this->turnedAway($counts, $zipName, $name, 'קובץ בשם זה כבר ממתין לייבוא');

            return;
        }

        $this->storage->putBucketFile($name, $target['directory'], $content);

        $counts[$target['kind']]++;
        $counts['entries'][] = ['name' => $name, 'from_zip' => $zipName, 'ok' => true, 'reason' => null];
    }

    /** One entry of a zip that was not laid out, with the reason the person who sent it should read. */
    private function turnedAway(array &$counts, string $zipName, string $name, string $reason): void
    {
        $counts['skipped']++;
        $counts['entries'][] = ['name' => $name, 'from_zip' => $zipName, 'ok' => false, 'reason' => $reason];

        Log::warning("HatchZipExpander: {$zipName}: {$name} was not laid out - {$reason}");
    }

    /**
     * Where the entry belongs, by its name alone, or null when this hatch does not carry such a file. The prefixes
     * come from the configuration the rest of the hatch reads, so renaming a stream moves this with it.
     *
     * @return array{kind: string, directory: string}|null
     */
    private function targetFor(string $name): ?array
    {
        // A zip inside a zip is not opened.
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

    /** The extension is only a claim; these are the bytes themselves. */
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
