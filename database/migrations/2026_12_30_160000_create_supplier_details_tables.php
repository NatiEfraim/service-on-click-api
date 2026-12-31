<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_supplier_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->unique()->constrained('bookings')->cascadeOnDelete();
            $table->string('reference_number', 50)->nullable();
            $table->string('work_order_number', 50)->nullable();
            $table->string('supplier_name', 100)->nullable();
            $table->string('supplier_phone', 20)->nullable();
            $table->string('operations_room_number', 50)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('required_supplier_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_id')->constrained('units')->cascadeOnDelete();
            $table->foreignId('booking_type_id')->constrained('booking_types')->cascadeOnDelete();
            $table->string('name', 40);
            $table->timestamps();

            $table->unique(['unit_id', 'booking_type_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('required_supplier_details');
        Schema::dropIfExists('booking_supplier_details');
    }
};
