<?php

namespace App\Enums;

use App\Models\Unit;

enum UnitEnum: int
{
    case H  = 1;
    case N = 2;
    case M  = 3;
    case R = 4;

    /**
     * The unit's DB id. The four units are pinned to these ids (UnitSeeder: H = 1, N = 2, M = 3, R = 4), so the case is
     * found by its id - not by its letter, which the super admin may change on the organization screen (2026-12-13).
     * Null while the row does not exist yet.
     */
    public function getUnitId(): ?int
    {
        $id = Unit::query()->whereKey($this->value)->value('id');

        return $id === null ? null : (int) $id;
    }
}
