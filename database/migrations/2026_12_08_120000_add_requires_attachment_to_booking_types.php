<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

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
