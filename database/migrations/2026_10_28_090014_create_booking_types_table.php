<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            // What the mobile application knows the booking type by (2026-12-13): the org file sends every booking
            // type as {application_id, application_name = name}, and the application keeps the number as web_id -
            // the same pair units and departments travel as. Defaults to the row id (App\Traits\HasApplicationId).
            $table->unsignedBigInteger('application_id')->nullable()->unique();
            $table->string('display_name');
            $table->string('icon');
            $table->boolean('is_outsource')->default(false);
            $table->longText('url')->nullable();
            $table->string('position');
            $table->boolean('has_group')->default(false);
            $table->string('description')->nullable();
            $table->boolean('requires_attachment')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_types');
    }
};
