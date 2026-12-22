<?php

namespace App\Models;

use App\Traits\HasApplicationId;
use App\Traits\MarksExportedRows;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Unit extends Model
{
    use HasApplicationId, MarksExportedRows;

    protected $fillable = [
        'name',
        'internal_name',
        'name_en',
        'application_id',
        'application_name',
        'vatican_id',
        'in_system',
        'vatican_name',
        'is_active',
        'synced_at',
        'is_exported',
        'is_deleted',
        'created_at',
        'updated_at'
    ];

    protected $hidden = [
        'is_exported',
        'is_deleted',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'is_exported' => 'boolean',
        'is_deleted' => 'boolean',
        'in_system' => 'boolean',
        'is_active' => 'boolean',
        'synced_at' => 'datetime',
    ];

    public const IN_SYSTEM = 'in_system';

    public static function withVatican(): Builder
    {
        return static::query()->withoutGlobalScope(self::IN_SYSTEM);
    }

    protected function isKnownToTheApplication(): bool
    {
        return $this->getAttribute('in_system') !== false;
    }

    protected static function rowsOfTheApplication(): Builder
    {
        return static::query()->withoutGlobalScopes()->where('in_system', true);
    }

    protected static function releaseApplicationId(int $number, int $exceptId): void
    {
        $holder = static::query()->withoutGlobalScopes()
            ->where('in_system', false)
            ->where('application_id', $number)
            ->whereKeyNot($exceptId)
            ->value('id');

        if ($holder !== null) {
            static::query()->withoutGlobalScopes()->whereKey($holder)->toBase()->update(['application_id' => static::numberAboveEverything()]);
        }
    }

    protected static function booted(): void
    {
        static::addGlobalScope(self::IN_SYSTEM, function (Builder $query): void {
            $query->where($query->getModel()->qualifyColumn('in_system'), true);
        });

        static::creating(function (Unit $unit): void {
            if (trim((string) $unit->application_name) === '') {
                $unit->application_name = mb_substr((string) $unit->name, 0, 40);
            }
        });

        static::saving(function (Unit $unit): void {
            if ($unit->isKnownToTheApplication()) {
                $unit->application_name = (string) $unit->name;
            }
        });

        static::saving(function (Unit $unit): void {
            if ($unit->isDirty('application_id') && $unit->application_id !== null && $unit->isKnownToTheApplication()) {
                static::releaseApplicationId((int) $unit->application_id, (int) $unit->getKey());
            }
        });
    }

    protected static function exportedFields(): array
    {
        return ['name', 'application_id', 'application_name', 'is_deleted'];
    }

    public static function hatal(): ?self
    {
        $wanted = self::normalizeVaticanName((string) config('services.vatican.hatal_unit_name', 'חט"ל'), keepNumber: true);

        return self::withVatican()->whereNotNull('vatican_id')->where('is_active', true)->get()
            ->first(fn (self $unit): bool => self::normalizeVaticanName((string) $unit->vatican_name, keepNumber: true) === $wanted);
    }

    public static function normalizeVaticanName(string $name, bool $keepNumber = false): string
    {
        $name = str_replace(['"', "'", '״', '׳', '“', '”'], '', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        return $keepNumber ? $name : trim((string) preg_replace('/\s+\d+$/u', '', $name));
    }

    public function displayName(): string
    {
        return $this->internal_name ?: $this->name;
    }

    public function applicationName(): string
    {
        return (string) $this->name;
    }

    public function departments()
    {
        return $this->hasMany(Department::class);
    }

    public function user()
    {
        return $this->hasMany(User::class);
    }

    public function booking()
    {
        return $this->hasMany(Booking::class);
    }

    public function formField()
    {
        return $this->hasMany(FormField::class);
    }

    public function bookingFilter()
    {
        return $this->hasMany(BookingFilter::class);
    }

    public function systemReference()
    {
        return $this->hasMany(SystemReference::class);
    }

    public function unitHasBookingType()
    {
        return $this->hasMany(UnitHasBookingType::class);
    }
    public function bookingTypeHasStatements()
    {
        return $this->hasMany(BookingTypeHasStatement::class);
    }
}
