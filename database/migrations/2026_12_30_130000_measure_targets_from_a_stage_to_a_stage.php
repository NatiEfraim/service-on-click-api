<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const RANGE = ['booking_type_id', 'from_stage', 'to_stage'];

    public function up(): void
    {
        Schema::table('sla_targets', function (Blueprint $table) {
            $table->string('from_stage', 30)->default('received')->after('stage');
            $table->string('to_stage', 30)->default('closed')->after('from_stage');
            $table->foreignId('form_field_id')->nullable()->after('to_stage')->constrained('form_fields')->cascadeOnDelete();
            $table->foreignId('option_field_id')->nullable()->after('form_field_id')->constrained('option_fields')->cascadeOnDelete();

            $table->index(self::RANGE);
        });

        Schema::table('sla_targets', function (Blueprint $table) {
            $table->dropUnique(['booking_type_id', 'stage']);
        });

        Schema::table('sla_targets', function (Blueprint $table) {
            $table->dropColumn('stage');
        });
    }

    public function down(): void
    {
        DB::table('sla_targets')
            ->where(fn ($query) => $query
                ->where('from_stage', '<>', 'received')
                ->orWhere('to_stage', '<>', 'closed')
                ->orWhereNotNull('form_field_id')
                ->orWhereNotNull('option_field_id'))
            ->delete();

        Schema::table('sla_targets', function (Blueprint $table) {
            $table->string('stage', 30)->default('total')->after('booking_type_id');
            $table->unique(['booking_type_id', 'stage']);
        });

        Schema::table('sla_targets', function (Blueprint $table) {
            $table->dropForeign(['form_field_id']);
            $table->dropForeign(['option_field_id']);
            $table->dropIndex(self::RANGE);
        });

        Schema::table('sla_targets', function (Blueprint $table) {
            $table->dropColumn(['from_stage', 'to_stage', 'form_field_id', 'option_field_id']);
        });
    }
};
