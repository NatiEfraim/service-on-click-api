<?php

namespace App\Models;

use App\Traits\HasApplicationId;
use App\Traits\MarksExportedRows;
use Illuminate\Database\Eloquent\Model;

class Department extends Model
{
    use HasApplicationId, MarksExportedRows;

    protected $fillable = [
        'unit_id',
        'name',
        'name_en',
        'application_id',
        'application_name',
        'is_exported',
        'is_active',
        'is_deleted',
    ];

    protected $hidden = [
        'is_exported',
        'is_deleted',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'is_exported' => 'boolean',
        'is_active' => 'boolean',
        'is_deleted' => 'boolean',
    ];

    protected static function booted(): void
    {
        // A field the org file carries changed: the department goes out again (inside its unit's object) in the next
        // org file. The file carries the department's application_id, its application_name and is_deleted, which is
        // true for a switched-off department as well - so is_active and is_deleted both count. The department's own
        // name is NOT in the file (it stays inside this system), so renaming a department sends nothing.
        static::updating(function (Department $department): void {
            if ($department->isDirty(['application_id', 'application_name', 'unit_id', 'is_active', 'is_deleted']) && !$department->isDirty('is_exported')) {
                $department->is_exported = false;
            }
        });

        // Moved to another unit: BOTH unit objects changed - the one that lost it and the one that gained it.
        static::updated(function (Department $department): void {
            if (!$department->wasChanged('unit_id')) {
                return;
            }

            $unitIds = array_filter([(int) $department->getOriginal('unit_id'), (int) $department->unit_id]);

            // toBase(): no event, no touch - the units' own versions stay as the export read them.
            Unit::query()->whereIn('id', $unitIds)->toBase()->update(['is_exported' => false]);
        });
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    public function users()
    {
        return $this->hasMany(User::class, 'department_id');
    }

    /** The name the application shows for the department; null until the super admin gives it one. */
    public function applicationName(): ?string
    {
        $name = trim((string) $this->application_name);

        return $name === '' ? null : $name;
    }

    public function departmentHasBookingTypes()
    {
        return $this->hasMany(DepartmentHasBookingType::class);
    }
}
