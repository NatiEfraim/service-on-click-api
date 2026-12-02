<?php

namespace App\Domain\Workflow\Automation;

use App\Models\Booking;

interface IctAutomation
{
    public function run(Booking $booking): bool;
}
