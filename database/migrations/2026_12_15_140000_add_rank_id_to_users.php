<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * users.rank_id: the person's rank, one of Vatican's (the ranks table, filled by vatican:sync-ranks). The nightly
 * vatican:sync-users fills it from the rank Vatican gives with each person of the unit. Null for a person Vatican gives
 * no rank for, and for everybody until their first sync. A rank row that goes takes its number off its people, never the
 * people themselves.
 */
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
