<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'is_rank_from_vatican')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_rank_from_vatican')->default(false)->after('rank_id');
        });

        DB::table('users')->whereNotNull('rank_id')->update(['is_rank_from_vatican' => true]);
    }

    public function down(): void
    {
        if (!Schema::hasColumn('users', 'is_rank_from_vatican')) {
            return;
        }

        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('is_rank_from_vatican'));
    }
};
