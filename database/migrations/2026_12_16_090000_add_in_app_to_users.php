<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'in_app')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('in_app')->default(false)->after('is_exported_role');
        });

        DB::table('users')->update(['in_app' => true]);
    }

    public function down(): void
    {
        if (!Schema::hasColumn('users', 'in_app')) {
            return;
        }

        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('in_app'));
    }
};
