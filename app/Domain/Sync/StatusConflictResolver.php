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
    public const KEEP = 'keep';

    public static function resolve(?int $base, int $local, int $incoming, ?int $incomingAt, ?int $localChangedAt, string $localSource, bool $isAppointment = false): string
    {
        $asksToCancel = $incoming === StatusBookingEnum::WAITING_FOR_CANCELLATION_APPROVAL->value;
        $asksAgain = $asksToCancel && $incomingAt !== null && $localChangedAt !== null && $incomingAt > $localChangedAt;

        if ($base !== null && $incoming === $base && !$asksAgain) {
            return self::NOOP;
        }

        if ($incoming === $local) {
            return self::CONFIRM;
        }

        if ($asksToCancel) {
            return StatusBookingEnum::from($local)->isTerminal() ? self::KEEP : self::APPLY;
        }

        if ($incoming === StatusBookingEnum::CANCELED_BY_USER->value) {
            return self::APPLY;
        }

        if ($incoming === StatusBookingEnum::COMPLETED->value && in_array($local, [StatusBookingEnum::APPROVED->value, StatusBookingEnum::APPROVED_BY_BARBER->value], true)) {
            return self::APPLY;
        }

        if ($isAppointment && ($outcome = self::resolveAppointment($local, $incoming)) !== null) {
            return $outcome;
        }

        $localMovedSinceBase = $localSource !== 'external' && $base !== $local;

        if (!$localMovedSinceBase) {
            return self::APPLY;
        }

        if (self::isDecision(StatusBookingEnum::from($incoming))) {
            return self::CONFLICT;
        }

        if ($incomingAt !== null && $localChangedAt !== null && $incomingAt < $localChangedAt) {
            return self::STALE;
        }

        return self::isDecision(StatusBookingEnum::from($local)) ? self::KEEP : self::CONFLICT;
    }

    private static function resolveAppointment(int $local, int $incoming): ?string
    {
        if (StatusBookingEnum::from($incoming)->isTerminal()) {
            return self::APPLY;
        }

        return StatusBookingEnum::from($local)->isTerminal() ? self::KEEP : null;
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
