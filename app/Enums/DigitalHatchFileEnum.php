<?php

namespace App\Enums;

enum DigitalHatchFileEnum: string
{
    case BOOKING_STATUS = 'booking_status';
    case USERS = 'users';
    case SYSTEM_REFERENCES = 'system_references';
    /** The organization tree: every unit with its departments nested in it (OrgExportService). */
    case ORG = 'org';

    case EXPORT_BOOKINGS = 'export_bookings';
    case APPLICATION_LOGS = 'application_logs';

    /** Streams this system sends. @return array<int, self> */
    public static function exportable(): array
    {
        return [self::BOOKING_STATUS, self::USERS, self::SYSTEM_REFERENCES, self::ORG];
    }

    /** Streams this system fetches. @return array<int, self> */
    public static function importable(): array
    {
        return [self::EXPORT_BOOKINGS, self::APPLICATION_LOGS];
    }

    public function isExportable(): bool
    {
        return in_array($this, self::exportable(), true);
    }

    public function direction(): string
    {
        return $this->isExportable() ? 'r2b' : 'b2r';
    }

    public function fileNamePrefix(): string
    {
        return config('services.digital-hatch.prefix') . '_' . $this->direction() . '_' . $this->value . '_';
    }

    public static function attachmentFileNamePrefix(): string
    {
        return config('services.digital-hatch.files_prefix') . '_';
    }

    public function bucketDirectory(): string
    {
        return match ($this) {
            self::BOOKING_STATUS => $this->exportDirectory('booking_status'),
            self::USERS => $this->exportDirectory('users'),
            self::SYSTEM_REFERENCES => $this->exportDirectory('system_references'),
            self::ORG => $this->exportDirectory('org'),
            self::EXPORT_BOOKINGS => JsonModelTypeEnum::EXPORT_BOOKING->importRemoteDirectory(),
            self::APPLICATION_LOGS => JsonModelTypeEnum::APPLICATION_LOG->importRemoteDirectory(),
        };
    }

    public function ftpBucketDirectory(): string
    {
        return match ($this) {
            self::BOOKING_STATUS => $this->ftpExportDirectory('booking_status'),
            self::USERS => $this->ftpExportDirectory('users'),
            self::SYSTEM_REFERENCES => $this->ftpExportDirectory('system_references'),
            self::ORG => $this->ftpExportDirectory('org'),
            default => throw new \LogicException("{$this->value} has no FTP backup directory"),
        };
    }

    private function exportDirectory(string $folder): string
    {
        return trim((string) config('filesystems.folder_name.export_json.base'), '/') . '/' . config('filesystems.folder_name.export_json.' . $folder);
    }

    private function ftpExportDirectory(string $folder): string
    {
        $base = trim((string) config('filesystems.folder_name.export_json.base'), '/');
        $sub = trim((string) config('filesystems.folder_name.export_json.ftp_sub', 'ftp'), '/');

        return $base . '/' . $sub . '/' . config('filesystems.folder_name.export_json.' . $folder);
    }
}
