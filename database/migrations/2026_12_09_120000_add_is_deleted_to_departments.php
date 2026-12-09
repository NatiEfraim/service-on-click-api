<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * departments.is_deleted (2026-12-09), for LIVE databases (dev and prod upgrade with `php artisan migrate --force`,
 * nothing is dropped). The org file now carries is_deleted on every unit and every department, so the mobile import
 * can see what is gone (OrgExportService). Units always had the column; departments had only is_active.
 *
 * The same column is folded into the create migration (a fresh install / run:all builds it there), so the step is
 * guarded. Only when it really adds the column does it also clear the org export flags once: the day's org file is
 * merged by unit, so without that, the units sent earlier the same day would keep the shape without is_deleted until
 * they changed again. The next org run then sends the whole tree once, deleted units included.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('departments', 'is_deleted')) {
            return;
        }

        Schema::table('departments', function (Blueprint $table) {
            $table->boolean('is_deleted')->default(false)->after('is_active');
        });

        // The query builder, not the models: no event fires and updated_at stays as it is (the export reads it as the
        // row's version when it marks the row as sent).
        foreach (['units', 'departments'] as $table) {
            if (Schema::hasColumn($table, 'is_exported')) {
                DB::table($table)->update(['is_exported' => false]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('departments', 'is_deleted')) {
            Schema::table('departments', fn (Blueprint $table) => $table->dropColumn('is_deleted'));
        }
    }
};
