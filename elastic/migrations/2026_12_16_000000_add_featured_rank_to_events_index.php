<?php
declare(strict_types=1);

use Elastic\Adapter\Indices\Mapping;
use Elastic\Migrations\Facades\Index;
use Elastic\Migrations\MigrationInterface;

/**
 * featured_rank: an admin's featured rank (config/featured.php), the first
 * key of the search listing's sort (Event::featuredFirstSort). Adding a
 * field to the mapping needs no reindex, and documents carry it once they
 * are written again (setting the rank syncs the event at once; every other
 * document reads as 0 through the sort's `missing`, which is what an
 * unfeatured event's rank is anyway).
 *
 * `long`, not `integer`: the index maps new fields dynamically, and a
 * document indexed before this runs (the deploy lands the code first, and
 * `elastic:migrate` is run by hand after it) brings the field in as the
 * type dynamic detection gives a JSON integer, which is long. The same
 * type here means this succeeds either way; `integer` would be refused
 * ("cannot be changed from long to integer") and block every later
 * migration. Same reasoning as closing_at's missing format.
 */
final class AddFeaturedRankToEventsIndex implements MigrationInterface
{
    public function up(): void
    {
        Index::putMapping('events', function (Mapping $mapping) {
            $mapping->long('featured_rank');
        });
    }

    public function down(): void
    {
        // A field cannot be removed from an Elasticsearch mapping in place.
    }
}
