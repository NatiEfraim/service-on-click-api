<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per run of a super admin's on-demand Vatican sync (POST /bookings-super-admin-management/vatican/sync-*):
 * the screen polls GET .../vatican/sync-runs/active and GET .../vatican/sync-runs/{id} to show what is running and how
 * it ended.
 *  - kind: units | ranks | users.
 *  - status: processing while it runs, then completed or failed.
 *  - progress / processed / total: null when the sync does not report them (the sync services run in one go).
 *  - counts: the same counts the POST response returns; message: the same message.
 *  - unit_id: the unit a users sync was run for (null otherwise).
 */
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
