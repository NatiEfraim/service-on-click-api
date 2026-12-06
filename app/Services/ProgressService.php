<?php

namespace App\Services;

use App\Domain\Workflow\TypeRoute;
use App\Domain\Workflow\Workflow;
use App\Enums\StatusBookingEnum;
use App\Models\ApplicationLog;
use App\Models\Booking;
use App\Models\Status;

class ProgressService
{
    public const STATE_DONE = 'done';
    public const STATE_CURRENT = 'current';
    public const STATE_UPCOMING = 'upcoming';
    public const STATE_REJECTED = 'rejected';

    public function __construct(private readonly Workflow $workflow)
    {
    }

    public function progress(Booking $booking): ?array
    {
        $route = $this->workflow->routeFor((int) $booking->booking_type_id);

        if ($route === null) {
            return null;
        }

        $steps = $this->stepsOf($booking, $route);
        $labels = Status::query()->whereIn('id', [...$steps, StatusBookingEnum::REJECTED->value])->pluck('display_name', 'id');
        $at = $this->latestEntryPerStatus($booking);
        $currentStatusId = (int) $booking->status_id;
        $rejected = $currentStatusId === StatusBookingEnum::REJECTED->value;

        $reached = array_search($currentStatusId, $steps, true);

        if ($reached === false) {
            $reached = 0;

            if ($rejected) {
                foreach ($steps as $index => $statusId) {
                    if (isset($at[$statusId])) {
                        $reached = $index;
                    }
                }
            }
        }

        $rows = [[
            'key' => 'submitted',
            'label' => 'הוגשה',
            'state' => self::STATE_DONE,
            'at' => $booking->openedAt()->toIso8601String(),
        ]];

        foreach ($steps as $index => $statusId) {
            $status = StatusBookingEnum::from($statusId);

            if ($rejected) {
                $state = $index <= $reached ? self::STATE_DONE : self::STATE_UPCOMING;
            } elseif ($index < $reached || ($index === $reached && $statusId === $route->successStatus() && $currentStatusId === $statusId)) {
                $state = self::STATE_DONE;
            } elseif ($index === $reached) {
                $state = self::STATE_CURRENT;
            } else {
                $state = self::STATE_UPCOMING;
            }

            $when = $at[$statusId] ?? ($currentStatusId === $statusId ? $booking->statusSince()->toIso8601String() : null);

            $rows[] = [
                'key' => $status->getStatusName(),
                'status_id' => $statusId,
                'label' => $labels[$statusId] ?? $status->getDashboardDisplayName(),
                'state' => $state,
                'at' => $state === self::STATE_UPCOMING ? null : $when,
            ];
        }

        if ($rejected) {
            $rows[] = [
                'key' => 'rejected',
                'status_id' => StatusBookingEnum::REJECTED->value,
                'label' => $labels[StatusBookingEnum::REJECTED->value] ?? StatusBookingEnum::REJECTED->getDashboardDisplayName(),
                'state' => self::STATE_REJECTED,
                'at' => $at[StatusBookingEnum::REJECTED->value] ?? $booking->statusSince()->toIso8601String(),
            ];
        }

        return $rows;
    }

    /**
     * The steps this booking actually walks. A תקשוב request the gate waved straight through never visited ביטחון
     * מידע, so its bar must not show that step at all - let alone as one it passed.
     *
     * @return array<int, int>
     */
    private function stepsOf(Booking $booking, TypeRoute $route): array
    {
        $steps = $route->steps();

        if ((bool) $booking->needs_infosec_approval) {
            return $steps;
        }

        return array_values(array_filter(
            $steps,
            fn (int $statusId): bool => $statusId !== StatusBookingEnum::AWAITING_INFOSEC_APPROVAL->value,
        ));
    }

    private function latestEntryPerStatus(Booking $booking): array
    {
        $logs = $booking->relationLoaded('applicationLog')
            ? $booking->applicationLog->sortBy([['created_at', 'asc'], ['id', 'asc']])
            : ApplicationLog::query()->where('booking_id', $booking->id)->orderBy('created_at')->orderBy('id')->get();

        $at = [];

        foreach ($logs as $log) {
            if ($log->status_id !== null && $log->created_at !== null) {
                $at[(int) $log->status_id] = $log->created_at->toIso8601String();
            }
        }

        return $at;
    }
}
