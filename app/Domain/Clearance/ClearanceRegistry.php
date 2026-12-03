<?php

namespace App\Domain\Clearance;

interface ClearanceRegistry
{
    /** The clearance a person currently holds, as a ClearanceLevel code; null when the registry does not say. */
    public function levelCodeFor(string $personalNumber): ?string;
}
