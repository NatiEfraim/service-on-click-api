<?php

namespace App\Domain\Workflow;

use App\Enums\BookingStageEnum as Stage;
use App\Enums\BookingTypeEnum;
use App\Enums\RoleEnum;
use App\Enums\StatusBookingEnum as Status;

final class WorkflowMap
{
    public const RECEIVED = 'received';

    public const CANCEL_FREELY = 'free';
    public const CANCEL_WITH_APPROVAL = 'approval';

    private const NO_LONGER_GIVEN = [Status::PROCESSING, Status::PROCESSING_BY_CONTROL_OFFICER];

    private const GIVEN_ONLY_IN_THE_APPLICATION = [Status::VICE_APPROVER_APPROVED, Status::VICE_APPROVER_REJECTED];

    public function __construct(private readonly Workflow $workflow)
    {
    }

    public function stationIds(int $bookingTypeId): array
    {
        return array_keys($this->entryStatuses($bookingTypeId));
    }

    public function stationOf(Status $status, int $bookingTypeId): Stage
    {
        $stage = $this->workflow->stageOf($status, $bookingTypeId);

        return $stage->isWait() ? Stage::APPROVER : $stage;
    }

    public function fromStages(int $bookingTypeId): array
    {
        return [self::RECEIVED, ...array_slice($this->stationIds($bookingTypeId), 1, -1)];
    }

    public function toStages(int $bookingTypeId): array
    {
        return array_slice($this->stationIds($bookingTypeId), 1);
    }

    public function range(int $bookingTypeId, string $from, string $to): ?array
    {
        if (!in_array($from, $this->fromStages($bookingTypeId), true) || !in_array($to, $this->toStages($bookingTypeId), true)) {
            return null;
        }

        $stations = $this->stationIds($bookingTypeId);
        $start = $from === self::RECEIVED ? 0 : array_search($from, $stations, true);
        $end = array_search($to, $stations, true);

        if ($start >= $end) {
            return null;
        }

        return [
            'stations' => array_slice($stations, $start, $end - $start),
            'running' => $this->statusIdsAt($bookingTypeId, array_slice($stations, $start, $end - $start)),
            'before' => $this->statusIdsThatTell($bookingTypeId, array_slice($stations, 0, $start)),
            'since' => $this->statusIdsThatTell($bookingTypeId, array_slice($stations, $start)),
        ];
    }

    public function describe(int $bookingTypeId, array $statusIds, array $roles): array
    {
        $stations = [];

        foreach ($this->entryStatuses($bookingTypeId) as $station => $entry) {
            $moves = $this->moves($entry, $bookingTypeId, $roles);
            $here = array_values(array_filter(
                array_map(Status::from(...), $statusIds),
                fn (Status $status): bool => !$this->isWait($status, $bookingTypeId) && $this->stationOf($status, $bookingTypeId)->value === $station,
            ));

            $stations[] = [
                'id' => $station,
                'status_ids' => $this->valuesOf($here, $bookingTypeId, noLongerGiven: false),
                'old_status_ids' => $this->valuesOf($here, $bookingTypeId, noLongerGiven: true),
                'wait_status_ids' => array_values(array_filter(array_column($moves, 'status_id'), fn (int $id): bool => $this->isWait(Status::from($id), $bookingTypeId))),
                'moves' => $moves,
            ];
        }

        return [
            'stations' => $stations,
            'requester_cancel' => $this->requesterCancel($bookingTypeId, $statusIds),
        ];
    }

    public function passedBeforeStop(int $bookingTypeId, Status $stop, array $givenStatusIds): ?array
    {
        if ($this->workflow->hasRoute($bookingTypeId) || !$stop->isTerminal() || $stop === Status::COMPLETED) {
            return null;
        }

        $stations = array_slice($this->stationIds($bookingTypeId), 0, -1);

        if ($stop === Status::REJECTED) {
            return array_values(array_diff($stations, [Stage::REALIZATION->value]));
        }

        $reached = 0;

        foreach (array_intersect($givenStatusIds, $this->statusIdsThatTell($bookingTypeId, $stations)) as $statusId) {
            $reached = max($reached, (int) array_search($this->stationOf(Status::from((int) $statusId), $bookingTypeId)->value, $stations, true));
        }

        return array_slice($stations, 0, $reached);
    }

