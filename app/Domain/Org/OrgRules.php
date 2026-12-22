<?php

namespace App\Domain\Org;

final class OrgRules
{
    /** A unit's letter is also its name in the application (2026-12-22): 1 to 4 capital English letters. */
    public const UNIT_CODE_MAX = 4;

    public const UNIT_CODE_ERROR = 'אות היחידה היא שמה באפליקציה: 1 עד 4 אותיות גדולות באנגלית';

    /** A unit name taken from Vatican: units.internal_name holds up to this many characters. */
    public const VATICAN_NAME_MAX = 100;

    /** @param bool $fromVatican the name is Vatican's own (picked from its list, not typed): only its length is checked */
    public static function validateUnit(array $data, array $others, bool $fromVatican = false): ?string
    {
        $code = strtoupper(trim((string) ($data['code'] ?? '')));
        $name = trim((string) ($data['name'] ?? ''));

        if (!preg_match('/^[A-Z]{1,' . self::UNIT_CODE_MAX . '}$/D', $code)) {
            return self::UNIT_CODE_ERROR;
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
        $name = self::plainQuotes((string) ($data['name'] ?? ''));

        if (mb_strlen($name) < 2 || mb_strlen($name) > self::APPLICATION_NAME_MAX) {
            return self::NAME_LENGTH_ERROR;
        }

        // The internal name stays here, but the screen offers it as the application name too: the same characters for both.
        if (self::exportableName($name) === null) {
            return self::DEPARTMENT_NAME_ERROR;
        }

        foreach ($siblings as $sibling) {
            if (mb_strtolower(self::plainQuotes($sibling['name'])) === mb_strtolower($name)) {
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

    /**
     * The characters of a name in the org file, one for one the list of its schema (ORG_NAME_PATTERN in the mobile's
     * UnitsJsonValidationService). A single name with a sign outside it has the WHOLE file refused there.
     */
    private const APPLICATION_NAME_PATTERN = '/^[א-תA-Za-z0-9 _.\'"\/():!@#$%-]+$/uD';

    private const APPLICATION_NAME_CHARACTERS = 'אותיות בעברית ובאנגלית, ספרות, רווח והסימנים _ - . \' " / ( ) : ! @ # $ %';

    public const APPLICATION_NAME_ERROR = 'השם באפליקציה יכול להכיל עד 40 תווים: ' . self::APPLICATION_NAME_CHARACTERS;

    private const DEPARTMENT_NAME_ERROR = 'שם המחלקה יכול להכיל רק ' . self::APPLICATION_NAME_CHARACTERS;

    private const NAME_LENGTH_ERROR = 'השם חייב להכיל בין 2 ל-40 תווים';

    /** The Hebrew marks ׳ and ״ are outside the schema's list: saved and sent as ' and ". */
    public static function plainQuotes(string $name): string
    {
        return trim(strtr($name, ['׳' => "'", '״' => '"']));
    }

    /** The name as the org file may carry it, or null when its schema would refuse it. */
    public static function exportableName(?string $name): ?string
    {
        $name = self::plainQuotes((string) $name);

        return mb_strlen($name) <= self::APPLICATION_NAME_MAX && preg_match(self::APPLICATION_NAME_PATTERN, $name) === 1 ? $name : null;
    }

    /** The id range of both schemas (b2r and r2b) since 2026-12-14: a larger number would have the whole file refused. */
    public const APPLICATION_ID_MAX = 9999;

    /**
     * The two fields the mobile application knows a unit or a department by, and the English name beside them.
     *
     * application_name: what the org file may carry (exportableName()), and no two rows of the same list may answer to
     * the same one (units: any other unit; departments: another department of the same unit), whatever the letter case.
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

        $applicationName = self::plainQuotes((string) ($data['application_name'] ?? ''));

        if ($applicationName !== '') {
            if (self::exportableName($applicationName) === null) {
                return self::APPLICATION_NAME_ERROR;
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
            return self::NAME_LENGTH_ERROR;
        }

        if (!preg_match('/^[\p{Hebrew}a-zA-Z0-9\s"\'\-\.\/]+$/u', $name)) {
            return 'השם יכול להכיל אותיות, ספרות וסימנים בסיסיים בלבד';
        }

        return null;
    }
}
