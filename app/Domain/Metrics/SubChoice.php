<?php

namespace App\Domain\Metrics;

final class SubChoice
{
    public function __construct(
        public readonly ?int $formFieldId,
        public readonly ?int $optionFieldId,
        public readonly string $label,
        public readonly string $question,
        public readonly bool $isActive,
        public readonly array $copyIds,
        public readonly array $answerFieldIds,
        public readonly array $answerOptionIds,
    ) {
    }

    public function key(): string
    {
        return $this->formFieldId !== null ? "field:{$this->formFieldId}" : "option:{$this->optionFieldId}";
    }

    public function is(?int $formFieldId, ?int $optionFieldId): bool
    {
        return $this->formFieldId !== null
            ? $formFieldId !== null && $optionFieldId === null && in_array($formFieldId, $this->copyIds, true)
            : $optionFieldId !== null && $formFieldId === null && in_array($optionFieldId, $this->copyIds, true);
    }
}
