<?php

namespace App\Enums;

use App\Models\Unit;

enum UnitEnum: int
{
    case H  = 1;
    case N = 2;
    case M  = 3;
    case R = 4;

    public function getUnitId(): ?int
    {
        $id = Unit::query()->whereKey($this->value)->value('id');

        return $id === null ? null : (int) $id;
    }
}
