<?php

namespace App\Http\Controllers;

use App\Http\Requests\VaticanSyncUsersRequest;
use App\Models\Unit;
use App\Services\VaticanSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Super admin: run the nightly Vatican syncs (routes/console.php) on demand. One run of each kind at a time; the
 * people sync shares one lock across all units.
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

        return $this->locked('users', fn (): array => $this->vaticanSyncService->syncUsers($unit));
    }

    /** @param callable(): array{ok: bool, message: string, counts: array<string, int>, guard?: bool} $run */
    private function locked(string $kind, callable $run): JsonResponse
    {
        $lock = Cache::lock("vatican-sync:{$kind}", self::LOCK_SECONDS);

        if (!$lock->get()) {
            return response()->json(['ok' => false, 'message' => 'סנכרון זה כבר רץ כעת. נסו שוב בעוד מספר דקות.'], Response::HTTP_CONFLICT);
        }

        try {
            $result = $run();
        } finally {
            $lock->release();
        }

        if ($result['ok']) {
            return response()->json(['ok' => true, 'message' => $result['message'], 'counts' => $result['counts']], Response::HTTP_OK);
        }

        $status = ($result['guard'] ?? false) ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_BAD_GATEWAY;

        return response()->json(['ok' => false, 'message' => $result['message']], $status);
    }
}
