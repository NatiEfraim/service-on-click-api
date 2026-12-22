<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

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
