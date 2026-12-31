<?php

namespace App\Domain\Metrics;

use App\Domain\Workflow\WorkflowMap;

final class TargetRule
{
    public function __construct(
        public readonly int $bookingTypeId,
        public readonly string $fromStage,
        public readonly string $toStage,
        public readonly float $hours,
        public readonly float $warnRatio,
        public readonly array $range,
        public readonly ?SubChoice $choice = null,
        public readonly array $choicesWithTheirOwn = [],
    ) {
    }

    public function startsAtOpening(): bool
    {
        return $this->fromStage === WorkflowMap::RECEIVED;
    }

    public function runsAt(int $statusId): bool
    {
        return in_array($statusId, $this->range['running'], true);
    }

    public function isFor(array $chosenKeys): bool
    {
        if ($this->choice !== null) {
            return isset($chosenKeys[$this->choice->key()]);
        }

        foreach ($this->choicesWithTheirOwn as $choice) {
            if (isset($chosenKeys[$choice->key()])) {
                return false;
            }
        }

        return true;
    }
}
