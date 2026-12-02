<?php

namespace App\Domain\Clearance;

final class NullClearanceRegistry implements ClearanceRegistry
{
    public function levelCodeFor(string $personalId): ?string
    {
        return null;
    }
}
