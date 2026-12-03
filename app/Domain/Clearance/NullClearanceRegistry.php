<?php

namespace App\Domain\Clearance;

/** No registry is wired yet: nothing is ever auto-closed, the officer closes by hand. */
final class NullClearanceRegistry implements ClearanceRegistry
{
    public function levelCodeFor(string $personalNumber): ?string
    {
        return null;
    }
}
