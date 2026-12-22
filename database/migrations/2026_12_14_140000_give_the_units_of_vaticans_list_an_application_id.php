<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('units', 'in_system')) {
            return;
        }

        $held = [];

        foreach (DB::table('units')->whereNotNull('application_id')->pluck('application_id') as $number) {
            $held[(int) $number] = true;
        }

        $top = max((int) DB::table('units')->max('application_id'), (int) DB::table('units')->max('id'));

        $waiting = DB::table('units')->where('in_system', false)->whereNull('application_id')->orderBy('id')->pluck('id')
            ->map(fn ($id): int => (int) $id);

        $clashing = $waiting->filter(fn (int $id): bool => isset($held[$id]))->values();

        DB::table('units')->where('in_system', false)->whereNull('application_id')->whereNotIn('id', $clashing->all())
            ->update(['application_id' => DB::raw('id')]);

        foreach ($clashing as $id) {
            DB::table('units')->where('id', $id)->update(['application_id' => ++$top]);
        }
    }

    public function down(): void
    {
        if (!Schema::hasColumn('units', 'in_system')) {
            return;
        }

        DB::table('units')->where('in_system', false)->update(['application_id' => null]);
    }
};
