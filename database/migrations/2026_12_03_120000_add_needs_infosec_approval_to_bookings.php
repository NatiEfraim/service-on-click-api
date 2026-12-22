<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('bookings', 'needs_infosec_approval')) {
            Schema::table('bookings', function (Blueprint $table) {
                $table->boolean('needs_infosec_approval')->default(false)->after('stage_due_at')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('bookings', 'needs_infosec_approval')) {
            Schema::table('bookings', fn (Blueprint $table) => $table->dropColumn('needs_infosec_approval'));
        }
    }
};
