<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'rank_id')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('rank_id')->nullable()->after('department_id')->constrained('ranks')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('users', 'rank_id')) {
            return;
        }

        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('rank_id'));
    }
};
