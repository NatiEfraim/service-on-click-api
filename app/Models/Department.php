<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An organisational level under a unit (internal only; unknown to the mobile app). */
class Department extends Model
{
    protected $fillable = [
        'unit_id',
        'name',
        'name_en',
        'code_name',
        'code_num',
        'is_active',
    ];

    protected $hidden = [
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function unit()
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    public function users()
    {
        return $this->hasMany(User::class, 'department_id');
    }

    /** The stable numeric code for the future export schema: what was set, else the row id. */
    public function codeNum(): int
    {
        return (int) ($this->code_num ?? $this->id);
    }

    public function departmentHasBookingTypes()
    {
        return $this->hasMany(DepartmentHasBookingType::class);
    }
}
