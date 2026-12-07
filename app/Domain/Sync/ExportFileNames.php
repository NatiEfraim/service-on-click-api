<?php

namespace App\Domain\Sync;

/** Names of the r2b files sent back to the mobile app. */
final class ExportFileNames
{
    public const R2B_PREFIX = 'SrvOnClick_r2b_';

    public static function bookingStatusFile(\DateTimeInterface $day, ?string $prefix = null): string
    {
        return ($prefix ?? self::R2B_PREFIX . 'booking_status_') . $day->format('Y-m-d') . '.json';
    }

    public static function usersFile(\DateTimeInterface $day, ?string $prefix = null): string
    {
        return ($prefix ?? self::R2B_PREFIX . 'users_') . $day->format('Y-m-d') . '.json';
    }

    public static function systemReferencesFile(\DateTimeInterface $day, ?string $prefix = null): string
    {
        return ($prefix ?? self::R2B_PREFIX . 'system_references_') . $day->format('Y-m-d') . '.json';
    }

    /** The organization tree: the units of the day's file, each with its departments. */
    public static function orgFile(\DateTimeInterface $day, ?string $prefix = null): string
    {
        return ($prefix ?? self::R2B_PREFIX . 'org_') . $day->format('Y-m-d') . '.json';
    }

    public static function bookingValuesFile(\DateTimeInterface $at, ?string $uniqueId = null): string
    {
        $suffix = $uniqueId === null ? '' : '_' . substr((string) preg_replace('/[^A-Za-z0-9]/', '', $uniqueId), 0, 8);

        return self::R2B_PREFIX . 'booking_values_' . $at->format('Y-m-d_H-i-s') . $suffix . '.json';
    }

    public static function systemConfigFile(\DateTimeInterface $at, int $sequence): string
    {
        return self::R2B_PREFIX . 'system_config_' . $at->format('Y-m-d_H-i-s') . '_' . str_pad((string) $sequence, 9, '0', STR_PAD_LEFT) . '.json';
    }
}
