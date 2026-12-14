<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * created_at / updated_at in the json files between this system and the mobile app. Since 2026-12-14 the schemas of both
 * directions take a time in either of two forms: unix seconds as a string of ten digits ("1797148866"), or a date and
 * time "YYYY-MM-DD HH:MM:SS" ("2026-12-14 09:33:55") on the mobile app's clock, Asia/Jerusalem. This system keeps UTC
 * (config/app.php), so a date and time is read in FILE_TIMEZONE and handed over in the app's timezone.
 */
final class JsonTimestamp
{
    public const DATE_TIME_PATTERN = '/^[0-9]{4}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01]) ([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$/';

    public const DATE_TIME_FORMAT = 'Y-m-d H:i:s';

    public const FILE_TIMEZONE = 'Asia/Jerusalem';

    /** The moment a time of a file names, in the app's timezone - null when it is in neither form. */
    public static function parse(mixed $value): ?Carbon
    {
        $timezone = config('app.timezone');

        if ((is_int($value) || is_string($value)) && is_numeric($value) && (int) $value > 0) {
            return Carbon::createFromTimestamp((int) $value, $timezone);
        }

        if (!is_string($value) || !preg_match(self::DATE_TIME_PATTERN, $value)) {
            return null;
        }

        $time = Carbon::createFromFormat('!' . self::DATE_TIME_FORMAT, $value, self::FILE_TIMEZONE);

        // createFromFormat rolls 2026-02-31 over into March, and an hour the clock skipped into the next one: neither is a time of the file.
        if (!$time instanceof Carbon || $time->format(self::DATE_TIME_FORMAT) !== $value) {
            return null;
        }

        return $time->setTimezone($timezone);
    }

    /** A moment as a time of a file this system writes: "Y-m-d H:i:s" Israel time while export_json.date_time is on, else unix seconds. */
    public static function format(CarbonInterface $time): string
    {
        return config('app.export_json.date_time')
            ? $time->copy()->setTimezone(self::FILE_TIMEZONE)->format(self::DATE_TIME_FORMAT)
            : (string) $time->getTimestamp();
    }
}
