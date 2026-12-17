<?php

namespace App\Traits;

use App\Models\DigitalHatchSentFile;
use App\Services\StorageService;
use App\Support\HatchArchive;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

trait HatchExportable
{
    protected function send(string $bucketKey, bool $force = false): bool
    {
        $fileContent = (string) Storage::disk(config('filesystems.storage_service'))->get($bucketKey);
        $fileName = basename($bucketKey);
        $destination = $this->sendDestination();
        $sha256 = hash('sha256', $fileContent);

        if (!$force && DigitalHatchSentFile::isLastSent($fileName, $sha256, $destination)) {
            Log::info("Digital hatch send of {$fileName} skipped: this exact content is the last one that went to the {$destination}.");

            return false;
        }

        $ftpPath = rtrim((string) config('services.digital-hatch.red_to_black_ftp_path'), '/') . '/' . $fileName;

        if (!Storage::disk('digital-hatch')->put($ftpPath, $fileContent)) {
            throw new \RuntimeException("could not put {$fileName} to FTP at {$ftpPath}");
        }

        DigitalHatchSentFile::record($fileName, $sha256, $destination);

        // What actually went out, kept where everything that crosses the hatch is kept.
        HatchArchive::keep(HatchArchive::EXPORT, HatchArchive::JSON, $fileName, $fileContent);

        return true;
    }

    /**
     * The day's file as the FTP export left it, null on its first run of the day. One file a day goes out under one name and
     * takes the place of the one before it, read there or not, so each has to hold what already went today.
     */
    protected function sentToday(string $fileName, string $directory): ?string
    {
        $storage = app(StorageService::class);
        $file = $storage->bucketFileContents($fileName, $directory);

        if ($file !== null) {
            return $file;
        }

        // Not in the FTP export's folder, and yet something crossed today (the day this folder came into use): go on from that.
        $crossed = $storage->bucketFileContents($fileName, HatchArchive::directory(HatchArchive::EXPORT, HatchArchive::JSON));

        if ($crossed !== null) {
            $storage->putJsonToBucket($fileName, $directory, $crossed);
        }

        return $crossed;
    }

    protected function noteBucketWrite(string $fileName, string $json): void
    {
        DigitalHatchSentFile::record($fileName, hash('sha256', $json), DigitalHatchSentFile::DESTINATION_BUCKET);
    }

    private function sendDestination(): string
    {
        return config('filesystems.disks.digital-hatch.driver') === 'ftp'
            ? DigitalHatchSentFile::DESTINATION_FTP
            : DigitalHatchSentFile::DESTINATION_LOCAL;
    }

    public function exportDestination(): string
    {
        return 'FTP folder ' . rtrim((string) config('services.digital-hatch.red_to_black_ftp_path'), '/') . '/';
    }
}
