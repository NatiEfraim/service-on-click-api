<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $moved = false;

        foreach (['units', 'departments'] as $table) {
            $oldIndex = "{$table}_code_num_unique";

            if (Schema::hasIndex($table, $oldIndex)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropUnique($oldIndex));
            }

            if (!Schema::hasColumn($table, 'application_id')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->unsignedBigInteger('application_id')->nullable()->after('name_en');
                });
            }

            if (!Schema::hasColumn($table, 'application_name')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->string('application_name', 40)->nullable()->after('application_id');
                });
            }

            $moved = $this->move($table, 'code_num', 'application_id') || $moved;
            $moved = $this->move($table, 'code_name', 'application_name') || $moved;

            if (!Schema::hasIndex($table, ['application_id'], 'unique')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unique('application_id'));
            }
        }

        $this->giveEveryRowAnApplicationId('units');
        $this->giveEveryRowAnApplicationId('departments');

        foreach (DB::table('units')->where(fn ($query) => $query->whereNull('application_name')->orWhere('application_name', ''))->get(['id', 'name']) as $unit) {
            DB::table('units')->where('id', $unit->id)->update(['application_name' => mb_substr((string) $unit->name, 0, 40)]);
        }

        if (!$moved) {
            return;
        }

        foreach (['units', 'departments'] as $table) {
            if (Schema::hasColumn($table, 'is_exported')) {
                DB::table($table)->update(['is_exported' => false]);
            }
        }

        if (Schema::hasColumn('users', 'is_exported_role')) {
            foreach (['unit_id' => 'units', 'department_id' => 'departments'] as $column => $table) {
                $ids = DB::table($table)->whereColumn('application_id', '!=', 'id')->pluck('id')->all();

                if ($ids !== [] && Schema::hasColumn('users', $column)) {
                    DB::table('users')->whereIn($column, $ids)->update(['is_exported_role' => false]);
                }
            }
        }
    }

    public function down(): void
    {
        foreach (['units', 'departments'] as $table) {
            $newIndex = "{$table}_application_id_unique";

            if (Schema::hasIndex($table, $newIndex)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropUnique($newIndex));
            }

            if (!Schema::hasColumn($table, 'code_num')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->unsignedBigInteger('code_num')->nullable()->after('name_en');
                });
            }

            if ($table === 'departments' && !Schema::hasColumn($table, 'code_name')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->string('code_name', 40)->nullable()->after('name_en');
                });
            }

            $this->move($table, 'application_id', 'code_num');

            if ($table === 'departments') {
                $this->move($table, 'application_name', 'code_name');
            } elseif (Schema::hasColumn($table, 'application_name')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('application_name'));
            }

            if (!Schema::hasIndex($table, ['code_num'], 'unique')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unique('code_num'));
            }
        }
    }

    private function move(string $table, string $from, string $to): bool
    {
        if (!Schema::hasColumn($table, $from)) {
            return false;
        }

        DB::table($table)->whereNotNull($from)->update([$to => DB::raw($from)]);

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($from));

        return true;
    }

    private function giveEveryRowAnApplicationId(string $table): void
    {
        $taken = DB::table($table)->whereNotNull('application_id')->pluck('application_id')->map(fn ($value): int => (int) $value)->all();
        $next = max([0, (int) DB::table($table)->max('id'), ...$taken]) + 1;

        foreach (DB::table($table)->whereNull('application_id')->orderBy('id')->pluck('id') as $id) {
            $id = (int) $id;
            $applicationId = in_array($id, $taken, true) ? $next++ : $id;

            DB::table($table)->where('id', $id)->update(['application_id' => $applicationId]);
            $taken[] = $applicationId;
        }
    }
};
