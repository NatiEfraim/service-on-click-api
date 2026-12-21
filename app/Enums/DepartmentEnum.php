<?php

namespace App\Enums;

enum DepartmentEnum: int
{
    case BORDERS_AND_EXPOSURE = 1;
    case ECONOMY_AND_HQ = 2;
    case STRIKE_AND_FIRE = 3;
    case ROBOTICS_AND_MANEUVER = 4;
    case LID = 5;
    case ADERET = 6;

    /** The name the department is seeded with, e.g. "תקיפה ואש"; the super admin may rename it, so screens read departments.name. */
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

    public static function normalizeName(?string $name): string
    {
        return preg_replace('/[\s"\'״׳]+/u', '', (string) $name) ?? '';
    }
}
