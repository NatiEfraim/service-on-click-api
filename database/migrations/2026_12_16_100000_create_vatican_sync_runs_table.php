<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vatican_sync_runs', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->string('status', 20);
            $table->unsignedTinyInteger('progress')->nullable();
            $table->unsignedInteger('processed')->nullable();
            $table->unsignedInteger('total')->nullable();
            $table->string('message', 500)->nullable();
            $table->json('counts')->nullable();
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vatican_sync_runs');
    }
};
