<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * users.in_app: whether the mobile application holds this person's access - set when a users-file row with access goes
 * out, cleared when the empty row that takes it away goes out (UsersExportService). Without it a person who lost their
 * last mobile permission was left out of the file, and the application kept what they had.
 *
 * Everybody already sent with some permission is taken to be there.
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

        DB::table('users')
            ->where('is_exported_role', true)
            ->whereIn('id', DB::table('model_has_permissions')->where('model_type', 'App\\Models\\User')->select('model_id'))
            ->update(['in_app' => true]);
    }

    public function down(): void
    {
        if (!Schema::hasColumn('users', 'in_app')) {
            return;
        }

        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('in_app'));
    }
};
