<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * users.in_app for everybody, for a database where 2026_12_16_090000_add_in_app_to_users ran in its first form: that one
 * marked only the people already sent with a permission, so a super admin (a role alone), or somebody who had lost their
 * last permission earlier, would have kept their access in the application after losing it here.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->update(['in_app' => true]);
    }

    /** Who was not marked is not known any more; the column itself goes with add_in_app_to_users. */
    public function down(): void
    {
    }
};
