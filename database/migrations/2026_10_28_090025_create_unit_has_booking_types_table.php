<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unit_has_booking_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_id')->constrained('units')->onDelete('cascade');
            $table->foreignId('booking_type_id')->constrained('booking_types')->onDelete('cascade');
            $table->timestamps();

            $table->unique(['unit_id', 'booking_type_id']);
        });

        Schema::create('department_has_booking_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('department_id')->constrained('departments')->onDelete('cascade');
            $table->foreignId('booking_type_id')->constrained('booking_types')->onDelete('cascade');
            $table->timestamps();

            $table->unique(['department_id', 'booking_type_id'], 'department_booking_type_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('department_has_booking_types');
        Schema::dropIfExists('unit_has_booking_types');
    }
};
