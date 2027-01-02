<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Room for an ordinary ticket in rupiah or dong: a 1,500,000 IDR dinner
 * (~$80) did not fit decimal(8,2), which stops at 999,999.99. decimal(10,2)
 * holds 99,999,999.99, the ceiling in EventUpdateRules::MAX_TICKET_PRICE.
 *
 * Widening only: every stored price stays exactly as it was, and the code
 * already on the server keeps working against the wider column. MySQL has to
 * copy the table for this (reads carry on, ticket saves wait), which is well
 * under a second at its size since tiers moved off the shows (~12,000 rows).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Gives up after 10 s rather than queueing behind a long statement
        // while every read of `tickets` queues behind it.
        DB::statement('SET SESSION lock_wait_timeout = 10');

        DB::statement('ALTER TABLE tickets MODIFY ticket_price DECIMAL(10, 2) NULL');
    }

    public function down(): void
    {
        DB::statement('SET SESSION lock_wait_timeout = 10');

        // Refused by MySQL's strict mode while any price is past 999,999.99,
        // rather than cutting that price down.
        DB::statement('ALTER TABLE tickets MODIFY ticket_price DECIMAL(8, 2) NULL');
    }
};
