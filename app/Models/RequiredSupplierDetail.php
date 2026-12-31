<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RequiredSupplierDetail extends Model
{
    protected $fillable = [
        'unit_id',
        'booking_type_id',
        'name',
    ];
}
