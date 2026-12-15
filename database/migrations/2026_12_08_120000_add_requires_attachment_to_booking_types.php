<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * For LIVE databases (`php artisan migrate --force`): whether the requester must attach a file to the booking type.
 * The same column is folded into the booking_types create migration, so a fresh install builds it there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('booking_types', 'requires_attachment')) {
            Schema::table('booking_types', function (Blueprint $table) {
                $table->boolean('requires_attachment')->default(false)->after('description');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('booking_types', 'requires_attachment')) {
            Schema::table('booking_types', fn (Blueprint $table) => $table->dropColumn('requires_attachment'));
        }
    }
};
