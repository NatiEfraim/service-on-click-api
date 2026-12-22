<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('digital_hatch_fetched_files', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('file_name')->unique();
            $table->string('stream', 30)->index();
            $table->string('source', 10);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digital_hatch_fetched_files');
    }
};
