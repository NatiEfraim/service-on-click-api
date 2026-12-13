<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-13: the org file (SrvOnClick_r2b_org_*) carries booking_types on every unit and every department - which of
 * the application's booking types the super admin linked to it on the organization screen (OrgExportService).
 *
 * No table changes shape: the links already live in unit_has_booking_types / department_has_booking_types. This step
 * only puts the whole tree back in line ONCE (units.is_exported / departments.is_exported = 0), so the next org export
 * sends every unit with all its departments in the new shape and the application learns the links that exist today.
 * Without it, a unit nobody touches would never reach the application with its booking types. The day's org file is
 * merged by unit, so the units sent earlier the same day are rewritten in the new shape as well.
 *
 * The query builder, not the models: no event fires and updated_at stays as it is. down() puts nothing back - a file
 * that went out cannot be taken back, and sending the tree once more is harmless.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['units', 'departments'] as $table) {
            if (Schema::hasColumn($table, 'is_exported')) {
                DB::table($table)->update(['is_exported' => false]);
            }
        }
    }

    public function down(): void
    {
        //
    }
};
