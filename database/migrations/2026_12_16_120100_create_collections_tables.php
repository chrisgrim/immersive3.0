<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A collection is a page gathering published listings from any organizer,
 * in editions. A festival is the first kind (`kind` = festival); a connected
 * series under different names may come later. Pages are made by admins
 * only and handed to an organizer to keep (editor_organizer_id). Nothing on
 * the site says "collection": people see a festival at /festival/{slug}.
 *
 * New tables only: the old code keeps running against them.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('SET SESSION lock_wait_timeout = 10');

        if (! Schema::hasTable('collections')) {
            Schema::create('collections', function (Blueprint $table) {
                $table->id();
                $table->string('kind', 32)->default('festival')->index();
                $table->string('slug')->unique();
                $table->string('name');
                // The top box: the festival's core info, as rich text (purified on save and on render).
                $table->text('intro')->nullable();
                $table->string('largeImagePath')->nullable();
                $table->string('thumbImagePath')->nullable();
                // Who keeps the page. Indexed, no foreign key, as projects do.
                $table->unsignedBigInteger('editor_organizer_id')->nullable()->index();
                // The edition the page leads with; the rest are past. Set when an
                // edition is created, so the newest is current unless staff say otherwise.
                $table->unsignedBigInteger('current_edition_id')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('collection_editions')) {
            Schema::create('collection_editions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('collection_id')->index();
                // Named by year ("2027"), though a year may hold more than one ("2027 Winter").
                $table->string('name');
                $table->date('starts_on')->nullable();
                $table->date('ends_on')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('collection_edition_event')) {
            Schema::create('collection_edition_event', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('collection_edition_id');
                $table->unsignedBigInteger('event_id')->index();
                $table->unsignedInteger('position')->default(0);
                $table->timestamps();
                $table->unique(['collection_edition_id', 'event_id'], 'collection_edition_event_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('collection_edition_event');
        Schema::dropIfExists('collection_editions');
        Schema::dropIfExists('collections');
    }
};
