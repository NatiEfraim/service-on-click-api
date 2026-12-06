<?php

namespace App\Traits;

use App\Services\StorageService;

trait ResolvesAttachmentStoragePath
{
    public function attachmentStoragePathFor(string $fileName): string
    {
        return app(StorageService::class)->buildBucketKey((string) config('filesystems.folder_name.import_files'), $fileName);
    }
}
