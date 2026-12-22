<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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
