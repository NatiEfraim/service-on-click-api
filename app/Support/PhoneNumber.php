<?php

namespace App\Support;

/**
 * The one Israeli phone rule of the system: a mobile (05X), a landline (02/03/04/08/09) or a 07X number,
 * written with or without a hyphen after the prefix - Vatican hands over both spellings (053-2157802, 0532157802).
 */
final class PhoneNumber
{
    /** A mobile, a landline or a 07X number: what a טלפון field accepts. */
    public const RULE = 'regex:/^(?:05\d|07[2-9]|0[23489])-?\d{7}$/';

    /** A mobile only: for a field whose label says נייד. */
    public const MOBILE_RULE = 'regex:/^05\d-?\d{7}$/';

    private const LOCAL_DIGITS = '/^(?:05\d|07[2-9]|0[23489])\d{7}$/';

    /**
     * Digits only, in local form: hyphens, dots, spaces and brackets are dropped and a 972 country code becomes a
     * leading zero. Whatever is left is returned as it is, so a caller can still refuse it - null only when empty.
     */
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

    /** clean(), but only when the result can be an Israeli number - null otherwise. */
    public static function normalize(mixed $value): ?string
    {
        $digits = self::clean($value);

        return $digits !== null && preg_match(self::LOCAL_DIGITS, $digits) === 1 ? $digits : null;
    }
}
