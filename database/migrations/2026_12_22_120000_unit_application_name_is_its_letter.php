<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('units')
            ->where('in_system', true)
            ->where(fn ($query) => $query->whereNull('application_name')->orWhereColumn('application_name', '!=', 'name'))
            ->update(['application_name' => DB::raw('name'), 'is_exported' => false]);
    }

    public function down(): void
    {
    }
};
