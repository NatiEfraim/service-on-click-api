<?php

namespace App\Domain\Workflow\Routes;

final class ClearanceGrantFields
{
    // Requester section (פרטים נוספים).
    public const PERSONAL_ID = 'personal_id';
    public const PERSONAL_NUMBER = 'personal_number';
    public const FIRST_NAME = 'first_name';
    public const LAST_NAME = 'last_name';
    public const RANK = 'rank';
    public const REQUESTED_LEVEL = 'requested_level';

    // Handler section (למילוי על ידי גורמים רלוונטיים).
    public const INTERVIEW_LOCATION = 'interview_location';
    public const INTERVIEW_DATE = 'interview_date';
    public const INTERVIEW_TIME = 'interview_time';

    public static function interviewFields(): array
    {
        return [self::INTERVIEW_LOCATION, self::INTERVIEW_DATE, self::INTERVIEW_TIME];
    }
}
