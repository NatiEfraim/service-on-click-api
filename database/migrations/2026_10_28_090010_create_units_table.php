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
            // The unit's letter (H, N, M, R): this system's own, permanent code of the unit - UnitEnum resolves units
            // by it and the org API calls it "code". It is also what application_name starts as.
            $table->string('name');
            // Display name used in this system only; empty means "show the letter".
            $table->string('internal_name', 40)->nullable();
            // A technical English name; it stays inside this system.
            $table->string('name_en', 100)->nullable();
            // What the mobile application knows the unit by (2026-12-10; live databases: 2026_12_10_120000, where
            // application_id is the column that used to be code_num). application_id is the ONE id the two systems
            // share - the org file sends it as unit_id, the users file as each person's unit_id, the application keeps
            // it as web_id - and defaults to the row id (App\Traits\HasApplicationId). application_name is the name
            // the application shows; it starts as the letter and the super admin may give another.
            $table->unsignedBigInteger('application_id')->nullable()->unique();
            $table->string('application_name', 40)->nullable();
            // The delta flag of the org export (2026-12-07, OrgExportService): 0 = this unit waits for the next org
            // file. Set to 0 again whenever its application_id, its application_name or is_deleted changes, or a
            // department of it changes.
            $table->boolean('is_exported')->default(false);
            // A deleted unit goes out ONE more time, with is_deleted true in the org file (2026-12-09).
            $table->boolean('is_deleted')->default(0);
            $table->timestamps();
        });

        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_id')->constrained('units')->onDelete('cascade');
            // The name the organization screen shows. It stays inside this system: the org file does not carry it.
            $table->string('name', 40);
            // A technical English name; it stays inside this system too.
            $table->string('name_en', 100)->nullable();
            // What the mobile application knows the department by (2026-12-10; live databases: 2026_12_10_120000,
            // where these are the columns that used to be code_num and code_name). application_id is the ONE id the
            // two systems share - the org file sends it as department_id, the users file as each person's
            // department_id, the application keeps it as web_id - and defaults to the row id
            // (App\Traits\HasApplicationId). application_name is the name the application shows: empty until the super
            // admin gives the department one, and the only thing of a department's naming that leaves the system.
            $table->unsignedBigInteger('application_id')->nullable()->unique();
            $table->string('application_name', 40)->nullable();
            // The delta flag of the org export: 0 = this department waits for the next org file (its unit goes out
            // with it). Set to 0 again whenever its application_id, application_name, unit, is_active or is_deleted
            // changes.
            $table->boolean('is_exported')->default(false);
            $table->boolean('is_active')->default(true);
            // 2026-12-09 (live databases: 2026_12_09_120000). The org file sends a department as is_deleted when this
            // is 1 OR the department is switched off (is_active = 0). No endpoint sets it yet.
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
