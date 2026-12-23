<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Festival pages are by invitation: an admin turns them on for an organizer
 * (the MCP tool allow-festivals; there is no button on the site), and that
 * organizer's team can then add a festival from the Festivals page. Off for
 * every organizer until then.
 *
 * One added column with a default, at the end of the table so MySQL adds it
 * without a rebuild: the old code keeps running against it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('SET SESSION lock_wait_timeout = 10');

        if (! Schema::hasColumn('organizers', 'can_create_festivals')) {
            Schema::table('organizers', function (Blueprint $table) {
                $table->boolean('can_create_festivals')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('organizers', 'can_create_festivals')) {
            Schema::table('organizers', function (Blueprint $table) {
                $table->dropColumn('can_create_festivals');
            });
        }
    }
};
