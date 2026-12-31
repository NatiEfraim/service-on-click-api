<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class VaticanSyncRun extends Model
{
    public const QUEUED = 'queued';
    public const FETCHING = 'fetching';
    public const PROCESSING = 'processing';
    public const FINALIZING = 'finalizing';
    public const COMPLETED = 'completed';
    public const FAILED = 'failed';
    public const BUSY = [self::QUEUED, self::FETCHING, self::PROCESSING, self::FINALIZING];

    public const STALE_SECONDS = 900;

    protected $fillable = [
        'kind',
        'status',
        'progress',
        'processed',
        'total',
        'message',
        'counts',
        'unit_id',
        'role_groups',
        'started_by',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'counts' => 'array',
        'role_groups' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public static function open(string $kind, ?int $unitId = null, ?array $roleGroups = null, ?int $startedBy = null): ?self
    {
        $lock = Cache::lock("vatican-sync:{$kind}", 10);

        if (!$lock->get()) {
            return null;
        }

        try {
            self::expireStale();

            if (self::query()->where('kind', $kind)->whereIn('status', self::BUSY)->exists()) {
                return null;
            }

            return self::query()->create([
                'kind' => $kind,
                'status' => self::QUEUED,
                'unit_id' => $unitId,
                'role_groups' => $roleGroups,
                'started_by' => $startedBy,
                'started_at' => now(),
            ]);
        } finally {
            $lock->release();
        }
    }

    public static function expireStale(): void
    {
        self::query()
            ->whereIn('status', self::BUSY)
            ->where('updated_at', '<', now()->subSeconds(self::STALE_SECONDS))
            ->update(['status' => self::FAILED, 'message' => 'הסנכרון לא התקדם ובוטל. ודאו שה-queue worker רץ.', 'finished_at' => now()]);
    }

    public function payload(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'status' => $this->status,
            'progress' => $this->progress,
            'processed' => $this->processed,
            'total' => $this->total,
            'message' => $this->message,
            'counts' => $this->counts ?? [],
            'unit_id' => $this->unit_id,
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
        ];
    }
}
