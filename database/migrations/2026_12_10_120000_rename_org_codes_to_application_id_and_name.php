<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * application_id / application_name (2026-12-10), for LIVE databases (dev and prod upgrade with `php artisan migrate
 * --force`): what the mobile application knows a unit or a department by.
 *
 *   units.code_num        -> units.application_id          (the number is carried over)
 *   units.application_name                                 (new; starts as the unit's letter, units.name)
 *   departments.code_num  -> departments.application_id    (the number is carried over)
 *   departments.code_name -> departments.application_name  (the name is carried over; 10 -> 40 characters)
 *
 * Each column is moved the same plain way on every database engine: the new column is added, the values are copied
 * into it, and only then the old column is dropped - so no value is lost, and nothing depends on how an engine
 * renames a column or an index.
 *
 * application_id used to be empty until somebody typed a number in, and was read as "the row id" meanwhile. It now
 * HOLDS the row id by default, so every existing row is given its own id here (a row whose id another row was given
 * by hand takes the first number above everything in use - two rows never share one).
 *
 * The same columns are folded into the create migration (a fresh install / run:all builds them there), so every step
 * is guarded - on a database that already has a piece, that piece is skipped. Only when it really moved a column does
 * it also clear the org export flags once: the org file has new keys (unit_id, application_name, department_id), so
 * the whole tree goes out again in the new shape; and the people of a unit or a department whose application id is
 * not its row id go out once more in the users file, which carried the row id for them until now.
 */
return new class extends Migration
{
    public function up(): void
    {
        $moved = false;

        foreach (['units', 'departments'] as $table) {
            // The old unique index goes first: a column cannot be dropped from under its index.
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

        // The query builder, not the models: no event fires and updated_at stays as it is (the exports read it as the
        // row's version when they mark the row as sent).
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

    /**
     * Back to the names of before: code_num and code_name, with the numbers and the names carried back into them
     * (code_name keeps its 40 characters - narrowing it could cut a name). units.application_name, which had no
     * column before, goes.
     */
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

    /** Copies a column's values into the column that replaces it and drops the old one; true when the table still had the old one. */
    private function move(string $table, string $from, string $to): bool
    {
        if (!Schema::hasColumn($table, $from)) {
            return false;
        }

        DB::table($table)->whereNotNull($from)->update([$to => DB::raw($from)]);

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($from));

        return true;
    }

    /** Every row without an application id gets its own id - or, when another row already answers to that number, the first free one above everything in use. */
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
