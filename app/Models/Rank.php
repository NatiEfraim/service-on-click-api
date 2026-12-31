<?php

namespace App\Models;

use App\Traits\HasApplicationId;
use App\Traits\MarksExportedRows;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Rank extends Model
{
    use HasApplicationId, MarksExportedRows;

    public const CAR_BOOKING_NAMES = ['סגן', 'סרן'];

    public const LEADING_VATICAN_ID = '21';

    public const LEADING_NAME = 'אהצ';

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

    protected static function exportedFields(): array
    {
        return ['vatican_id', 'name', 'sap_id', 'application_id', 'is_active'];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'rank_id');
    }

    public static function ofVatican(?string $vaticanId, ?string $name): ?self
    {
        if (filled($vaticanId)) {
            return static::query()->where('vatican_id', $vaticanId)->first();
        }

        return blank($name) ? null : static::query()->where('name', $name)->first();
    }

    public static function isLeading(?array $given): bool
    {
        if ($given === null) {
            return false;
        }

        return filled($given['vatican_id'] ?? null)
            ? (string) $given['vatican_id'] === self::LEADING_VATICAN_ID
            : self::plainName((string) ($given['name'] ?? '')) === self::LEADING_NAME;
    }

    public function grantsCarBooking(): bool
    {
        return in_array(self::plainName((string) $this->name), self::CAR_BOOKING_NAMES, true);
    }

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