    private function entryStatuses(int $bookingTypeId): array
    {
        $entries = [];

        foreach ($this->statusesOfTheWay($bookingTypeId) as $status) {
            $entries[$this->stationOf($status, $bookingTypeId)->value] ??= $status;
        }

        return $entries;
    }

    private function statusesOfTheWay(int $bookingTypeId): array
    {
        $route = $this->workflow->routeFor($bookingTypeId);

        return match (true) {
            $route !== null => array_map(Status::from(...), $route->steps()),
            $this->workflow->isBarberBooking($bookingTypeId) => [Status::RECEIVED, Status::APPROVED_BY_BARBER],
            $this->workflow->hasControlOfficerStage($bookingTypeId) => [Status::RECEIVED, Status::CONTROL_OFFICER_APPROVED, Status::APPROVED, Status::COMPLETED],
            default => [Status::RECEIVED, Status::APPROVED, Status::COMPLETED],
        };
    }

    private function isWait(Status $status, int $bookingTypeId): bool
    {
        return $this->workflow->stageOf($status, $bookingTypeId)->isWait();
    }

    private function statusIdsAt(int $bookingTypeId, array $stations): array
    {
        return array_values(array_map(
            fn (Status $status): int => $status->value,
            array_filter(Status::cases(), fn (Status $status): bool => in_array($this->stationOf($status, $bookingTypeId)->value, $stations, true)),
        ));
    }

    private function statusIdsThatTell(int $bookingTypeId, array $stations): array
    {
        return array_values(array_filter($this->statusIdsAt($bookingTypeId, $stations), function (int $statusId) use ($bookingTypeId): bool {
            $status = Status::from($statusId);

            return $status !== Status::WAITING_FOR_CANCELLATION_APPROVAL && !$this->isWait($status, $bookingTypeId);
        }));
    }

    private function moves(Status $from, int $bookingTypeId, array $roles): array
    {
        $moves = [];

        foreach ($roles as $role) {
            $permission = $role->toPermissionEnum()->keyForId($bookingTypeId);

            foreach ($this->workflow->availableActions($from, [$permission], $bookingTypeId) as $action) {
                $status = $action['status'];

                $moves[$status->value] ??= [
                    'status_id' => $status->value,
                    'label' => $action['label'],
                    'to' => $this->isWait($status, $bookingTypeId) ? $this->stationOf($from, $bookingTypeId)->value : $this->stationOf($status, $bookingTypeId)->value,
                    'roles' => [],
                ];
                $moves[$status->value]['roles'][] = $role->toSpatieRoleName();
            }
        }

        return array_values($moves);
    }

    private function valuesOf(array $statuses, int $bookingTypeId, bool $noLongerGiven): array
    {
        $neverGiven = BookingTypeEnum::isMobileSyncedId($bookingTypeId) ? self::NO_LONGER_GIVEN : [...self::NO_LONGER_GIVEN, ...self::GIVEN_ONLY_IN_THE_APPLICATION];
        $isOld = fn (Status $status): bool => !$this->workflow->hasRoute($bookingTypeId) && in_array($status, $neverGiven, true);

        $values = array_filter($statuses, fn (Status $status): bool => $isOld($status) === $noLongerGiven);

        usort($values, fn (Status $a, Status $b): int => $a->getPosition() <=> $b->getPosition());

        return array_map(fn (Status $status): int => $status->value, $values);
    }

    private function requesterCancel(int $bookingTypeId, array $statusIds): ?string
    {
        if (!in_array(Status::CANCELED_BY_USER->value, $statusIds, true)) {
            return null;
        }

        return in_array($bookingTypeId, BookingTypeEnum::cancellationApprovalBookingTypeIds(), true) ? self::CANCEL_WITH_APPROVAL : self::CANCEL_FREELY;
    }
}
