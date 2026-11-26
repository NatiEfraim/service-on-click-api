<?php

namespace App\Enums;

/**
 * The departments (מחלקות) of the רמ"ד תו"ב, with ids SHARED by service-on-click-mobile-api and service-on-click-api:
 * the same id means the same department in both databases, in the users file, in the bookings file and in the xlsx.
 * Never renumber a case - add new departments at the end.
 */
enum DepartmentEnum: int
{
    case BORDERS_AND_EXPOSURE = 1;
    case ECONOMY_AND_HQ = 2;
    case STRIKE_AND_FIRE = 3;
    case ROBOTICS_AND_MANEUVER = 4;
    case LID = 5;
    case ADERET = 6;

    /** The department name, e.g. "תקיפה ואש". */
    public function displayName(): string
    {
        return match ($this) {
            self::BORDERS_AND_EXPOSURE => 'גבולות וחשיפה',
            self::ECONOMY_AND_HQ => 'משקים ומטה',
            self::STRIKE_AND_FIRE => 'תקיפה ואש',
            self::ROBOTICS_AND_MANEUVER => 'רובוטיקה ותמרון',
            self::LID => 'לי"ד',
            self::ADERET => 'אדר"ת',
        };
    }

    /** The department by its name, ignoring quotes and spaces: "ליד", "לי\"ד" and "לי״ד" are all LID. */
    public static function fromName(?string $name): ?self
    {
        $wanted = self::normalizeName($name);

        if ($wanted === '') {
            return null;
        }

        foreach (self::cases() as $department) {
            if (self::normalizeName($department->displayName()) === $wanted) {
                return $department;
            }
        }

        return null;
    }

    private static function normalizeName(?string $name): string
    {
        return preg_replace('/[\s"\'״׳]+/u', '', (string) $name) ?? '';
    }
}
