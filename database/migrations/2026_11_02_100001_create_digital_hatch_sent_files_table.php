<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('digital_hatch_sent_files', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('file_name');
            $table->char('sha256', 64);
            $table->string('destination', 10);
            $table->timestamp('sent_at');
            $table->timestamps();

            $table->unique(['file_name', 'sha256', 'destination']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digital_hatch_sent_files');
    }
};
