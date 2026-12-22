<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;

final class JsonTimestamp
{
    public const DATE_TIME_PATTERN = '/^[0-9]{4}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01]) ([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$/';

    public const DATE_TIME_FORMAT = 'Y-m-d H:i:s';

    public const FILE_TIMEZONE = 'Asia/Jerusalem';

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

        if (!$time instanceof Carbon || $time->format(self::DATE_TIME_FORMAT) !== $value) {
            return null;
        }

        return $time->setTimezone($timezone);
    }

    public static function format(CarbonInterface $time): string
    {
        return config('app.export_json.date_time')
            ? $time->copy()->setTimezone(self::FILE_TIMEZONE)->format(self::DATE_TIME_FORMAT)
            : (string) $time->getTimestamp();
    }
}
