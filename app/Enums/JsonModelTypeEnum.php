<?php

namespace App\Enums;

enum JsonModelTypeEnum: int
{
    public const EXPORT_FILE_PREFIX = 'SrvOnClick_b2r_';

    case EXPORT_BOOKING = 1;
    case APPLICATION_LOG = 3;

    public function prefixJsonFile(): string
    {
        return match ($this) {
            self::EXPORT_BOOKING => 'export_bookings_',
            self::APPLICATION_LOG => 'application_logs_',
        };
    }

    public function importFileNamePrefix(): string
    {
        return self::EXPORT_FILE_PREFIX . $this->prefixJsonFile();
    }

    public function payloadKey(): string
    {
        return match ($this) {
            self::EXPORT_BOOKING => 'bookings',
            self::APPLICATION_LOG => 'application_logs',
        };
    }

    public function importRemoteDirectory(): string
    {
        $folder = match ($this) {
            self::EXPORT_BOOKING => config('filesystems.folder_name.import_json.booking_data'),
            self::APPLICATION_LOG => config('filesystems.folder_name.import_json.application_log'),
        };

        return trim(trim((string) config('filesystems.folder_name.import_json.base'), '/') . '/' . trim((string) $folder, '/'), '/');
    }

    public function hatchStream(): DigitalHatchFileEnum
    {
        return match ($this) {
            self::EXPORT_BOOKING => DigitalHatchFileEnum::EXPORT_BOOKINGS,
            self::APPLICATION_LOG => DigitalHatchFileEnum::APPLICATION_LOGS,
        };
    }

    public static function loadedRemoteDirectory(): string
    {
        return (string) config('filesystems.folder_name.loaded_json');
    }
}
