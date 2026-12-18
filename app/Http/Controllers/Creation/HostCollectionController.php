<?php

namespace App\Http\Controllers\Creation;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CollectionEdition;
use App\Models\Event;
use App\Models\EventCollection;
use App\Support\PhotoGallery;
use App\Support\Projects\InstanceAddress;
use App\Support\Projects\RunRow;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Mews\Purifier\Facades\Purifier;

/**
 * For the team that keeps a festival's page (EventCollectionPolicy::edit):
 * its words and photo, its editions, and the listings in each. Who keeps it
 * and its address are an admin's (AdminCollectionController).
 */
class HostCollectionController extends Controller
{
    /** One photo: the page shows only its tall main picture, as a show run's does. */
    public const MAX_PHOTOS = 1;

    /** How many listings one search answers with. */
    public const SEARCH_LIMIT = 8;

    public function edit(EventCollection $collection)
    {
        return view('collections.edit', ['pageCollection' => $this->pageData($collection)]);
    }

    public function update(Request $request, EventCollection $collection)
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', 'regex:/[\p{L}\p{N}]/u'],
            'intro' => ['sometimes', 'nullable', 'string', 'max:20000'],
        ]);

        if (array_key_exists('intro', $validated)) {
            // The same cleaning the site's other rich text gets (curated blurbs).
            $clean = trim((string) Purifier::clean((string) $validated['intro'], 'blurb'));
            $validated['intro'] = in_array($clean, ['', '<p></p>'], true) ? null : $clean;
        }

        if (isset($validated['name'])) {
            $validated['name'] = trim($validated['name']);
        }

        $collection->update($validated);

        AuditLog::record($collection, 'collection.page_updated', $request->user(), ['fields' => array_keys($validated)]);

        return response()->json($this->pageData($collection->refresh()));
    }

    /** Its one photo, tall (900 by 1200), saved the event way (PhotoGallery). */
    public function photos(Request $request, EventCollection $collection)
    {
        $request->validate(PhotoGallery::rules(self::MAX_PHOTOS));

        PhotoGallery::sync($collection, $request, 'collection-images', fn () => [900, 1200], self::MAX_PHOTOS);

        AuditLog::record($collection, 'collection.photos_updated', $request->user());

        return response()->json($this->pageData($collection->refresh()));
    }

    /**
     * Published listings by name, from any organizer: that is the point of a
     * festival page. Nothing unpublished is ever offered, so the search
     * confirms nothing about an unannounced show.
     */
    public function searchEvents(Request $request, EventCollection $collection)
    {
        $keywords = trim((string) $request->query('keywords'));

        if (mb_strlen($keywords) < 2) {
            return response()->json([]);
        }

        $events = Event::query()
            ->where('status', Event::STATUS_PUBLISHED)
            ->where('name', 'like', '%'.addcslashes($keywords, '\\%_').'%')
            ->with(['organizer:id,name,slug,status', 'location', 'remotelocations', 'images'])
            ->orderByDesc('published_at')
            ->limit(self::SEARCH_LIMIT)
            ->get();

        InstanceAddress::primeFirstDays($events);

        return response()->json($events->map(fn (Event $event) => $this->listing($event))->values());
    }

    // ----- editions -----

    /**
     * A new edition leads the page from now on; every older one is past.
     * Unless it is dated earlier than the one leading now: a 2024 added for
     * history under a live 2027 stays in the past.
     */
    public function storeEdition(Request $request, EventCollection $collection)
    {
        $validated = $request->validate($this->editionRules());

        DB::transaction(function () use ($collection, $validated, $request) {
            $edition = $collection->editions()->create($validated);

            if (! $this->isBackfill($collection, $edition)) {
                $collection->update(['current_edition_id' => $edition->id]);
            }

            AuditLog::record($collection, 'collection.edition_added', $request->user(), ['edition' => $edition->only(['id', 'name'])]);
        });

        return response()->json($this->pageData($collection->refresh()));
    }

    public function updateEdition(Request $request, EventCollection $collection, CollectionEdition $edition)
    {
        $this->assertBelongs($collection, $edition);

        $edition->update($request->validate($this->editionRules()));

        AuditLog::record($collection, 'collection.edition_updated', $request->user(), ['edition' => $edition->only(['id', 'name'])]);

        return response()->json($this->pageData($collection->refresh()));
    }

    /** Staff or the keeper may lead with an older edition (a year added for history should not take over). */
    public function makeCurrent(Request $request, EventCollection $collection, CollectionEdition $edition)
    {
        $this->assertBelongs($collection, $edition);

        $collection->update(['current_edition_id' => $edition->id]);

        AuditLog::record($collection, 'collection.edition_made_current', $request->user(), ['edition' => $edition->only(['id', 'name'])]);

        return response()->json($this->pageData($collection->refresh()));
    }

    public function destroyEdition(Request $request, EventCollection $collection, CollectionEdition $edition)
    {
        $this->assertBelongs($collection, $edition);

        DB::transaction(function () use ($collection, $edition, $request) {
            $edition->events()->detach();
            $edition->delete();

            if ($collection->current_edition_id === $edition->id) {
                $collection->update(['current_edition_id' => $collection->editions()->value('id')]);
            }

            AuditLog::record($collection, 'collection.edition_removed', $request->user(), ['edition' => $edition->only(['id', 'name'])]);
        });

        return response()->json($this->pageData($collection->refresh()));
    }

    // ----- the listings in an edition -----

    public function addEvent(Request $request, EventCollection $collection, CollectionEdition $edition)
    {
        $this->assertBelongs($collection, $edition);

        $validated = $request->validate([
            'event_id' => ['required', 'integer', Rule::exists('events', 'id')->where('status', Event::STATUS_PUBLISHED)->whereNull('deleted_at')],
        ]);

        $alreadyIn = fn () => ValidationException::withMessages(['event_id' => 'That show is already in this edition.']);

        if ($edition->events()->whereKey($validated['event_id'])->exists()) {
            throw $alreadyIn();
        }

        $position = ((int) $edition->events()->max('collection_edition_event.position')) + 1;

        try {
            $edition->events()->attach($validated['event_id'], ['position' => $position]);
        } catch (UniqueConstraintViolationException) {
            // Two saves at once: the second finds it there after all.
            throw $alreadyIn();
        }

        $collection->touch();

        AuditLog::record($collection, 'collection.show_added', $request->user(), ['edition' => $edition->id, 'event_id' => (int) $validated['event_id']]);

        return response()->json($this->pageData($collection->refresh()));
    }

    public function removeEvent(Request $request, EventCollection $collection, CollectionEdition $edition, int $event)
    {
        $this->assertBelongs($collection, $edition);

        abort_unless($edition->events()->detach($event) > 0, 404);

        $collection->touch();

        AuditLog::record($collection, 'collection.show_removed', $request->user(), ['edition' => $edition->id, 'event_id' => $event]);

        return response()->json($this->pageData($collection->refresh()));
    }

    /** The whole list in its new order: every listing of the edition, once each. */
    public function orderEvents(Request $request, EventCollection $collection, CollectionEdition $edition)
    {
        $this->assertBelongs($collection, $edition);

        $validated = $request->validate([
            'event_ids' => ['required', 'array'],
            'event_ids.*' => ['integer', 'distinct'],
        ]);

        $held = $edition->events()->pluck('events.id')->map(fn ($id) => (int) $id)->sort()->values();
        $sent = collect($validated['event_ids'])->map(fn ($id) => (int) $id)->sort()->values();

        if ($held->all() !== $sent->all()) {
            throw ValidationException::withMessages(['event_ids' => 'That order does not match the shows in this edition. Please reload and try again.']);
        }

        DB::transaction(function () use ($collection, $edition, $validated) {
            foreach (array_values($validated['event_ids']) as $position => $eventId) {
                $edition->events()->updateExistingPivot($eventId, ['position' => $position]);
            }

            $collection->touch();
        });

        AuditLog::record($collection, 'collection.shows_reordered', $request->user(), ['edition' => $edition->id]);

        return response()->json($this->pageData($collection->refresh()));
    }

    // ----- helpers -----

    /** @return array<string, array<int, mixed>> */
    private function editionRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60', 'regex:/[\p{L}\p{N}]/u'],
            'starts_on' => ['nullable', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
        ];
    }

    /** Dated, and earlier than the edition leading the page now (also dated). */
    private function isBackfill(EventCollection $collection, CollectionEdition $new): bool
    {
        $current = $collection->current_edition_id ? $collection->editions()->find($collection->current_edition_id) : null;

        return $current !== null
            && $new->starts_on !== null
            && $current->starts_on !== null
            && $new->starts_on->lt($current->starts_on);
    }

    private function assertBelongs(EventCollection $collection, CollectionEdition $edition): void
    {
        abort_unless($edition->collection_id === $collection->id, 404);
    }

    /** @return array<string, mixed> */
    private function listing(Event $event): array
    {
        // A show that has gone off the site since it was picked (embargoed
        // again, back in review) belongs to its own organizer until it is
        // public: a festival's keepers see only that it is there, never its
        // new name, words, dates or picture, unless they can manage it.
        if ($event->status !== 'p' && ! request()->user()?->can('manage', $event)) {
            return [
                'id' => $event->id,
                'name' => null,
                'slug' => null,
                'status' => $event->status,
                'public_url' => null,
                'organizer' => null,
                'tag_line' => null,
                'place' => null,
                'dates' => null,
                'image' => null,
                'hidden' => true,
            ];
        }

        $row = RunRow::for($event);

        return [
            'id' => $event->id,
            'name' => $event->name,
            'slug' => $event->slug,
            'status' => $event->status,
            'public_url' => $event->publicPath(),
            'organizer' => $event->organizer?->only(['id', 'name']),
            'tag_line' => $event->tag_line,
            'place' => $row['place'],
            'dates' => $row['dates'],
            'image' => $row['image'],
        ];
    }

    /** @return array<string, mixed> */
    private function pageData(EventCollection $collection): array
    {
        // Every listing picked, published or not, so the keeper sees what will
        // appear once a show is approved; the public page filters.
        $editions = $collection->editions()->with([
            'events' => fn ($query) => $query->with(['organizer:id,name,slug,status', 'location', 'remotelocations', 'images']),
        ])->get();

        InstanceAddress::primeFirstDays($editions->flatMap->events);

        return [
            'id' => $collection->id,
            'kind' => $collection->kind,
            'name' => $collection->name,
            'slug' => $collection->slug,
            'intro' => $collection->intro,
            'largeImagePath' => $collection->largeImagePath,
            'photos' => PhotoGallery::present($collection),
            'max_photos' => self::MAX_PHOTOS,
            'public_url' => $collection->publicPath(),
            // Where this page's saves go: one place to rename the address.
            'edit_base' => '/hosting/'.EventCollection::PATH_PREFIX.'/'.$collection->slug,
            'editor' => $collection->editor?->only(['id', 'name']),
            'current_edition_id' => $collection->current_edition_id,
            'editions' => $editions->map(fn (CollectionEdition $edition) => [
                'id' => $edition->id,
                'name' => $edition->name,
                'starts_on' => $edition->starts_on?->toDateString(),
                'ends_on' => $edition->ends_on?->toDateString(),
                'dates' => $edition->datesLine(),
                'current' => $edition->id === $collection->current_edition_id,
                'events' => $edition->events->map(fn (Event $event) => $this->listing($event))->values(),
            ])->values(),
        ];
    }
}
