<?php

namespace App\Domain\Workflow;

use App\Enums\BookingStageEnum;
use App\Enums\RoleEnum;

interface TypeRoute
{
    public function key(): string;

    /** The status a new request is created in. */
    public function initialStatus(): int;

    public function statusIds(): array;

    public function steps(): array;

    public function terminalStatuses(): array;

    /** The status that counts as "done" (the successful end). */
    public function successStatus(): int;

    public function stageOf(int $statusId): BookingStageEnum;

    public function roles(): array;

    public function ownerRole(): RoleEnum;

    /** The role that submits a request of this type. */
    public function requesterRole(): RoleEnum;

    /** @return array<int, Transition> */
    public function transitions(): array;

    public function transitionsFrom(int $statusId): array;

    public function assignment(): array;

    public function handlerFieldStatuses(): array;

    public function dueFields(): ?array;
}
