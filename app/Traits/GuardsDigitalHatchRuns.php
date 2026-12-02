<?php

namespace App\Traits;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

trait GuardsDigitalHatchRuns
{
    public function enabled(): bool
    {
        return (bool) config('services.digital-hatch.enabled');
    }

    private function lockedRun(string $name, callable $work): bool
    {
        if (!$this->enabled()) {
            return false;
        }

        $lock = Cache::lock("digital-hatch:{$name}", 600);

        if (!$lock->get()) {
            Log::info("Digital hatch {$name} skipped: another run is working.");

            return false;
        }

        try {
            $work();

            return true;
        } finally {
            $lock->release();
        }
    }

    private function locked(string $name, callable $work): array
    {
        if (!$this->enabled()) {
            return ['enabled' => false];
        }

        $lock = Cache::lock("digital-hatch:{$name}", 600);

        if (!$lock->get()) {
            Log::info("Digital hatch {$name} skipped: another run is working.");

            return ['enabled' => true, 'busy' => true];
        }

        try {
            return ['enabled' => true, 'busy' => false, ...$work()];
        } finally {
            $lock->release();
        }
    }

}
