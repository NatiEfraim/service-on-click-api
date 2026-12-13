<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * booking_types.application_id (2026-12-13), for LIVE databases (`php artisan migrate --force`): the number the mobile
 * application knows a booking type by. The org file (SrvOnClick_r2b_org_*) now speaks one language for all three: a
 * unit, a department and a booking type each travel as {application_id, application_name, is_deleted}, and the
 * application keeps the number as web_id (OrgExportService). Like the units' and the departments', the column HOLDS
 * the row id by default (App\Traits\HasApplicationId): every existing row is given its own id here, so no number the
 * application receives changes - only the keys of the file do.
 *
 * The same column is folded into the create migration (a fresh install builds it there), so the step is guarded. Only
 * when it really adds the column does it also clear the org export flags once: the file's keys changed (unit_id,
 * department_id, booking_type_id, booking_type_name → application_id / application_name), so the whole tree goes out
 * again in the new shape - the day's file is merged by unit, and an object in the old shape is dropped from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('booking_types', 'application_id')) {
            return;
        }

        Schema::table('booking_types', function (Blueprint $table) {
            $table->unsignedBigInteger('application_id')->nullable()->after('name');
        });

        // The query builder, not the models: no event fires and updated_at stays as it is. The column is empty, so the
        // ids cannot collide.
        DB::table('booking_types')->update(['application_id' => DB::raw('id')]);

        Schema::table('booking_types', fn (Blueprint $table) => $table->unique('application_id'));

        foreach (['units', 'departments'] as $table) {
            if (Schema::hasColumn($table, 'is_exported')) {
                DB::table($table)->update(['is_exported' => false]);
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasColumn('booking_types', 'application_id')) {
            return;
        }

        // The unique index first: a column cannot be dropped from under its index.
        if (Schema::hasIndex('booking_types', ['application_id'], 'unique')) {
            Schema::table('booking_types', fn (Blueprint $table) => $table->dropUnique(['application_id']));
        }

        Schema::table('booking_types', fn (Blueprint $table) => $table->dropColumn('application_id'));
    }
};
