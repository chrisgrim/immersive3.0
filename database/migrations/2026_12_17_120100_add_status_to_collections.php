<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A festival page made by an invited team waits for a moderator before it
 * opens to visitors, as a venue does. The site's status letters: `r` under
 * review, `p` published, `n` sent back (rejected). Default `p`, so every
 * page made before this (by admins) stays as it is.
 *
 * One added column with a default: the old code keeps running against it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('SET SESSION lock_wait_timeout = 10');

        if (! Schema::hasColumn('collections', 'status')) {
            Schema::table('collections', function (Blueprint $table) {
                $table->char('status', 1)->default('p')->index()->after('kind');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('collections', 'status')) {
            Schema::table('collections', function (Blueprint $table) {
                $table->dropColumn('status');
            });
        }
    }
};
