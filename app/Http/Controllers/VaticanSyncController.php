<?php

namespace App\Http\Controllers;

use App\Http\Requests\VaticanSyncUsersRequest;
use App\Jobs\RunVaticanSyncJob;
use App\Models\Unit;
use App\Models\VaticanSyncRun;
use App\Services\VaticanSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class VaticanSyncController extends Controller
{
    public function __construct(
        private readonly VaticanSyncService $vaticanSyncService
    ) {
    }

    public function syncUnits(): JsonResponse
    {
        return $this->start('units');
    }

    public function syncRanks(): JsonResponse
    {
        return $this->start('ranks');
    }

    public function syncUsers(VaticanSyncUsersRequest $request): JsonResponse
    {
        $unitId = $request->validated('unit_id');
        $unit = $unitId === null ? null : Unit::withVatican()->findOrFail($unitId);

        if ($unit !== null && ($refusal = $this->vaticanSyncService->targetRefusal($unit)) !== null) {
            return response()->json(['ok' => false, 'message' => $refusal['message']], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->start('users', $unit?->id);
    }

    public function previewUsers(VaticanSyncUsersRequest $request): JsonResponse
    {
        $unitId = $request->validated('unit_id');
        $preview = $this->vaticanSyncService->previewUsers($unitId === null ? null : Unit::withVatican()->findOrFail($unitId));

        if (!$preview['ok']) {
            $status = ($preview['guard'] ?? false) ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_BAD_GATEWAY;

            return response()->json(['ok' => false, 'message' => $preview['message']], $status);
        }

        return response()->json(['data' => $preview['counts']], Response::HTTP_OK);
    }

    public function activeRuns(): JsonResponse
    {
        VaticanSyncRun::expireStale();
        $runs = VaticanSyncRun::query()->whereIn('status', VaticanSyncRun::BUSY)->orderBy('id')->get();

        return response()->json(['data' => $runs->map(fn (VaticanSyncRun $run): array => $run->payload())->values()->all()], Response::HTTP_OK);
    }

    public function showRun(int $id): JsonResponse
    {
        VaticanSyncRun::expireStale();

        return response()->json(['data' => VaticanSyncRun::query()->findOrFail($id)->payload()], Response::HTTP_OK);
    }

    private function start(string $kind, ?int $unitId = null): JsonResponse
    {
        $lock = Cache::lock("vatican-sync:{$kind}", 10);
        $refused = fn (): JsonResponse => response()->json(['ok' => false, 'message' => 'סנכרון זה כבר רץ כעת. נסו שוב בעוד מספר דקות.'], Response::HTTP_CONFLICT);

        if (!$lock->get()) {
            return $refused();
        }

        try {
            VaticanSyncRun::expireStale();

            if (VaticanSyncRun::query()->where('kind', $kind)->whereIn('status', VaticanSyncRun::BUSY)->exists()) {
                return $refused();
            }

            $run = VaticanSyncRun::query()->create([
                'kind' => $kind,
                'status' => VaticanSyncRun::QUEUED,
                'unit_id' => $unitId,
                'started_at' => now(),
            ]);
        } finally {
            $lock->release();
        }

        RunVaticanSyncJob::dispatch($run->id);

        return response()->json(['ok' => true, 'message' => 'הסנכרון התחיל.', 'run' => $run->fresh()->payload()], Response::HTTP_ACCEPTED);
    }
}
