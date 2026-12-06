<?php

namespace App\Domain\Workflow;

use App\Enums\RoleEnum;

final class Transition
{
    public const DIRECTION_FORWARD = 'forward';
    public const DIRECTION_BACK = 'back';
    public const DIRECTION_CLOSE = 'close';
    public const DIRECTION_REJECT = 'reject';

    public const AUTO_DUE = 'due';
    public const AUTO_REGISTRY = 'registry';
    public const AUTO_AUTOMATION = 'automation';

    public function __construct(
        public readonly int $from,
        public readonly int $to,
        public readonly array $roles,
        public readonly string $label,
        public readonly string $direction = self::DIRECTION_FORWARD,
        public readonly bool $commentRequired = false,
        public readonly bool $requiresHandler = false,
        public readonly array $requiredFields = [],
        public readonly array $clearsFields = [],
        public readonly ?string $auto = null,
        public readonly bool $assignsActor = false,
        public readonly bool $releasesHandler = false,
    ) {
    }

    public function isAutomatic(): bool
    {
        return $this->auto !== null;
    }

    public function isManual(): bool
    {
        return $this->auto === null;
    }

    public function permissionPrefixes(): array
    {
        return array_map(fn (RoleEnum $role): string => $role->toPermissionEnum()->value, $this->roles);
    }
}
