<?php

namespace App\Domain\Org;

/** Validation for units (fixed mobile-app letter code plus internal name) and departments. */
final class OrgRules
{
    /**
     * @param array{code?: string, name?: string} $data
     * @param array<int, array{code: string, name: string}> $others the other units
     * @return ?string Hebrew error, or null when valid
     */
    public static function validateUnit(array $data, array $others): ?string
    {
        $code = strtoupper(trim((string) ($data['code'] ?? '')));
        $name = trim((string) ($data['name'] ?? ''));

        if (!preg_match('/^[A-Z]{1,3}$/', $code)) {
            return 'האות של היחידה חייבת להיות 1 עד 3 אותיות באנגלית';
        }

        if ($error = self::validateName($name)) {
            return $error;
        }

        foreach ($others as $other) {
            if (strtoupper($other['code']) === $code) {
                return "האות {$code} כבר משויכת ליחידה אחרת";
            }

            if (mb_strtolower(trim($other['name'])) === mb_strtolower($name)) {
                return 'כבר קיימת יחידה בשם זה';
            }
        }

        return null;
    }

    /** @param array{name?: string} $data @param array<int, array{name: string}> $siblings the other departments of the unit @return ?string */
    public static function validateDepartment(array $data, array $siblings): ?string
    {
        $name = trim((string) ($data['name'] ?? ''));

        if ($error = self::validateName($name)) {
            return $error;
        }

        foreach ($siblings as $sibling) {
            if (mb_strtolower(trim($sibling['name'])) === mb_strtolower($name)) {
                return 'כבר קיימת ביחידה מחלקה בשם זה';
            }
        }

        return null;
    }

    /** A department with people in it cannot be deactivated until they are moved. */
    public static function canDeactivateDepartment(int $activeUsers): ?string
    {
        return $activeUsers > 0 ? "למחלקה משויכים {$activeUsers} משתמשים פעילים. יש להעביר אותם למחלקה אחרת לפני ההשבתה" : null;
    }

    /**
     * The future-export fields (2026-12-01), units and departments alike: a technical English name, a short latin
     * code name (departments only - a unit's code name IS its letter) and a stable positive numeric code. All optional.
     * @param array{name_en?: ?string, code_name?: ?string, code_num?: int|string|null} $data
     * @param array<int, int> $takenCodeNums code_nums the OTHER rows of the same table already set
     * @return ?string Hebrew error, or null when valid
     */
    public static function validateExportCodes(array $data, array $takenCodeNums = [], bool $withCodeName = false): ?string
    {
        $nameEn = trim((string) ($data['name_en'] ?? ''));

        if ($nameEn !== '' && (mb_strlen($nameEn) > 100 || !preg_match('/^[A-Za-z0-9 _.\-]+$/', $nameEn))) {
            return 'השם באנגלית יכול להכיל אותיות באנגלית, ספרות, רווח והסימנים _ . - בלבד, עד 100 תווים';
        }

        if ($withCodeName) {
            $codeName = trim((string) ($data['code_name'] ?? ''));

            if ($codeName !== '' && !preg_match('/^[A-Za-z0-9_\-]{1,10}$/', $codeName)) {
                return 'קוד השם יכול להכיל עד 10 אותיות באנגלית, ספרות, מקף וקו תחתון';
            }
        }

        if (array_key_exists('code_num', $data) && $data['code_num'] !== null && $data['code_num'] !== '') {
            $codeNum = filter_var($data['code_num'], FILTER_VALIDATE_INT);

            if ($codeNum === false || $codeNum < 1 || $codeNum > 999999999) {
                return 'הקוד המספרי חייב להיות מספר חיובי';
            }

            if (in_array($codeNum, $takenCodeNums, true)) {
                return "הקוד המספרי {$codeNum} כבר בשימוש";
            }
        }

        return null;
    }

    private static function validateName(string $name): ?string
    {
        if (mb_strlen($name) < 2 || mb_strlen($name) > 40) {
            return 'השם חייב להכיל בין 2 ל-40 תווים';
        }

        if (!preg_match('/^[\p{Hebrew}a-zA-Z0-9\s"\'\-\.\/]+$/u', $name)) {
            return 'השם יכול להכיל אותיות, ספרות וסימנים בסיסיים בלבד';
        }

        return null;
    }
}
