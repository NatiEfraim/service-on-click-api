<?php

namespace App\Support;

final class PhoneNumber
{
    public const RULE = 'regex:/^(?:05\d|07[2-9]|0[23489])-?\d{7}$/';

    public const MOBILE_RULE = 'regex:/^05\d-?\d{7}$/';

    private const PARTS = '/^(05\d|07[2-9]|0[23489])(\d{7})$/';

    private const LOCAL_DIGITS = '/^(?:05\d|07[2-9]|0[23489])\d{7}$/';

    public static function clean(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', (string) $value) ?? '';

        if (str_starts_with($digits, '972')) {
            $digits = '0' . substr($digits, 3);
        } elseif (strlen($digits) === 9 && str_starts_with($digits, '5')) {
            $digits = '0' . $digits;
        }

        return $digits === '' ? null : $digits;
    }

    public static function display(mixed $value): string
    {
        $text = trim((string) $value);

        if (preg_match('/[^\d\s()+.-]/', $text) === 1) {
            return $text;
        }

        return preg_match(self::PARTS, (string) self::clean($text), $parts) === 1 ? "{$parts[1]}-{$parts[2]}" : $text;
    }

    public static function normalize(mixed $value): ?string
    {
        $digits = self::clean($value);

        return $digits !== null && preg_match(self::LOCAL_DIGITS, $digits) === 1 ? $digits : null;
    }
}
