<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One table for units: Vatican's unit list moves into `units`, and vatican_units goes.
 *
 * units now holds two kinds of rows:
 *  - in_system = true: a unit of this system (letter code, application id, export to the application). These are the
 *    only rows the App\Models\Unit model shows by default (its global scope), so every existing screen, export and
 *    permission keeps seeing exactly the units it saw before.
 *  - in_system = false: a unit Vatican knows that this system does not use (yet). The super admin "creates" a unit by
 *    picking one of these and giving it a letter, which turns it in_system.
 * vatican_name is Vatican's own name of the unit; internal_name stays our display name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('units', function (Blueprint $table) {
            $table->boolean('in_system')->default(true)->after('vatican_id');
            $table->string('vatican_name')->nullable()->after('in_system');
            // Off once the unit no longer comes back from Vatican.
            $table->boolean('is_active')->default(true)->after('vatican_name');
            $table->timestamp('synced_at')->nullable()->after('is_active');
            $table->index('in_system');
        });

        if (Schema::hasTable('vatican_units')) {
            $now = now();
            foreach (DB::table('vatican_units')->orderBy('id')->get() as $vatican) {
                $values = ['vatican_name' => $vatican->name, 'is_active' => (bool) $vatican->is_active, 'synced_at' => $vatican->synced_at];

                if (DB::table('units')->where('vatican_id', $vatican->vatican_id)->exists()) {
                    DB::table('units')->where('vatican_id', $vatican->vatican_id)->update($values);
                    continue;
                }

                DB::table('units')->insert($values + [
                    'name' => '',
                    'vatican_id' => $vatican->vatican_id,
                    'in_system' => false,
                    // Not ours: never waits for the org file.
                    'is_exported' => true,
                    'is_deleted' => false,
                    'created_at' => $vatican->created_at ?? $now,
                    'updated_at' => $vatican->updated_at ?? $now,
                ]);
            }

            Schema::drop('vatican_units');
        }
    }

    public function down(): void
    {
        Schema::create('vatican_units', function (Blueprint $table) {
            $table->id();
            $table->string('vatican_id', 64)->unique();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        foreach (DB::table('units')->whereNotNull('vatican_id')->orderBy('id')->get() as $unit) {
            DB::table('vatican_units')->insert([
                'vatican_id' => $unit->vatican_id,
                'name' => $unit->vatican_name ?? $unit->internal_name ?? $unit->name,
                'is_active' => (bool) $unit->is_active,
                'synced_at' => $unit->synced_at,
                'created_at' => $unit->created_at,
                'updated_at' => $unit->updated_at,
            ]);
        }

        DB::table('units')->where('in_system', false)->delete();

        Schema::table('units', function (Blueprint $table) {
            $table->dropIndex(['in_system']);
            $table->dropColumn(['in_system', 'vatican_name', 'is_active', 'synced_at']);
        });
    }
};
