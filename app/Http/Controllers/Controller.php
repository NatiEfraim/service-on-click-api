<?php

namespace App\Http\Controllers;

use App\Support\AccessScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

abstract class Controller
{
    /** What the logged-in user may see and do (see AccessScope), through whatever role they are looking. */
    protected function accessScope(): AccessScope
    {
        return AccessScope::forRequest();
    }

    /**
     * What a paged list tells beside its rows: how many there are in all, for a screen that shows the total - the keys
     * of the bookings list (BookingQueryService::list()).
     *
     * @return array{total: int, page: int, last_page: int, per_page: int}
     */
    protected function pageMeta(LengthAwarePaginator $page): array
    {
        return ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage()];
    }
}
