<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An admin's featured rank on an event (config/featured.php): featured_rank
 * is 0 for nearly every row, featured_decay_at the moment the next point
 * drops (null while unfeatured). Appended with defaults so MySQL adds them
 * instantly and the running code never sees a null rank. The legacy `rank`
 * column stays as it is: nothing reads it, and nearly every row holds 1.
 *
 * Same shape as 2026_11_05_120400: lock timeout, a check before each step so
 * a stopped run can run again, ALGORITHM=INSTANT / INPLACE so MySQL refuses
 * instead of quietly copying the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('SET SESSION lock_wait_timeout = 10');

        $add = [];
        if (! Schema::hasColumn('events', 'featured_rank')) {
            $add[] = 'ADD COLUMN `featured_rank` tinyint unsigned NOT NULL DEFAULT 0';
        }
        if (! Schema::hasColumn('events', 'featured_decay_at')) {
            $add[] = 'ADD COLUMN `featured_decay_at` timestamp NULL DEFAULT NULL';
        }
        if ($add !== []) {
            DB::statement('ALTER TABLE events '.implode(', ', $add).', ALGORITHM=INSTANT');
        }

        // The hourly decay reads "featured and due": a handful of rows out of
        // thousands, found through this index. Built online.
        if (! Schema::hasIndex('events', 'events_featured_decay_at_index')) {
            DB::statement('ALTER TABLE events ADD INDEX events_featured_decay_at_index (featured_decay_at), ALGORITHM=INPLACE, LOCK=NONE');
        }
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropIndex('events_featured_decay_at_index');
        });

        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['featured_rank', 'featured_decay_at']);
        });
    }
};
