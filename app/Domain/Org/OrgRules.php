<?php

namespace App\Domain\Org;

final class OrgRules
{
    /** A unit name taken from Vatican: units.internal_name holds up to this many characters. */
    public const VATICAN_NAME_MAX = 100;

    /** @param bool $fromVatican the name is Vatican's own (picked from its list, not typed): only its length is checked */
    public static function validateUnit(array $data, array $others, bool $fromVatican = false): ?string
    {
        $code = strtoupper(trim((string) ($data['code'] ?? '')));
        $name = trim((string) ($data['name'] ?? ''));

        if (!preg_match('/^[A-Z]{1,3}$/', $code)) {
            return 'האות של היחידה חייבת להיות 1 עד 3 אותיות באנגלית';
        }

        if ($fromVatican) {
            if ($name === '' || mb_strlen($name) > self::VATICAN_NAME_MAX) {
                return 'שם היחידה מ-Vatican ריק או ארוך מדי';
            }
        } elseif ($error = self::validateName($name)) {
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

    public static function canDeactivateDepartment(int $activeUsers): ?string
    {
        return $activeUsers > 0 ? "למחלקה משויכים {$activeUsers} משתמשים פעילים. יש להעביר אותם למחלקה אחרת לפני ההשבתה" : null;
    }

    public const APPLICATION_NAME_MAX = 40;

    /** The id range of both schemas (b2r and r2b) since 2026-12-14: a larger number would have the whole file refused. */
    public const APPLICATION_ID_MAX = 9999;

    /**
     * The two fields the mobile application knows a unit or a department by, and the English name beside them.
     *
     * application_name: up to 40 characters - Hebrew letters (א-ת, with ׳ and ״), English letters, digits, a space and
     * _ - . ' " / - and no two rows of the same list may answer to the same one (units: any other unit; departments:
     * another department of the same unit), whatever the letter case. The characters are spelled out one by one, not
     * as "any Hebrew character", because the mobile side validates the org file against the very same list: a name
     * with a vowel point or any other sign outside it would have the whole file refused there.
     * application_id: a whole number from 1 to 9,999 that no other row of the table answers to.
     *
     * @param array<int, int>    $takenApplicationIds   what the OTHER rows answer to
     * @param array<int, string> $takenApplicationNames the application names of the OTHER rows of the same list
     */
    public static function validateApplicationFields(array $data, array $takenApplicationIds = [], array $takenApplicationNames = []): ?string
    {
        $nameEn = trim((string) ($data['name_en'] ?? ''));

        if ($nameEn !== '' && (mb_strlen($nameEn) > 100 || !preg_match('/^[A-Za-z0-9 _.\-]+$/', $nameEn))) {
            return 'השם באנגלית יכול להכיל אותיות באנגלית, ספרות, רווח והסימנים _ . - בלבד, עד 100 תווים';
        }

        $applicationName = trim((string) ($data['application_name'] ?? ''));

        if ($applicationName !== '') {
            if (mb_strlen($applicationName) > self::APPLICATION_NAME_MAX || !preg_match('/^[א-ת׳״A-Za-z0-9 _.\-\'"\/]+$/u', $applicationName)) {
                return 'השם באפליקציה יכול להכיל עד 40 תווים: אותיות, ספרות, רווח והסימנים _ - . \' " /';
            }

            foreach ($takenApplicationNames as $taken) {
                if (mb_strtolower(trim((string) $taken)) === mb_strtolower($applicationName)) {
                    return "השם באפליקציה {$applicationName} כבר בשימוש";
                }
            }
        }

        if (array_key_exists('application_id', $data) && $data['application_id'] !== null && $data['application_id'] !== '') {
            $applicationId = filter_var($data['application_id'], FILTER_VALIDATE_INT);

            if ($applicationId === false || $applicationId < 1 || $applicationId > self::APPLICATION_ID_MAX) {
                return 'המזהה באפליקציה חייב להיות מספר שלם בין 1 ל-' . self::APPLICATION_ID_MAX;
            }

            if (in_array($applicationId, $takenApplicationIds, true)) {
                return "המזהה באפליקציה {$applicationId} כבר בשימוש";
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
