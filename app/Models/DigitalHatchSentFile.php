<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

class DigitalHatchSentFile extends Model
{
    use HasUuid;

    public const DESTINATION_BUCKET = 'bucket';
    public const DESTINATION_FTP = 'ftp';
    public const DESTINATION_LOCAL = 'local';

    protected $fillable = [
        'uuid',
        'file_name',
        'sha256',
        'destination',
        'sent_at',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
    ];

    public static function isLastSent(string $fileName, string $sha256, string $destination): bool
    {
        return static::where('file_name', $fileName)->where('destination', $destination)
            ->orderByDesc('sent_at')->orderByDesc('id')
            ->value('sha256') === $sha256;
    }

    public static function record(string $fileName, string $sha256, string $destination): void
    {
        static::updateOrCreate(['file_name' => $fileName, 'sha256' => $sha256, 'destination' => $destination], ['sent_at' => now()]);
    }
}
