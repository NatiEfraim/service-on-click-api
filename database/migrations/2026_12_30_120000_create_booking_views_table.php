<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignId('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->timestamp('seen_at')->useCurrent();

            $table->unique(['user_id', 'booking_id']);
        });

        $this->markExistingBookingsAsOpenedByEverybody();
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_views');
    }

    private function markExistingBookingsAsOpenedByEverybody(): void
    {
        DB::table('booking_views')->insertUsing(['booking_id'], DB::table('bookings')->select('id'));
    }
};
