<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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

        if (Schema::hasIndex('booking_types', ['application_id'], 'unique')) {
            Schema::table('booking_types', fn (Blueprint $table) => $table->dropUnique(['application_id']));
        }

        Schema::table('booking_types', fn (Blueprint $table) => $table->dropColumn('application_id'));
    }
};
