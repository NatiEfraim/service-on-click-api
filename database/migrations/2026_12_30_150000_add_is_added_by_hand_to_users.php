<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'is_added_by_hand')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_added_by_hand')->default(false)->after('is_rank_from_vatican');
        });

        $this->markPeopleWhoWereTypedWithoutAnIdNumber();
    }

    public function down(): void
    {
        if (!Schema::hasColumn('users', 'is_added_by_hand')) {
            return;
        }

        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('is_added_by_hand'));
    }

    private function markPeopleWhoWereTypedWithoutAnIdNumber(): void
    {
        DB::table('users')
            ->where('is_deleted', false)
            ->whereNotNull('personal_number')
            ->whereNull('personal_id')
            ->update(['is_added_by_hand' => true]);
    }
};
