<?php

namespace App\Support\Collections;

use App\Models\AuditLog;
use App\Models\CollectionEdition;
use App\Models\Event;
use App\Models\EventCollection;
use App\Models\Organizer;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Mews\Purifier\Facades\Purifier;

/**
 * The writes the website's editor (HostCollectionController) and Claude's
 * tools (App\Mcp\Tools\*Collection*) share, so a page made either way follows
 * the same rules. Who may do it is asked before, through EventCollectionPolicy.
 */
class CollectionWriter
{
    public const NOT_INVITED = 'Festival pages are by invitation. Ask Everything Immersive to turn them on for your organization.';

    /** Whether this person may add a festival that $organizer keeps: an admin, or the invited team itself. */
    public static function mayAddUnder(User $user, ?Organizer $organizer): bool
    {
        return $organizer !== null
            && ($user->isAdmin() || ($user->belongsToOrganization($organizer) && $organizer->allowsFestivals()));
    }

    /**
     * A new page. An invited team's festival waits for a moderator (status
     * r); an admin's page is published at once, and a collection is always an
     * admin's. The address is made from the name.
     */
    public static function create(User $user, string $kind, string $name, ?Organizer $organizer = null, ?string $intro = null): EventCollection
    {
        $name = trim($name);
        $status = $user->isAdmin() ? EventCollection::STATUS_PUBLISHED : EventCollection::STATUS_REVIEW;
        // A collection is Everything Immersive's own: no organizer keeps it, whatever was sent.
        $organizer = $kind === EventCollection::KIND_COLLECTION ? null : $organizer;

        return DB::transaction(function () use ($user, $kind, $name, $organizer, $intro, $status) {
            $collection = EventCollection::create([
                'kind' => $kind,
                'status' => $status,
                'name' => $name,
                'slug' => EventCollection::uniqueSlug($name, $kind),
                'intro' => self::cleanIntro($intro),
                'editor_organizer_id' => $organizer?->id,
                'created_by' => $user->id,
            ]);

            AuditLog::record($collection, 'collection.created', $user, ['kind' => $kind, 'editor_organizer_id' => $collection->editor_organizer_id, 'status' => $status]);

            return $collection;
        });
    }

    /** The same cleaning the site's other rich text gets (curated blurbs); an empty box is stored as nothing. */
    public static function cleanIntro(?string $intro): ?string
    {
        $clean = trim((string) Purifier::clean((string) $intro, 'blurb'));

        return in_array($clean, ['', '<p></p>'], true) ? null : $clean;
    }

    /**
     * A festival's new edition leads the page from now on, every older one is
     * past; unless it is dated earlier than the one leading now: a 2024 added
     * for history under a live 2027 stays in the past. A collection's new
     * list goes last, with no dates and nothing leading.
     *
     * @param  array{name: string, starts_on?: ?string, ends_on?: ?string}  $data
     * @param  bool  $reuse  hand back the one already going by this name, if there is one by now
     */
    public static function addPart(EventCollection $collection, array $data, User $user, bool $reuse = false): CollectionEdition
    {
        return DB::transaction(function () use ($collection, $data, $user, $reuse) {
            // The page's row, locked: two lists added at once take two places.
            EventCollection::whereKey($collection->id)->lockForUpdate()->first();

            // Two batches for one new list, sent together, fill one list.
            $there = $reuse ? self::partNamed($collection, $data['name'])->first() : null;
            if ($there) {
                return $there;
            }

            if ($collection->isCollection()) {
                $edition = $collection->editions()->create([
                    'name' => $data['name'],
                    'position' => ((int) CollectionEdition::where('collection_id', $collection->id)->max('position')) + 1,
                ]);
            } else {
                $edition = $collection->editions()->create($data);

                if (! self::isBackfill($collection, $edition)) {
                    $collection->update(['current_edition_id' => $edition->id]);
                }
            }

            AuditLog::record($collection, 'collection.edition_added', $user, ['edition' => $edition->only(['id', 'name'])]);

            return $edition;
        });
    }

