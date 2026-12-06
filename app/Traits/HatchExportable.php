<?php

namespace App\Traits;

use App\Models\DigitalHatchSentFile;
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

        if (!$force && DigitalHatchSentFile::wasSent($fileName, $sha256, $destination)) {
            Log::info("Digital hatch send of {$fileName} skipped: this exact content already went to the {$destination}.");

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
