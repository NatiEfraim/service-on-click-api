<?php

namespace App\Domain\Sync;

use App\Enums\StatusBookingEnum;

final class StatusConflictResolver
{
    public const NOOP = 'noop';
    public const CONFIRM = 'confirm';
    public const APPLY = 'apply';
    public const STALE = 'stale';
    public const CONFLICT = 'conflict';

    public static function resolve(?int $base, int $local, int $incoming, ?int $incomingAt, ?int $localChangedAt, string $localSource): string
    {
        if ($base !== null && $incoming === $base) {
            return self::NOOP;
        }

        if ($incoming === $local) {
            return self::CONFIRM;
        }

        if ($incoming === StatusBookingEnum::CANCELED_BY_USER->value) {
            return self::APPLY;
        }

        // We approved and the mobile app carried it on to completion.
        if ($incoming === StatusBookingEnum::COMPLETED->value && in_array($local, [StatusBookingEnum::APPROVED->value, StatusBookingEnum::APPROVED_BY_BARBER->value], true)) {
            return self::APPLY;
        }

        $localMovedSinceBase = $localSource !== 'external' && $base !== $local;

        if (!$localMovedSinceBase) {
            return self::APPLY;
        }

        if ($incomingAt !== null && $localChangedAt !== null && $incomingAt < $localChangedAt && !self::isDecision(StatusBookingEnum::from($incoming))) {
            return self::STALE;
        }

        return self::CONFLICT;
    }

    private static function isDecision(StatusBookingEnum $status): bool
    {
        return $status->isTerminal() || in_array($status, [StatusBookingEnum::APPROVED, StatusBookingEnum::APPROVED_BY_BARBER], true);
    }

    public static function canKeepInternal(int $externalStatus): bool
    {
        return $externalStatus !== StatusBookingEnum::CANCELED_BY_USER->value;
    }
}
