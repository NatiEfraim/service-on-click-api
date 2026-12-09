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
            // Letter (H, N, M, R) the mobile app uses; UnitEnum resolves units by it. The org API calls it code_name.
            $table->string('name');
            // Display name used in this system only; empty means "show the letter".
            $table->string('internal_name', 40)->nullable();
            // For the future export schema (2026-12-01): a technical English name, and a stable numeric code that
            // defaults to the row id until somebody sets it. Neither leaves the system today.
            $table->string('name_en', 100)->nullable();
            $table->unsignedBigInteger('code_num')->nullable()->unique();
            // The delta flag of the org export (2026-12-07, OrgExportService): 0 = this unit waits for the next org
            // file. Set to 0 again whenever its code_num, its letter or is_deleted changes, or a department of it changes.
            $table->boolean('is_exported')->default(false);
            // A deleted unit goes out ONE more time, with is_deleted true in the org file (2026-12-09).
            $table->boolean('is_deleted')->default(0);
            $table->timestamps();
        });

        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_id')->constrained('units')->onDelete('cascade');
            // The name the organization screen shows, and the one the org file carries (2026-12-07).
            $table->string('name', 40);
            // An English name, a short latin code letter ("code_name") and a stable numeric code defaulting to the row
            // id. Of these only code_num leaves the system, beside the name, in the org file; the rest stay inside.
            $table->string('name_en', 100)->nullable();
            $table->string('code_name', 10)->nullable();
            $table->unsignedBigInteger('code_num')->nullable()->unique();
            // The delta flag of the org export: 0 = this department waits for the next org file (its unit goes out
            // with it). Set to 0 again whenever its name, code_num, unit, is_active or is_deleted changes.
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
