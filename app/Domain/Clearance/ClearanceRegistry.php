<?php

namespace App\Domain\Clearance;

interface ClearanceRegistry
{
    public function levelCodeFor(string $personalId): ?string;
}
