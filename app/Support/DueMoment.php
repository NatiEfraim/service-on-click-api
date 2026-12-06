<?php

namespace App\Support;

use App\Domain\Workflow\Transition;
use App\Domain\Workflow\TypeRoute;
use Carbon\CarbonImmutable;

final class DueMoment
{
    public static function for(TypeRoute $route, int $statusId, array $valuesByFieldName, ?string $timezone = null): ?CarbonImmutable
    {
        if (!self::statusHasDueTransition($route, $statusId)) {
            return null;
        }

        $fields = $route->dueFields();

        if ($fields === null) {
            return null;
        }

        $date = trim((string) ($valuesByFieldName[$fields['date']] ?? ''));
        $time = trim((string) ($valuesByFieldName[$fields['time']] ?? ''));

        if ($date === '' || $time === '') {
            return null;
        }

        try {
            $moment = CarbonImmutable::createFromFormat('Y-m-d H:i', "{$date} {$time}", $timezone ?: config('workflow.clearance.timezone', 'Asia/Jerusalem'));
        } catch (\Throwable) {
            return null;
        }

        return $moment === false ? null : $moment->utc();
    }

    public static function statusHasDueTransition(TypeRoute $route, int $statusId): bool
    {
        foreach ($route->transitions() as $transition) {
            if ($transition->auto === Transition::AUTO_DUE && $transition->from === $statusId) {
                return true;
            }
        }

        return false;
    }
}
