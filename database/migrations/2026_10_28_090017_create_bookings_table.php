<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->uuid();
            $table->bigInteger('serial_number')->nullable()->unique();
            $table->foreignId('unit_id')->constrained('units')->onDelete('cascade');
            $table->foreignId('booking_type_id')->constrained('booking_types')->onDelete('cascade');
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('status_id')->default(1)->constrained('statuses')->onDelete('cascade');
            $table->unsignedInteger('version')->default(1);
            $table->unsignedTinyInteger('ext_status_id')->nullable();
            $table->unsignedTinyInteger('parked_status_id')->nullable();
            $table->string('status_source', 10)->default('external');
            $table->timestamp('status_changed_at')->nullable();
            $table->boolean('is_exported')->default(false);
            $table->boolean('is_status_exported')->default(true);
            $table->boolean('is_updated_value')->default(false);
            $table->foreignId('handler_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handler_assigned_at')->nullable();
            $table->timestamp('stage_due_at')->nullable();
            $table->boolean('needs_infosec_approval')->default(false)->index();
            $table->timestamps();

            $table->index(['unit_id', 'booking_type_id', 'status_id'], 'bookings_unit_type_status_index');
            $table->index('status_changed_at');
            $table->index(['status_id', 'stage_due_at'], 'bookings_status_due_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bookings');
    }
};
