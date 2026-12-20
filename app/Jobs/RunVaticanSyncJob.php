<?php

namespace App\Jobs;

use App\Models\Unit;
use App\Models\VaticanSyncRun;
use App\Services\VaticanSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One step of a Vatican sync started from the screen; each step dispatches the next:
 *  - step 0 fetches Vatican's list (kept in the cache for the next steps);
 *  - steps 1..n save one part of it each (at least VaticanSyncService::SLICES parts, none over SLICE_MAX_ROWS) and record the progress;
 *  - step n+1 deals with what Vatican no longer lists, so nothing is removed unless every part succeeded.
 */
class RunVaticanSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /** Under the database queue's retry_after (90), so a running step is never picked up twice. */
    public int $timeout = 80;

    public function __construct(
        public readonly int $runId,
        public readonly int $step = 0,
    ) {
    }

    public function handle(VaticanSyncService $sync): void
    {
        $run = VaticanSyncRun::query()->find($this->runId);

        if ($run === null || !in_array($run->status, VaticanSyncRun::BUSY, true)) {
            return;
        }

        $unit = $run->unit_id === null ? null : Unit::withVatican()->find($run->unit_id);

        if ($this->step === 0) {
            $this->fetch($sync, $run, $unit);

            return;
        }

        $rows = Cache::get($this->cacheKey());

        if ($rows === null) {
            $this->end($run, VaticanSyncRun::FAILED, 'הנתונים של הסנכרון אבדו, יש להפעיל אותו מחדש.');

            return;
        }

        $size = max(1, min(VaticanSyncService::SLICE_MAX_ROWS, (int) ceil(count($rows) / VaticanSyncService::SLICES)));
        $parts = array_chunk($rows, $size);
        $counts = $run->counts;

        if ($this->step > count($parts)) {
            $result = $run->kind === 'users'
                ? $sync->finish($run->kind, $rows, $counts, $unit)
                : DB::transaction(fn (): array => $sync->finish($run->kind, $rows, $counts, $unit));

            $this->end($run, VaticanSyncRun::COMPLETED, $result['message'], ['counts' => $result['counts'], 'progress' => 100]);

            return;
        }

        $part = $parts[$this->step - 1];

        if ($run->kind === 'users') {
            $sync->applySlice($run->kind, $part, $counts, $unit);
        } else {
            DB::transaction(function () use ($sync, $run, $part, &$counts): void {
                $sync->applySlice($run->kind, $part, $counts);
            });
        }

        $processed = min(count($rows), $this->step * $size);
        $run->update([
            'status' => $this->step === count($parts) ? VaticanSyncRun::FINALIZING : VaticanSyncRun::PROCESSING,
            'processed' => $processed,
            'progress' => min(99, intdiv($processed * 100, count($rows))),
            'counts' => $counts,
        ]);

        self::dispatch($this->runId, $this->step + 1);
    }

    public function failed(?\Throwable $e): void
    {
        Log::error("RunVaticanSyncJob: run {$this->runId}, step {$this->step} failed: " . $e?->getMessage());

        $run = VaticanSyncRun::query()->find($this->runId);

        if ($run !== null && in_array($run->status, VaticanSyncRun::BUSY, true)) {
            $this->end($run, VaticanSyncRun::FAILED, 'הסנכרון נכשל.');
        }
    }

    private function fetch(VaticanSyncService $sync, VaticanSyncRun $run, ?Unit $unit): void
    {
        $run->update(['status' => VaticanSyncRun::FETCHING]);
        $plan = $sync->prepare($run->kind, $unit);

        if (!$plan['ok']) {
            $this->end($run, VaticanSyncRun::FAILED, $plan['message']);

            return;
        }

        $counts = $plan['counts'];
        $sync->begin($run->kind, $plan['rows'], $counts);
        Cache::put($this->cacheKey(), $plan['rows'], now()->addHours(2));

        $run->update([
            'status' => VaticanSyncRun::PROCESSING,
            'unit_id' => $plan['unit']?->id,
            'processed' => 0,
            'total' => count($plan['rows']),
            'progress' => 0,
            'counts' => $counts,
        ]);

        self::dispatch($this->runId, 1);
    }

    /** @param array<string, mixed> $extra */
    private function end(VaticanSyncRun $run, string $status, string $message, array $extra = []): void
    {
        $run->update(['status' => $status, 'message' => mb_substr($message, 0, 500), 'finished_at' => now()] + $extra);
        Cache::forget($this->cacheKey());
    }

    private function cacheKey(): string
    {
        return "vatican-sync-run:{$this->runId}";
    }
}
