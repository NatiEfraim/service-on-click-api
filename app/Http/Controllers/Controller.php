<?php

namespace App\Http\Controllers;

use App\Support\AccessScope;

abstract class Controller
{
    /** What the logged-in user may see and do (see AccessScope), through whatever role they are looking. */
    protected function accessScope(): AccessScope
    {
        return AccessScope::forRequest();
    }
}
