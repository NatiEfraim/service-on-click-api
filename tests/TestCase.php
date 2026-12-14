<?php

namespace Tests;

use App\Models\Unit;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** A Vatican-only unit row (in_system false, as vatican:sync-units leaves it), for a new unit to be made from. Returns its vatican_id. */
    protected function vaticanUnit(string $name, ?string $vaticanId = null, bool $active = true): string
    {
        return (string) Unit::withVatican()->create([
            'name' => '',
            'vatican_id' => $vaticanId ?? 'v-' . (Unit::withVatican()->whereNotNull('vatican_id')->count() + 1),
            'vatican_name' => $name,
            'in_system' => false,
            'is_active' => $active,
            'is_exported' => true,
            'is_deleted' => false,
        ])->vatican_id;
    }
}
