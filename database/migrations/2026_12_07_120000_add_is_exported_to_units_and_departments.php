<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The delta flag of the org export (2026-12-07), for LIVE databases (dev and prod upgrade with `php artisan migrate
 * --force`, nothing is dropped): units.is_exported and departments.is_exported. Both default to 0, so the first org
 * file after this migration carries the WHOLE tree once, and from then on only what changed.
 *
 * The same columns are folded into the create migration (a fresh install / run:all builds them there), so every step
 * here is guarded - on a database that already has the column, that step is skipped and the migration records itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('units', 'is_exported')) {
            Schema::table('units', function (Blueprint $table) {
                $table->boolean('is_exported')->default(false)->after('code_num');
            });
        }

        if (!Schema::hasColumn('departments', 'is_exported')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->boolean('is_exported')->default(false)->after('code_num');
            });
        }
    }

    public function down(): void
    {
        foreach (['units', 'departments'] as $table) {
            if (Schema::hasColumn($table, 'is_exported')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('is_exported'));
            }
        }
    }
};
