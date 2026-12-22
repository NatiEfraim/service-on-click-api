<?php

namespace App\Domain\Workflow\Routes;

use App\Domain\Workflow\Transition;
use App\Domain\Workflow\TypeRoute;
use App\Enums\BookingStageEnum;
use App\Enums\BookingTypeEnum;
use App\Enums\RoleEnum;
use App\Enums\StatusBookingEnum as Status;

final class IctServiceDeskRoute implements TypeRoute
{
    public function __construct(private readonly bool $infosecGate = false)
    {
    }

    public static function bookingTypes(): array
    {
        return BookingTypeEnum::ictCases();
    }

    public static function bookingTypeIds(): array
    {
        return array_values(array_filter(array_map(
            fn (BookingTypeEnum $type): ?int => $type->getBookingTypeId(),
            self::bookingTypes(),
        )));
    }

    public function key(): string
    {
        return $this->infosecGate ? 'ict_infosec_gated' : 'ict_service_desk';
    }

    public function hasInfosecGate(): bool
    {
        return $this->infosecGate;
    }

    public function initialStatus(): int
    {
        return Status::RECEIVED->value;
    }

    public function gatedInitialStatus(): int
    {
        return Status::AWAITING_INFOSEC_APPROVAL->value;
    }

    public function statusIds(): array
    {
        return [
            ...$this->steps(),
            Status::CANCELED_BY_APPROVER->value,
            Status::CANCELED_BY_USER->value,
            ...($this->infosecGate ? [Status::REJECTED->value] : []),
        ];
    }

    public function steps(): array
    {
        return [
            ...($this->infosecGate ? [Status::AWAITING_INFOSEC_APPROVAL->value] : []),
            Status::RECEIVED->value,
            Status::IN_SERVICE_DESK->value,
            Status::COMPLETED->value,
        ];
    }

    public function terminalStatuses(): array
    {
        return [
            Status::COMPLETED->value,
            Status::CANCELED_BY_APPROVER->value,
            Status::CANCELED_BY_USER->value,
            ...($this->infosecGate ? [Status::REJECTED->value] : []),
        ];
    }

    public function successStatus(): int
    {
        return Status::COMPLETED->value;
    }

    public function stageOf(int $statusId): BookingStageEnum
    {
        $status = Status::tryFrom($statusId);

        if ($status === null || $status->isTerminal()) {
            return BookingStageEnum::CLOSED;
        }

        return match ($status) {
            Status::AWAITING_INFOSEC_APPROVAL => BookingStageEnum::INFOSEC_APPROVAL,
            Status::IN_SERVICE_DESK => BookingStageEnum::SERVICE_DESK_HANDLING,
            default => BookingStageEnum::SERVICE_DESK_QUEUE,
        };
    }

    public function roles(): array
    {
        return [
            RoleEnum::VICE_APPROVER,
            RoleEnum::ADMIN_ICT,
            ...($this->infosecGate ? [RoleEnum::INFOSEC_OFFICER] : []),
        ];
    }

    public function ownerRole(): RoleEnum
    {
        return RoleEnum::ADMIN_ICT;
    }

    public function requesterRole(): RoleEnum
    {
        return RoleEnum::USER;
    }

    public function transitions(): array
    {
        $desk = [RoleEnum::VICE_APPROVER, RoleEnum::ADMIN_ICT];
        $commander = [RoleEnum::ADMIN_ICT];
        $received = Status::RECEIVED->value;
        $handling = Status::IN_SERVICE_DESK->value;
        $completed = Status::COMPLETED->value;
        $notDone = Status::CANCELED_BY_APPROVER->value;

        $transitions = [
            new Transition(from: $received, to: $handling, roles: $desk, label: 'לקיחה לטיפול', assignsActor: true),
            new Transition(from: $received, to: $completed, roles: $desk, label: 'סגירת פנייה - טופלה', direction: Transition::DIRECTION_CLOSE),
            new Transition(from: $received, to: $notDone, roles: $desk, label: 'סגירה ללא ביצוע', direction: Transition::DIRECTION_REJECT, commentRequired: true),
            new Transition(from: $handling, to: $completed, roles: $desk, label: 'סגירת פנייה - טופלה', direction: Transition::DIRECTION_CLOSE),
            new Transition(from: $handling, to: $notDone, roles: $desk, label: 'סגירה ללא ביצוע', direction: Transition::DIRECTION_REJECT, commentRequired: true),
            new Transition(from: $handling, to: $received, roles: $desk, label: 'החזרה לאחור - החזרה לתור', direction: Transition::DIRECTION_BACK, releasesHandler: true),
            new Transition(from: $completed, to: $handling, roles: $commander, label: 'פתיחה מחדש', direction: Transition::DIRECTION_BACK, commentRequired: true),
            new Transition(from: $notDone, to: $handling, roles: $commander, label: 'פתיחה מחדש', direction: Transition::DIRECTION_BACK, commentRequired: true),
            new Transition(from: $received, to: $handling, roles: [], label: 'טופל אוטומטית', auto: Transition::AUTO_AUTOMATION),
        ];

        if ($this->infosecGate) {
            $officer = [RoleEnum::INFOSEC_OFFICER];
            $waiting = Status::AWAITING_INFOSEC_APPROVAL->value;

            $transitions[] = new Transition(from: $waiting, to: $received, roles: $officer, label: 'אישור ביטחון מידע - העברה למוקד');
            $transitions[] = new Transition(from: $waiting, to: Status::REJECTED->value, roles: $officer, label: 'דחיית הבקשה', direction: Transition::DIRECTION_REJECT, commentRequired: true);
        }

        return $transitions;
    }

    public function transitionsFrom(int $statusId): array
    {
        $from = $this->normalize($statusId);

        return array_values(array_filter($this->transitions(), fn (Transition $transition): bool => $transition->from === $from));
    }

    public function assignment(): array
    {
        return [
            'statuses' => [Status::RECEIVED->value, Status::IN_SERVICE_DESK->value],
            'assigners' => [RoleEnum::ADMIN_ICT],
            'candidates' => [RoleEnum::VICE_APPROVER, RoleEnum::ADMIN_ICT],
            'self' => [RoleEnum::VICE_APPROVER],
        ];
    }

    public function handlerFieldStatuses(): array
    {
        return [];
    }

    public function dueFields(): ?array
    {
        return null;
    }

    public function normalize(int $statusId): int
    {
        $status = Status::tryFrom($statusId);

        if ($status === null) {
            return $this->initialStatus();
        }

        if (in_array($statusId, $this->statusIds(), true) || $status->isTerminal()) {
            return $statusId;
        }

        return $this->initialStatus();
    }
}
