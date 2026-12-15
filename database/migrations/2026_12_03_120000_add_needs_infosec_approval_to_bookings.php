<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The 2026-12-03 schema, for LIVE databases (dev and prod upgrade with `php artisan migrate --force`, nothing is
 * dropped): the flag that records whether a תקשוב request went through ביטחון מידע. The same column is folded into
 * the bookings create migration, so a fresh install builds it there - which is why this step is guarded.
 */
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
