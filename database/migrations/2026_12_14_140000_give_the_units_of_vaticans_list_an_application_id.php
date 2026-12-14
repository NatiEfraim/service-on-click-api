<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every unit answers to an application_id from now on, the units of Vatican's list included (2026-12-14): until now a
 * unit only on that list (in_system false - vatican:sync-units, and the rows 2026_12_14_130000 moved over from
 * vatican_units) had none. Each gets its own id - or, when another row already answers to that number
 * (units.application_id is unique), the first number above every id and application id in use.
 *
 * No range here: such a row never travels to the application. Made a unit of the system, it keeps its number while that
 * is 9,999 or less, else it takes one in range (OrgService::saveUnit); and a unit of the system that wants a number one
 * of these rows holds takes it - the row moves on (Unit::releaseApplicationId). From now on the model numbers every new
 * row itself (HasApplicationId).
 *
 * Nothing waits for an org file: these rows are not in it, so is_exported and updated_at stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('units', 'in_system')) {
            return;
        }

        $held = [];

        foreach (DB::table('units')->whereNotNull('application_id')->pluck('application_id') as $number) {
            $held[(int) $number] = true;
        }

        $top = max((int) DB::table('units')->max('application_id'), (int) DB::table('units')->max('id'));

        $waiting = DB::table('units')->where('in_system', false)->whereNull('application_id')->orderBy('id')->pluck('id')
            ->map(fn ($id): int => (int) $id);

        // A row whose own id another row already answers to: the first numbers above everything in use, one by one.
        $clashing = $waiting->filter(fn (int $id): bool => isset($held[$id]))->values();

        // Every other one answers to its own id - one statement, however long Vatican's list is.
        DB::table('units')->where('in_system', false)->whereNull('application_id')->whereNotIn('id', $clashing->all())
            ->update(['application_id' => DB::raw('id')]);

        foreach ($clashing as $id) {
            DB::table('units')->where('id', $id)->update(['application_id' => ++$top]);
        }
    }

    public function down(): void
    {
        if (!Schema::hasColumn('units', 'in_system')) {
            return;
        }

        DB::table('units')->where('in_system', false)->update(['application_id' => null]);
    }
};