    /**
     * Any change to which shows a list holds, or their order: one at a time
     * per page, so the website's editor and Claude's tools never work out a
     * place from a list the other is changing.
     */
    public static function locked(EventCollection $collection, callable $change): mixed
    {
        return DB::transaction(function () use ($collection, $change) {
            EventCollection::whereKey($collection->id)->lockForUpdate()->first();

            return $change();
        });
    }

    /** The lists or editions going by this name, capitals aside. @return Collection<int, CollectionEdition> */
    public static function partNamed(EventCollection $collection, string $name): Collection
    {
        return $collection->editions()->get()
            ->filter(fn (CollectionEdition $edition) => mb_strtolower($edition->name) === mb_strtolower(trim($name)))
            ->values();
    }

    /** Dated, and earlier than the edition leading the page now (also dated). */
    private static function isBackfill(EventCollection $collection, CollectionEdition $new): bool
    {
        $current = $collection->current_edition_id ? $collection->editions()->find($collection->current_edition_id) : null;

        return $current !== null
            && $new->starts_on !== null
            && $current->starts_on !== null
            && $new->starts_on->lt($current->starts_on);
    }

    /**
     * A collection's lists in a new order: every one of them, once each.
     *
     * @param  array<int, int>  $ids
     * @return bool false when $ids are not exactly the lists it has
     */
    public static function orderParts(EventCollection $collection, array $ids, User $user): bool
    {
        return DB::transaction(function () use ($collection, $ids, $user) {
            EventCollection::whereKey($collection->id)->lockForUpdate()->first();
            $held = CollectionEdition::where('collection_id', $collection->id)->pluck('id');

            if (count($ids) !== $held->count() || $held->diff($ids)->isNotEmpty()) {
                return false;
            }

            foreach (array_values($ids) as $index => $id) {
                CollectionEdition::whereKey($id)->update(['position' => $index + 1]);
            }

            $collection->touch();
            AuditLog::record($collection, 'collection.lists_reordered', $user);

            return true;
        });
    }

    /**
     * The whole of one edition or list, in order: what is not in $ids leaves
     * it. The listings must be ones the caller may put there (ListingMatcher).
     *
     * @param  callable(Collection<int, int>): array<int, int>  $order  from the ids held now to the ids wanted
     * @return array{added: array<int, int>, removed: array<int, int>, gone: array<int, int>, total: int} gone: taken off the site just now, so not put in
     */
    public static function setShows(EventCollection $collection, CollectionEdition $edition, callable $order, User $user): array
    {
        return DB::transaction(function () use ($collection, $edition, $order, $user) {
            // Under a lock on the page's row, so the ids held are the ones changed.
            EventCollection::whereKey($collection->id)->lockForUpdate()->first();

            $held = $edition->events()->pluck('events.id')->map(fn ($id) => (int) $id);
            $wanted = collect($order($held))->map(fn ($id) => (int) $id)->unique()->values();

            // A new one must still be live; one deleted a moment ago keeps the row it has.
            $new = $wanted->diff($held);
            $gone = $new->diff(Event::whereKey($new->all())->where('status', Event::STATUS_PUBLISHED)->pluck('id'))->values();
            $wanted = $wanted->diff($gone)->values();

            if ($wanted->all() === $held->values()->all()) {
                return ['added' => [], 'removed' => [], 'gone' => $gone->all(), 'total' => $held->count()];
            }

            // Not sync(): it would also drop a deleted listing's place, which it gets back when restored.
            $leaving = $held->diff($wanted);
            if ($leaving->isNotEmpty()) {
                $edition->events()->detach($leaving->all());
            }
            foreach ($wanted as $index => $id) {
                $held->contains($id)
                    ? $edition->events()->updateExistingPivot($id, ['position' => $index + 1])
                    : $edition->events()->attach($id, ['position' => $index + 1]);
            }
            $collection->touch();

            $changes = ['added' => $wanted->diff($held)->values()->all(), 'removed' => $leaving->values()->all()];
            AuditLog::record($collection, 'collection.shows_set', $user, ['edition' => $edition->id, ...$changes]);

            return [...$changes, 'gone' => $gone->all(), 'total' => $wanted->count()];
        });
    }
}
