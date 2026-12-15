<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The 2026-12-01 schema, for LIVE databases (dev and prod upgrade with `php artisan migrate --force`, nothing is
 * dropped): the future-export fields on units and departments, the form_fields.options_source column, the
 * department_has_booking_types pivot, and the unit pivot's unique pair. The same definitions are also folded into the
 * create migrations (a fresh install / run:all builds them there), so EVERY step here is guarded - on a database that
 * already has a piece, that piece is skipped and the migration simply records itself.
 *
 * 2026-12-10: code_num and code_name were renamed application_id and application_name (2026_12_10_120000 does it on
 * a live database, and the create migration builds the new names). A database that already has the new name of a
 * column therefore has that piece, and is not given the old one beside it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('units', 'name_en')) {
            Schema::table('units', function (Blueprint $table) {
                $table->string('name_en', 100)->nullable()->after('internal_name');
            });
        }

        if (!Schema::hasColumn('units', 'code_num') && !Schema::hasColumn('units', 'application_id')) {
            Schema::table('units', function (Blueprint $table) {
                $table->unsignedBigInteger('code_num')->nullable()->unique()->after('name_en');
            });
        }

        if (!Schema::hasColumn('departments', 'name_en')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->string('name_en', 100)->nullable()->after('name');
            });
        }

        if (!Schema::hasColumn('departments', 'code_name') && !Schema::hasColumn('departments', 'application_name')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->string('code_name', 10)->nullable()->after('name_en');
            });
        }

        if (!Schema::hasColumn('departments', 'code_num') && !Schema::hasColumn('departments', 'application_id')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->unsignedBigInteger('code_num')->nullable()->unique()->after('code_name');
            });
        }

        if (!Schema::hasColumn('form_fields', 'options_source')) {
            Schema::table('form_fields', function (Blueprint $table) {
                // "units" / "unit_departments": a live choice list from the org tables (see the create migration's note).
                $table->string('options_source', 30)->nullable()->after('depends_on');
            });
        }

        if (!Schema::hasIndex('unit_has_booking_types', 'unit_has_booking_types_unit_id_booking_type_id_unique')) {
            // The seeder only ever updateOrCreates, but a live table owes nothing to the seeder: clear exact duplicate
            // pairs (keeping the oldest row) before the unique lands, or the index creation itself would fail.
            $duplicateIds = DB::table('unit_has_booking_types as younger')
                ->join('unit_has_booking_types as older', function ($join) {
                    $join->on('younger.unit_id', '=', 'older.unit_id')
                        ->on('younger.booking_type_id', '=', 'older.booking_type_id')
                        ->on('younger.id', '>', 'older.id');
                })
                ->pluck('younger.id')
                ->unique()
                ->all();

            if ($duplicateIds !== []) {
                DB::table('unit_has_booking_types')->whereIn('id', $duplicateIds)->delete();
            }

            Schema::table('unit_has_booking_types', function (Blueprint $table) {
                $table->unique(['unit_id', 'booking_type_id']);
            });
        }

        if (!Schema::hasTable('department_has_booking_types')) {
            Schema::create('department_has_booking_types', function (Blueprint $table) {
                $table->id();
                $table->foreignId('department_id')->constrained('departments')->onDelete('cascade');
                $table->foreignId('booking_type_id')->constrained('booking_types')->onDelete('cascade');
                $table->timestamps();

                // Named by hand: the auto-generated name is 66 characters and MySQL/MariaDB allows 64.
                $table->unique(['department_id', 'booking_type_id'], 'department_booking_type_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('department_has_booking_types');

        if (Schema::hasIndex('unit_has_booking_types', 'unit_has_booking_types_unit_id_booking_type_id_unique')) {
            Schema::table('unit_has_booking_types', function (Blueprint $table) {
                $table->dropUnique(['unit_id', 'booking_type_id']);
            });
        }

        if (Schema::hasColumn('form_fields', 'options_source')) {
            Schema::table('form_fields', fn (Blueprint $table) => $table->dropColumn('options_source'));
        }

        foreach (['code_num', 'code_name', 'name_en'] as $column) {
            if (Schema::hasColumn('departments', $column)) {
                Schema::table('departments', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }

        foreach (['code_num', 'name_en'] as $column) {
            if (Schema::hasColumn('units', $column)) {
                Schema::table('units', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
