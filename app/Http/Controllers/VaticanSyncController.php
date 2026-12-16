<?php

namespace App\Http\Controllers;

use App\Http\Requests\VaticanSyncUsersRequest;
use App\Models\Unit;
use App\Models\VaticanSyncRun;
use App\Services\VaticanSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Super admin: run the nightly Vatican syncs (routes/console.php) on demand. One run of each kind at a time; the
 * people sync shares one lock across all units. Every run is recorded in vatican_sync_runs, so the sync screen can poll
 * what is running (active) and how one ended (show).
 */
class VaticanSyncController extends Controller
{
    private const LOCK_SECONDS = 900;

    public function __construct(
        private readonly VaticanSyncService $vaticanSyncService
    ) {
    }

    public function syncUnits(): JsonResponse
    {
        return $this->locked('units', fn (): array => $this->vaticanSyncService->syncUnits());
    }

    public function syncRanks(): JsonResponse
    {
        return $this->locked('ranks', fn (): array => $this->vaticanSyncService->syncRanks());
    }

    public function syncUsers(VaticanSyncUsersRequest $request): JsonResponse
    {
        $unitId = $request->validated('unit_id');
        $unit = $unitId === null ? null : Unit::withVatican()->findOrFail($unitId);

        return $this->locked('users', fn (): array => $this->vaticanSyncService->syncUsers($unit), $unit?->id);
    }

    /** GET .../vatican/sync-runs/active: the runs that are still going (a run older than the lock is treated as gone). */
    public function activeRuns(): JsonResponse
    {
        $runs = VaticanSyncRun::query()
            ->where('status', VaticanSyncRun::PROCESSING)
            ->where('started_at', '>=', now()->subSeconds(self::LOCK_SECONDS))
            ->orderBy('id')
            ->get();

        return response()->json(['data' => $runs->map(fn (VaticanSyncRun $run): array => $run->payload())->values()->all()], Response::HTTP_OK);
    }

    /** GET .../vatican/sync-runs/{id} */
    public function showRun(int $id): JsonResponse
    {
        $run = VaticanSyncRun::query()->findOrFail($id);

        return response()->json(['data' => $run->payload()], Response::HTTP_OK);
    }

    /** @param callable(): array{ok: bool, message: string, counts: array<string, int>, guard?: bool} $run */
    private function locked(string $kind, callable $run, ?int $unitId = null): JsonResponse
    {
        $lock = Cache::lock("vatican-sync:{$kind}", self::LOCK_SECONDS);

        if (!$lock->get()) {
            return response()->json(['ok' => false, 'message' => 'סנכרון זה כבר רץ כעת. נסו שוב בעוד מספר דקות.'], Response::HTTP_CONFLICT);
        }

        $record = VaticanSyncRun::query()->create([
            'kind' => $kind,
            'status' => VaticanSyncRun::PROCESSING,
            'unit_id' => $unitId,
            'started_at' => now(),
        ]);

        try {
            $result = $run();
        } catch (\Throwable $e) {
            $record->update(['status' => VaticanSyncRun::FAILED, 'message' => 'הסנכרון נכשל.', 'finished_at' => now()]);

            throw $e;
        } finally {
            $lock->release();
        }

        $record->update([
            'status' => $result['ok'] ? VaticanSyncRun::COMPLETED : VaticanSyncRun::FAILED,
            'message' => $result['message'],
            'counts' => $result['ok'] ? $result['counts'] : null,
            'finished_at' => now(),
        ]);
        $payload = $record->fresh()->payload();

        if ($result['ok']) {
            return response()->json(['ok' => true, 'message' => $result['message'], 'counts' => $result['counts'], 'run' => $payload], Response::HTTP_OK);
        }

        $status = ($result['guard'] ?? false) ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_BAD_GATEWAY;

        return response()->json(['ok' => false, 'message' => $result['message'], 'run' => $payload], $status);
    }
}
