<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vatican_sync_runs', function (Blueprint $table) {
            $table->json('role_groups')->nullable()->after('unit_id');
            $table->unsignedBigInteger('started_by')->nullable()->after('role_groups');
        });
    }

    public function down(): void
    {
        Schema::table('vatican_sync_runs', function (Blueprint $table) {
            $table->dropColumn(['role_groups', 'started_by']);
        });
    }
};
