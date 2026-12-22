<?php

namespace App\Models;

use App\Domain\Org\OrgRules;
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
        // Moved to another unit: BOTH unit objects changed - the one that lost it and the one that gained it.
        static::updated(function (Department $department): void {
            if ($department->wasChanged('unit_id')) {
                Unit::markWaiting(array_filter([(int) $department->getOriginal('unit_id'), (int) $department->unit_id]));
            }
        });
    }

    /**
     * MarksExportedRows: the fields of the org file, where the department sits inside its unit's object. is_deleted there
     * is true for a switched-off department as well, so is_active counts. The department's own name is NOT in the file (it
     * stays inside this system), so renaming a department sends nothing.
     */
    protected static function exportedFields(): array
    {
        return ['application_id', 'application_name', 'unit_id', 'is_active', 'is_deleted'];
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    public function users()
    {
        return $this->hasMany(User::class, 'department_id');
    }

    /** The name the application shows for the department; null until the super admin gives it one, or when the org file's schema would refuse it. */
    public function applicationName(): ?string
    {
        return OrgRules::exportableName($this->application_name);
    }

    public function departmentHasBookingTypes()
    {
        return $this->hasMany(DepartmentHasBookingType::class);
    }
}
