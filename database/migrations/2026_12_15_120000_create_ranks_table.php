<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vatican's ranks (טוראי, סמל, רס"ן, אע"צ, ...): the nightly vatican:sync-ranks (00:05) copies Vatican's GET /api/ranks
 * here. A person's rank is one of them (users.rank_id, filled by vatican:sync-users), and a ranks file to the application
 * comes next (application_id, 2026_12_15_130000):
 *  - vatican_id: Vatican's id of the rank, how the sync finds the row again.
 *  - name / sap_id: as Vatican has them (either may be null).
 *  - is_exported: false = waiting to be sent to the application. A new rank waits; so does one whose name, sap_id or
 *    is_active changed (Rank::booted()), the way units and departments do for the org file.
 *  - is_active: false once Vatican stops listing the rank (or deletes it); the row stays, so whatever points at a rank
 *    keeps working, and a rank that comes back is active again.
 *  - synced_at: the last sync that saw the rank in Vatican.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ranks', function (Blueprint $table) {
            $table->id();
            $table->string('vatican_id', 64)->unique();
            $table->string('name')->nullable();
            $table->string('sap_id', 64)->nullable();
            $table->boolean('is_exported')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ranks');
    }
};
