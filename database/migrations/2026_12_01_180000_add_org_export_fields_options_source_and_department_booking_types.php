<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('units', 'name_en')) {
            Schema::table('units', function (Blueprint $table) {
                $table->string('name_en', 100)->nullable()->after('internal_name');
            });
        }

        if (!Schema::hasColumn('units', 'code_num') && !Schema::hasColumn('units', 'application_id')) {
            Schema::table('units', function (Blueprint $table) {
                $table->unsignedBigInteger('code_num')->nullable()->unique()->after('name_en');
            });
        }

        if (!Schema::hasColumn('departments', 'name_en')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->string('name_en', 100)->nullable()->after('name');
            });
        }

        if (!Schema::hasColumn('departments', 'code_name') && !Schema::hasColumn('departments', 'application_name')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->string('code_name', 10)->nullable()->after('name_en');
            });
        }

        if (!Schema::hasColumn('departments', 'code_num') && !Schema::hasColumn('departments', 'application_id')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->unsignedBigInteger('code_num')->nullable()->unique()->after('code_name');
            });
        }

        if (!Schema::hasColumn('form_fields', 'options_source')) {
            Schema::table('form_fields', function (Blueprint $table) {
                $table->string('options_source', 30)->nullable()->after('depends_on');
            });
        }

        if (!Schema::hasIndex('unit_has_booking_types', 'unit_has_booking_types_unit_id_booking_type_id_unique')) {
            $duplicateIds = DB::table('unit_has_booking_types as younger')
                ->join('unit_has_booking_types as older', function ($join) {
                    $join->on('younger.unit_id', '=', 'older.unit_id')
                        ->on('younger.booking_type_id', '=', 'older.booking_type_id')
                        ->on('younger.id', '>', 'older.id');
                })
                ->pluck('younger.id')
                ->unique()
                ->all();

            if ($duplicateIds !== []) {
                DB::table('unit_has_booking_types')->whereIn('id', $duplicateIds)->delete();
            }

            Schema::table('unit_has_booking_types', function (Blueprint $table) {
                $table->unique(['unit_id', 'booking_type_id']);
            });
        }

        if (!Schema::hasTable('department_has_booking_types')) {
            Schema::create('department_has_booking_types', function (Blueprint $table) {
                $table->id();
                $table->foreignId('department_id')->constrained('departments')->onDelete('cascade');
                $table->foreignId('booking_type_id')->constrained('booking_types')->onDelete('cascade');
                $table->timestamps();

                $table->unique(['department_id', 'booking_type_id'], 'department_booking_type_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('department_has_booking_types');

        if (Schema::hasIndex('unit_has_booking_types', 'unit_has_booking_types_unit_id_booking_type_id_unique')) {
            Schema::table('unit_has_booking_types', function (Blueprint $table) {
                $table->dropUnique(['unit_id', 'booking_type_id']);
            });
        }

        if (Schema::hasColumn('form_fields', 'options_source')) {
            Schema::table('form_fields', fn (Blueprint $table) => $table->dropColumn('options_source'));
        }

        foreach (['code_num', 'code_name', 'name_en'] as $column) {
            if (Schema::hasColumn('departments', $column)) {
                Schema::table('departments', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }

        foreach (['code_num', 'name_en'] as $column) {
            if (Schema::hasColumn('units', $column)) {
                Schema::table('units', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
