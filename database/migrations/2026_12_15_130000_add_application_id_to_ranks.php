<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ranks.application_id: the number the mobile application will know a rank by, once the ranks go to it in a file - the
 * same shared id units, departments and booking types have (App\Traits\HasApplicationId). It is the row's own id until
 * somebody gives it another one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('ranks', 'application_id')) {
            return;
        }

        Schema::table('ranks', function (Blueprint $table) {
            $table->unsignedBigInteger('application_id')->nullable()->after('sap_id');
        });

        // The query builder, not the model: no event fires and updated_at stays as it is. The column is empty, so the
        // ids cannot collide.
        DB::table('ranks')->update(['application_id' => DB::raw('id')]);

        Schema::table('ranks', fn (Blueprint $table) => $table->unique('application_id'));
    }

    public function down(): void
    {
        if (!Schema::hasColumn('ranks', 'application_id')) {
            return;
        }

        // The unique index first: a column cannot be dropped from under its index.
        if (Schema::hasIndex('ranks', ['application_id'], 'unique')) {
            Schema::table('ranks', fn (Blueprint $table) => $table->dropUnique(['application_id']));
        }

        Schema::table('ranks', fn (Blueprint $table) => $table->dropColumn('application_id'));
    }
};
