<?php

namespace App\Support;

final class IdNumber
{
    public const NINE_DIGITS = 'תעודת זהות חייבת להכיל 9 ספרות, כולל אפס בהתחלה';

    public const WRONG_DIGIT = 'מספר תעודת הזהות אינו תקין, יש לבדוק את הספרות';

    public static function refusal(string $id): ?string
    {
        return match (true) {
            preg_match('/^\d{9}$/D', $id) !== 1 => self::NINE_DIGITS,
            !self::isValid($id) => self::WRONG_DIGIT,
            default => null,
        };
    }

    public static function isValid(string $id): bool
    {
        if (preg_match('/^\d{9}$/D', $id) !== 1 || trim($id, '0') === '') {
            return false;
        }

        $sum = 0;

        for ($i = 0; $i < 9; $i++) {
            $digit = (int) $id[$i] * ($i % 2 === 0 ? 1 : 2);
            $sum += intdiv($digit, 10) + $digit % 10;
        }

        return $sum % 10 === 0;
    }
}
