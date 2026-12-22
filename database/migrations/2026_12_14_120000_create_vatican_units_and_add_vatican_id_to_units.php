<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vatican_units', function (Blueprint $table) {
            $table->id();
            $table->string('vatican_id', 64)->unique();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        Schema::table('units', function (Blueprint $table) {
            $table->string('vatican_id', 64)->nullable()->unique()->after('application_name');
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
