<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('internal_name', 40)->nullable();
            $table->string('name_en', 100)->nullable();
            $table->unsignedBigInteger('application_id')->nullable()->unique();
            $table->string('application_name', 40)->nullable();
            $table->boolean('is_exported')->default(false);
            $table->boolean('is_deleted')->default(0);
            $table->timestamps();
        });

        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_id')->constrained('units')->onDelete('cascade');
            $table->string('name', 40);
            $table->string('name_en', 100)->nullable();
            $table->unsignedBigInteger('application_id')->nullable()->unique();
            $table->string('application_name', 40)->nullable();
            $table->boolean('is_exported')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();

            $table->unique(['unit_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('departments');
        Schema::dropIfExists('units');
    }
};
