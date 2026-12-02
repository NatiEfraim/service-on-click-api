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

        // Which booking types a DEPARTMENT is wired to (2026-12-01): the super admin edits it on the org screen, a
        // subset of what the department's unit offers. Stored and shown; nothing enforces it in the catalog yet.
        Schema::create('department_has_booking_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('department_id')->constrained('departments')->onDelete('cascade');
            $table->foreignId('booking_type_id')->constrained('booking_types')->onDelete('cascade');
            $table->timestamps();

            // Named by hand: the auto-generated name is 66 characters and MySQL/MariaDB allows 64.
            $table->unique(['department_id', 'booking_type_id'], 'department_booking_type_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('department_has_booking_types');
        Schema::dropIfExists('unit_has_booking_types');
    }
};
