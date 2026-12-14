<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vatican's units, kept apart from ours: the nightly vatican:sync-units copies Vatican's unit list here, and the super
 * admin picks a new unit's name from it. A unit of ours made that way remembers which Vatican unit it is (units.vatican_id),
 * which is also how vatican:sync-users finds the unit whose people it brings in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vatican_units', function (Blueprint $table) {
            $table->id();
            // Vatican's own id of the unit, kept as text: it is Vatican's key, not a number we count with.
            $table->string('vatican_id', 64)->unique();
            $table->string('name');
            // Off once the unit no longer comes back from Vatican; the row stays, so a unit of ours keeps its link.
            $table->boolean('is_active')->default(true);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        Schema::table('units', function (Blueprint $table) {
            $table->string('vatican_id', 64)->nullable()->unique()->after('application_name');
            // A name taken from Vatican may be longer than the 40 a typed name is held to (OrgRules::VATICAN_NAME_MAX).
            $table->string('internal_name', 100)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('units', function (Blueprint $table) {
            $table->dropUnique(['vatican_id']);
            $table->dropColumn('vatican_id');
            $table->string('internal_name', 40)->nullable()->change();
        });

        Schema::dropIfExists('vatican_units');
    }
};
