<?php

namespace App\Http\Controllers;

use App\Support\AccessScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

abstract class Controller
{
    protected function accessScope(): AccessScope
    {
        return AccessScope::forRequest();
    }

    protected function pageMeta(LengthAwarePaginator $page): array
    {
        return ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage()];
    }
}
