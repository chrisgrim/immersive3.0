<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A collection's lists ("Winners", "Finalists") go in the order an admin puts
 * them; a festival's editions keep position 0 and go by date, as before.
 *
 * One added column with a default: the old code keeps running against it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('SET SESSION lock_wait_timeout = 10');

        if (! Schema::hasColumn('collection_editions', 'position')) {
            Schema::table('collection_editions', function (Blueprint $table) {
                $table->unsignedInteger('position')->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('collection_editions', 'position')) {
            Schema::table('collection_editions', function (Blueprint $table) {
                $table->dropColumn('position');
            });
        }
    }
};
