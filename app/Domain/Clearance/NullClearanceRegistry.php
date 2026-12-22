<?php

namespace App\Domain\Clearance;

final class NullClearanceRegistry implements ClearanceRegistry
{
    public function levelCodeFor(string $personalNumber): ?string
    {
        return null;
    }
}
