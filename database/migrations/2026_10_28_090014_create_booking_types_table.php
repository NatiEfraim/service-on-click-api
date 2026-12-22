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
