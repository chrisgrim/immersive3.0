<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A tour's later stop, approved while the stop it joins was not live yet: the
 * moderator who confirmed the link, and when. It joins by itself once that
 * stop is published (LinkEventToProject::joinWaitingOn).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('SET SESSION lock_wait_timeout = 10');

        if (Schema::hasColumn('project_link_requests', 'waiting_confirmed_by')) {
            return;
        }

        Schema::table('project_link_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('waiting_confirmed_by')->nullable();
            $table->timestamp('waiting_confirmed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('project_link_requests', function (Blueprint $table) {
            $table->dropColumn(['waiting_confirmed_by', 'waiting_confirmed_at']);
        });
    }
};
