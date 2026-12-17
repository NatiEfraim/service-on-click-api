<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * users.in_app: whether the mobile application may hold this person's access - set when their row of the users file goes
 * out (UsersExportService), and it stays set. Without it a person who lost their last mobile permission was left out of
 * the file, and the application kept what they had.
 *
 * Everybody already here is taken to be there, with or without a permission: a super admin holds a role alone, and
 * somebody may have lost their last permission before this column. The application skips a person it does not know.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'in_app')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('in_app')->default(false)->after('is_exported_role');
        });

        DB::table('users')->update(['in_app' => true]);
    }

    public function down(): void
    {
        if (!Schema::hasColumn('users', 'in_app')) {
            return;
        }

        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('in_app'));
    }
};
