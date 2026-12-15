<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

class DigitalHatchFetchedFile extends Model
{
    use HasUuid;

    public const STREAM_ATTACHMENTS = 'attachments';

    public const SOURCE_FTP = 'ftp';
    public const SOURCE_LOCAL = 'local';
    public const SOURCE_BUCKET = 'bucket';
    /** Handed over from the browser by the super admin, rather than fetched from the hatch. */
    public const SOURCE_UPLOAD = 'upload';

    protected $fillable = [
        'uuid',
        'file_name',
        'stream',
        'source',
    ];

    public static function record(string $fileName, string $stream, string $source, bool $replace = false): void
    {
        try {
            if ($replace) {
                static::updateOrCreate(['file_name' => $fileName], ['stream' => $stream, 'source' => $source]);
            } else {
                static::firstOrCreate(['file_name' => $fileName], ['stream' => $stream, 'source' => $source]);
            }
        } catch (\Throwable $e) {
            throw new \RuntimeException("the ledger digital_hatch_fetched_files cannot be written (has its migration been run again?): {$e->getMessage()}", 0, $e);
        }
    }
}
