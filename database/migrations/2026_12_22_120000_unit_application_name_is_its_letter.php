<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A unit of the system is known to the application by its letter alone (2026-12-22): units.application_name becomes
 * units.name wherever it was something else - the organization screen gave a unit made from Vatican's list its Vatican
 * name there - and that unit waits for the next org file, so the application gets the letter too.
 *
 * The query builder, not the model: no event fires and updated_at stays (the exports read it as the row's version).
 * Run again, it finds nothing to change. Nothing to undo: the earlier names are not kept anywhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('units')
            ->where('in_system', true)
            ->where(fn ($query) => $query->whereNull('application_name')->orWhereColumn('application_name', '!=', 'name'))
            ->update(['application_name' => DB::raw('name'), 'is_exported' => false]);
    }

    public function down(): void
    {
    }
};
