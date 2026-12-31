<?php

namespace App\Jobs;

use App\Domain\Org\RankRoleGroups;
use App\Models\Unit;
use App\Models\User;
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

class RunVaticanSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 80;

    public function __construct(
        public readonly int $runId,
        public readonly int $step = 0,
        public readonly ?int $after = null,
        public readonly bool $everyone = false,
        public readonly ?array $others = null,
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

        $parts = $sync->slices($run->kind, $rows);
        $counts = $run->counts;

        if ($this->step <= count($parts)) {
            $this->saveSlice($sync, $run, $unit, $parts, count($rows), $counts);

            return;
        }

        if ($run->kind === 'users' && $this->others === null) {
            $gone = $sync->goneIds($unit, $rows, $this->after ?? 0);

            if ($gone !== []) {
                $sync->retireSlice($gone, $counts, $unit);
                $run->update(['status' => VaticanSyncRun::FINALIZING, 'counts' => $counts]);
                self::dispatch($this->runId, $this->step + 1, max($gone), $this->everyone);

                return;
            }
        }

        if ($run->kind === 'users' && $this->everyone) {
            $part = $sync->othersToAsk($unit, $this->others ?? []);
            $sync->retireSlice($part['ids'], $counts, $part['unit']);

            if ($part['next'] !== null) {
                $run->update(['status' => VaticanSyncRun::FINALIZING, 'counts' => $counts]);
                self::dispatch($this->runId, $this->step + 1, null, true, $part['next']);

                return;
            }
        }

        $result = $run->kind === 'users'
            ? $sync->finish($run->kind, $rows, $counts, $unit)
            : DB::transaction(fn (): array => $sync->finish($run->kind, $rows, $counts, $unit));

        $this->end($run, VaticanSyncRun::COMPLETED, $result['message'], ['counts' => $result['counts'], 'progress' => 100]);
    }

    private function saveSlice(VaticanSyncService $sync, VaticanSyncRun $run, ?Unit $unit, array $parts, int $total, array $counts): void
    {
        $part = $parts[$this->step - 1];

        if ($run->kind === 'users') {
            $startedBy = $run->started_by === null ? null : User::query()->find($run->started_by);
            $sync->applySlice($run->kind, $part, $counts, $unit, RankRoleGroups::of($run->role_groups), $startedBy);
        } else {
            DB::transaction(function () use ($sync, $run, $part, &$counts): void {
                $sync->applySlice($run->kind, $part, $counts);
            });
        }

        $processed = min($total, $this->step * count($parts[0]));
        $run->update([
            'status' => $this->step === count($parts) ? VaticanSyncRun::FINALIZING : VaticanSyncRun::PROCESSING,
            'processed' => $processed,
            'progress' => min(99, intdiv($processed * 100, $total)),
            'counts' => $counts,
        ]);

        self::dispatch($this->runId, $this->step + 1, null, $this->everyone);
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

        self::dispatch($this->runId, 1, null, $unit === null);
    }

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
