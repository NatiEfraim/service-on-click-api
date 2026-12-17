<?php

namespace App\Models;

use App\Traits\MarksExportedRows;
use Illuminate\Database\Eloquent\Model;

class SystemReference extends Model
{
    use MarksExportedRows;

    protected $fillable = [
        'booking_type_id',
        'unit_id',
        'name',
        'title',
        'description',
        'value',
        'field_type_id',
        'details_values',
        'details_display_names',
        'details_validations',
        'details_types',
        'limit',
        'is_exported',
    ];


    protected $hidden = [
        'created_at',
        'updated_at',
        'is_exported',
    ];

    protected $casts = [
        'details_values' => 'array',
        'details_display_names' => 'array',
        'details_validations' => 'array',
        'details_types' => 'array',
        'value' => 'array',
        'is_exported' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];


    public function decodedValue(): array
    {
        $value = $this->value;

        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? $value : [];
    }

    /**
     * MarksExportedRows: the fields of the system references file. The blocked dates are rows of their own
     * (booking_restriction_dates): whoever changes them calls markChanged().
     */
    protected static function exportedFields(): array
    {
        return ['booking_type_id', 'unit_id', 'name', 'value'];
    }

    public function bookingType()
    {
        return $this->belongsTo(BookingType::class, 'booking_type_id');
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    public function systemReferenceHasFormField()
    {
        return $this->hasMany(SystemReferenceHasFormField::class);
    }
    public function formFields()
    {
        return $this->belongsToMany(FormField::class, 'system_reference_has_form_fields', 'system_reference_id', 'form_field_id');
    }

    public function fieldType()
    {
        return $this->belongsTo(FieldType::class, 'field_type_id');
    }
}
