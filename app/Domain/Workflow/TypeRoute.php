<?php

namespace App\Domain\Workflow;

use App\Enums\BookingStageEnum;
use App\Enums\RoleEnum;

interface TypeRoute
{
    public function key(): string;

    public function initialStatus(): int;

    public function statusIds(): array;

    public function steps(): array;

    public function terminalStatuses(): array;

    public function successStatus(): int;

    public function stageOf(int $statusId): BookingStageEnum;

    public function roles(): array;

    public function ownerRole(): RoleEnum;

    public function requesterRole(): RoleEnum;

    public function transitions(): array;

    public function transitionsFrom(int $statusId): array;

    public function assignment(): array;

    public function handlerFieldStatuses(): array;

    public function dueFields(): ?array;
}
