<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('option_fields', function (Blueprint $table) {
            $table->foreignId('department_id')->nullable()->after('form_field_id')->constrained('departments')->nullOnDelete();
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->foreignId('department_id')->nullable()->after('booking_type_id')->constrained('departments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('department_id');
        });

        Schema::table('option_fields', function (Blueprint $table) {
            $table->dropConstrainedForeignId('department_id');
        });
    }
};
