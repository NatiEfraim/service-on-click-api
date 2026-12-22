<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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

        DB::table('ranks')->update(['application_id' => DB::raw('id')]);

        Schema::table('ranks', fn (Blueprint $table) => $table->unique('application_id'));
    }

    public function down(): void
    {
        if (!Schema::hasColumn('ranks', 'application_id')) {
            return;
        }

        if (Schema::hasIndex('ranks', ['application_id'], 'unique')) {
            Schema::table('ranks', fn (Blueprint $table) => $table->dropUnique(['application_id']));
        }

        Schema::table('ranks', fn (Blueprint $table) => $table->dropColumn('application_id'));
    }
};
