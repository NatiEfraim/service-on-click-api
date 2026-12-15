<?php

namespace App\Models;

use App\Traits\HasApplicationId;
use App\Traits\MarksExportedRows;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A rank as Vatican has it (GET /api/ranks), copied every night by vatican:sync-ranks - see the migration
 * 2026_12_15_120000_create_ranks_table for what each column means. Its people are the users of users.rank_id, filled by
 * vatican:sync-users. application_id is the number the mobile application will know it by (HasApplicationId: its own id
 * until somebody gives it another one).
 */
class Rank extends Model
{
    use HasApplicationId, MarksExportedRows;

    /**
     * The ranks whose people may book a car in both applications - role USER with user_1 (asked 2026-12-15:
     * grantsCarBooking()). By name, not by Vatican's id (13 and 14 in the dev Vatican), so the rule holds in a Vatican
     * that numbers its ranks differently.
     */
    public const CAR_BOOKING_NAMES = ['סגן', 'סרן'];

    protected $fillable = [
        'vatican_id',
        'name',
        'sap_id',
        'application_id',
        'is_exported',
        'is_active',
        'synced_at',
    ];

    protected $casts = [
        'is_exported' => 'boolean',
        'is_active' => 'boolean',
        'synced_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Something the application would get changed: the rank waits to be sent again. synced_at moves on every sync
        // and does not count. markExported() writes with toBase(), which fires no event, so marking a rank as sent does
        // not reset it here.
        static::updating(function (Rank $rank): void {
            if ($rank->isDirty(['vatican_id', 'name', 'sap_id', 'application_id', 'is_active']) && !$rank->isDirty('is_exported')) {
                $rank->is_exported = false;
            }
        });
    }

    /** The people of this rank. */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'rank_id');
    }

    /** Whether the people of this rank may book a car (CAR_BOOKING_NAMES; quotes and spaces aside). */
    public function grantsCarBooking(): bool
    {
        return in_array(self::plainName((string) $this->name), self::CAR_BOOKING_NAMES, true);
    }

    /** @return array<int, int> the ids of the ranks that grant car booking */
    public static function carBookingIds(): array
    {
        return static::query()->get(['id', 'name'])
            ->filter(fn (Rank $rank): bool => $rank->grantsCarBooking())
            ->map(fn (Rank $rank): int => (int) $rank->id)
            ->values()
            ->all();
    }

    private static function plainName(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace(['"', "'", '״', '׳', '“', '”'], '', $name)));
    }
}
