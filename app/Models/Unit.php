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

    /** The global scope that hides Vatican-only rows (in_system false). */
    public const IN_SYSTEM = 'in_system';

    /**
     * Every row, Vatican's list included - for the Vatican sync and the "new unit" picker only. Everything else uses
     * Unit::query(), which sees this system's units alone.
     */
    public static function withVatican(): Builder
    {
        return static::query()->withoutGlobalScope(self::IN_SYSTEM);
    }

    /**
     * HasApplicationId: a unit only on Vatican's list is never sent to the application. It still answers to a number -
     * its own id by default, never null (2026-12-14) - but only until a unit of the system wants it. A unit made in code
     * without in_system is one of the system (the column's default).
     */
    protected function isKnownToTheApplication(): bool
    {
        return $this->getAttribute('in_system') !== false;
    }

    /** HasApplicationId: the numbers the application knows are those of the units of the system. */
    protected static function rowsOfTheApplication(): Builder
    {
        return static::query()->withoutGlobalScopes()->where('in_system', true);
    }

    /**
     * HasApplicationId: a unit only on Vatican's list that answers to $number gives it up to a unit of the system
     * (units.application_id is unique) and moves on to the first number above everything in use - never to null.
     * The query builder: no event, so the row does not start waiting for an org file it is never in.
     */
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
        // units also holds Vatican's whole unit list (in_system false, 2026-12-14). The system - screens, exports,
        // permissions, relations - sees its own units only, exactly as before.
        static::addGlobalScope(self::IN_SYSTEM, function (Builder $query): void {
            $query->where($query->getModel()->qualifyColumn('in_system'), true);
        });

        // A new unit is known to the application by its letter.
        static::creating(function (Unit $unit): void {
            if (trim((string) $unit->application_name) === '') {
                $unit->application_name = mb_substr((string) $unit->name, 0, 40);
            }
        });

        // A unit of the system is known to the application by its letter, and by nothing else (2026-12-22): the column
        // follows the letter on every save.
        static::saving(function (Unit $unit): void {
            if ($unit->isKnownToTheApplication()) {
                $unit->application_name = (string) $unit->name;
            }
        });

        // A unit of the system that takes a number one of Vatican's rows answers to - typed on the organization screen,
        // or given when the unit is made from the list - gets it: that row moves on first (releaseApplicationId()).
        static::saving(function (Unit $unit): void {
            if ($unit->isDirty('application_id') && $unit->application_id !== null && $unit->isKnownToTheApplication()) {
                static::releaseApplicationId((int) $unit->application_id, (int) $unit->getKey());
            }
        });
    }

    /**
     * MarksExportedRows: the fields of the org file. A deleted unit goes out too, one last time, with is_deleted true. The
     * letter counts because it answers while application_name is empty.
     */
    protected static function exportedFields(): array
    {
        return ['name', 'application_id', 'application_name', 'is_deleted'];
    }

    /** Display name: the internal name, else the unit's letter. */
    /**
     * חט"ל: the unit of ours linked to Vatican's unit named in services.vatican.hatal_unit_name ("חט"ל 99"), quotes
     * and spaces aside. Null when no such unit is linked (vatican:sync-units has not run, or the name is wrong).
     */
    public static function hatal(): ?self
    {
        $wanted = self::normalizeVaticanName((string) config('services.vatican.hatal_unit_name', 'חט"ל'), keepNumber: true);

        return self::withVatican()->whereNotNull('vatican_id')->where('is_active', true)->get()
            ->first(fn (self $unit): bool => self::normalizeVaticanName((string) $unit->vatican_name, keepNumber: true) === $wanted);
    }

    /**
     * חט"ל, חט״ל and חט''ל are one name: quotes and gershayim are dropped, spaces collapsed. Vatican ends every unit
     * name with the unit's number ("חט"ל 99"); without keepNumber that number is dropped too.
     */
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

    /** The name the application shows for the unit: its letter (2026-12-22), 1 to 4 capital English letters. */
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
