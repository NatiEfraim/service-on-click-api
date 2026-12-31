<?php

namespace App\Models;

use App\Domain\Workflow\WorkflowMap;
use App\Enums\BookingStageEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SlaTarget extends Model
{
    protected $fillable = [
        'booking_type_id',
        'from_stage',
        'to_stage',
        'form_field_id',
        'option_field_id',
        'target_hours',
        'warn_ratio',
        'set_by',
    ];

    protected $hidden = [
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'form_field_id' => 'integer',
        'option_field_id' => 'integer',
        'target_hours' => 'float',
        'warn_ratio' => 'float',
    ];

    public function scopeWholeWay(Builder $query): Builder
    {
        return $query
            ->where('from_stage', WorkflowMap::RECEIVED)
            ->where('to_stage', BookingStageEnum::CLOSED->value)
            ->whereNull('form_field_id')
            ->whereNull('option_field_id');
    }

    public function isOfASubChoice(): bool
    {
        return $this->form_field_id !== null || $this->option_field_id !== null;
    }

    public function bookingType()
    {
        return $this->belongsTo(BookingType::class, 'booking_type_id');
    }
}
