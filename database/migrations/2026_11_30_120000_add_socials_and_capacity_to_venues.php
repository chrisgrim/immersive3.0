<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Venues get what organizations got: Threads and Bluesky (handles) and
 * LinkedIn (a page link). And how many people fit: the smallest and largest
 * audience, 1 to 1000 (1000 means "1000+"). All optional, so NULL until set.
 * The venues table is small.
 */
return new class extends Migration
{
    private const STRINGS = ['threadsHandle', 'blueskyHandle', 'linkedinUrl'];

    private const NUMBERS = ['capacity_min', 'capacity_max'];

    public function up(): void
    {
        Schema::table('venues', function (Blueprint $table) {
            foreach (self::STRINGS as $column) {
                if (! Schema::hasColumn('venues', $column)) {
                    $table->string($column)->nullable();
                }
            }
            foreach (self::NUMBERS as $column) {
                if (! Schema::hasColumn('venues', $column)) {
                    $table->unsignedSmallInteger($column)->nullable();
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('venues', function (Blueprint $table) {
            foreach ([...self::STRINGS, ...self::NUMBERS] as $column) {
                if (Schema::hasColumn('venues', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
