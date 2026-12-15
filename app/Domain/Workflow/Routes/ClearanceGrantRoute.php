<?php

namespace App\Domain\Workflow\Routes;

use App\Domain\Workflow\Transition;
use App\Domain\Workflow\TypeRoute;
use App\Enums\BookingStageEnum;
use App\Enums\RoleEnum;
use App\Enums\StatusBookingEnum as Status;

final class ClearanceGrantRoute implements TypeRoute
{
    public function key(): string
    {
        return 'clearance_grant';
    }

    public function initialStatus(): int
    {
        return Status::INTERVIEW_ASSIGNMENT->value;
    }

    public function statusIds(): array
    {
        return [...$this->steps(), Status::REJECTED->value];
    }

    public function steps(): array
    {
        return [
            Status::INTERVIEW_ASSIGNMENT->value,
            Status::INTERVIEW_SCHEDULED->value,
            Status::INTERVIEWED->value,
            Status::AWAITING_CLEARANCE->value,
            Status::CLEARANCE_GRANTED->value,
        ];
    }

    public function terminalStatuses(): array
    {
        return [Status::CLEARANCE_GRANTED->value, Status::REJECTED->value];
    }

    public function successStatus(): int
    {
        return Status::CLEARANCE_GRANTED->value;
    }

    public function stageOf(int $statusId): BookingStageEnum
    {
        $status = Status::tryFrom($statusId);

        if ($status === null || $status->isTerminal()) {
            return BookingStageEnum::CLOSED;
        }

        return match ($status) {
            Status::INTERVIEW_SCHEDULED => BookingStageEnum::INTERVIEW_SCHEDULED,
            Status::INTERVIEWED => BookingStageEnum::INTERVIEWED,
            Status::AWAITING_CLEARANCE => BookingStageEnum::AWAITING_CLEARANCE,
            default => BookingStageEnum::INTERVIEW_ASSIGNMENT,
        };
    }

    public function roles(): array
    {
        return [RoleEnum::INFOSEC_OFFICER, RoleEnum::INTERVIEW_COORDINATOR, RoleEnum::ADMIN_INFOSEC];
    }

    public function ownerRole(): RoleEnum
    {
        return RoleEnum::INFOSEC_OFFICER;
    }

    public function requesterRole(): RoleEnum
    {
        return RoleEnum::DEPARTMENT_SECURITY_OFFICER;
    }

    public function transitions(): array
    {
        $officer = RoleEnum::INFOSEC_OFFICER;
        $coordinator = RoleEnum::INTERVIEW_COORDINATOR;
        $interview = ClearanceGrantFields::interviewFields();

        return [
            new Transition(from: Status::INTERVIEW_ASSIGNMENT->value, to: Status::INTERVIEW_SCHEDULED->value, roles: [$officer, $coordinator], label: 'נקבע מול המועמד', requiresHandler: true, requiredFields: $interview),
            // T2: the interview moment has passed (scheduler), or the officer says it already happened.
            new Transition(from: Status::INTERVIEW_SCHEDULED->value, to: Status::INTERVIEWED->value, roles: [], label: 'תוחקר', auto: Transition::AUTO_DUE),
            new Transition(from: Status::INTERVIEW_SCHEDULED->value, to: Status::INTERVIEWED->value, roles: [$officer, $coordinator], label: 'התחקיר בוצע'),
            new Transition(from: Status::INTERVIEWED->value, to: Status::AWAITING_CLEARANCE->value, roles: [$officer, $coordinator], label: 'התחקיר בוצע - העברה להכשר'),
            new Transition(from: Status::AWAITING_CLEARANCE->value, to: Status::CLEARANCE_GRANTED->value, roles: [], label: 'קיבל הכשר ביטחוני', direction: Transition::DIRECTION_CLOSE, auto: Transition::AUTO_REGISTRY),
            // T5: במ confirms the clearance was recorded.
            new Transition(from: Status::AWAITING_CLEARANCE->value, to: Status::CLEARANCE_GRANTED->value, roles: [$officer], label: 'הסיווג נקלט בוותיקן - סגירת פנייה', direction: Transition::DIRECTION_CLOSE),
            ...array_map(
                fn (Status $from): Transition => new Transition(from: $from->value, to: Status::INTERVIEW_ASSIGNMENT->value, roles: [$officer], label: 'החזרה להקצאה לתחקיר', direction: Transition::DIRECTION_BACK, commentRequired: true, clearsFields: $interview),
                [Status::INTERVIEW_SCHEDULED, Status::INTERVIEWED, Status::AWAITING_CLEARANCE],
            ),
            // T7: the request is refused.
            ...array_map(
                fn (Status $from): Transition => new Transition(from: $from->value, to: Status::REJECTED->value, roles: [$officer], label: 'דחיית הבקשה', direction: Transition::DIRECTION_REJECT, commentRequired: true),
                [Status::INTERVIEW_ASSIGNMENT, Status::INTERVIEW_SCHEDULED, Status::INTERVIEWED, Status::AWAITING_CLEARANCE],
            ),
        ];
    }

    public function transitionsFrom(int $statusId): array
    {
        $from = $this->normalize($statusId);

        return array_values(array_filter($this->transitions(), fn (Transition $transition): bool => $transition->from === $from));
    }

    public function assignment(): array
    {
        return [
            'statuses' => [Status::INTERVIEW_ASSIGNMENT->value, Status::INTERVIEW_SCHEDULED->value, Status::INTERVIEWED->value, Status::AWAITING_CLEARANCE->value],
            'assigners' => [RoleEnum::INFOSEC_OFFICER],
            'candidates' => [RoleEnum::INTERVIEW_COORDINATOR, RoleEnum::INFOSEC_OFFICER],
            'self' => [RoleEnum::INTERVIEW_COORDINATOR],
        ];
    }

    public function handlerFieldStatuses(): array
    {
        $both = [RoleEnum::INFOSEC_OFFICER, RoleEnum::INTERVIEW_COORDINATOR];

        return [
            Status::INTERVIEW_ASSIGNMENT->value => $both,
            Status::INTERVIEW_SCHEDULED->value => $both,
        ];
    }

    public function dueFields(): ?array
    {
        return ['date' => ClearanceGrantFields::INTERVIEW_DATE, 'time' => ClearanceGrantFields::INTERVIEW_TIME];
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
