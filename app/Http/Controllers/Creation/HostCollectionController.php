<?php

namespace App\Http\Controllers\Creation;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CollectionEdition;
use App\Models\Event;
use App\Models\EventCollection;
use App\Models\Organizer;
use App\Support\Collections\CollectionWriter;
use App\Support\PhotoGallery;
use App\Support\Projects\InstanceAddress;
use App\Support\Projects\RunRow;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Festival pages, the way venues work: the Festivals page (/hosting/festivals)
 * lists the pages you keep and adds one; the editor (/hosting/festival/{slug}/edit,
 * EventCollectionPolicy::edit) is for the team that keeps a page: its words
 * and photo, its editions, and the listings in each. Who keeps it, its
 * address and deleting it are an admin's (settings/destroy, the policy's
 * update/delete), on the editor too. Approval is AdminCollectionController.
 *
 * Collections (EventCollection::KIND_COLLECTION) use the same screens at
 * /hosting/collections and /hosting/series/{slug}/edit, for admins alone: no
 * organizer, no approval, lists in an admin's order instead of dated editions.
 * The routes say which kind a list or a new page is ($kind).
 */
class HostCollectionController extends Controller
{
    /** One photo: the page shows only its tall main picture, as a show run's does. */
    public const MAX_PHOTOS = 1;

    /** How many listings one search answers with. */
    public const SEARCH_LIMIT = 8;

    // ----- the Festivals page -----

    /**
     * Your festivals: every one you keep (admins: every one there is), 20 a
     * page. Or, at /hosting/collections, the collections: admins only.
     */
    public function index(Request $request, string $kind = EventCollection::KIND_FESTIVAL)
    {
        $user = $request->user();
        $collections = $kind === EventCollection::KIND_COLLECTION;

        if ($collections) {
            $this->authorize('create', [EventCollection::class, $kind]);
        }

        $festivals = EventCollection::query()
            ->where('kind', $kind)
            ->unless($user->isAdmin(), fn ($query) => $query->keptBy($user))
            ->with('editor:id,name')
            ->withIsPublic()
            ->orderBy('name')
            ->paginate(20)
            ->fragment('festivals')
            ->through(fn (EventCollection $collection) => $this->row($collection));

        return view('collections.index', [
            'festivals' => $festivals,
            'kind' => $kind,
            'canCreate' => $user->can('create', [EventCollection::class, $kind]),
            'createUrl' => self::pagesUrl($kind).'/new',
            'heading' => match (true) {
                $collections => 'Collections',
                $user->isAdmin() => 'Festivals',
                default => $festivals->total() === 1 ? 'Your festival' : 'Your festivals',
            },
        ]);
    }

    /** Add a festival: its name and which of your organizers runs it (admins: any). A collection: its name. */
    public function create(Request $request, string $kind = EventCollection::KIND_FESTIVAL)
    {
        $this->authorize('create', [EventCollection::class, $kind]);
        $user = $request->user();

        return view('collections.create', ['pageFestival' => [
            'kind' => $kind,
            'pages_url' => self::pagesUrl($kind),
            'admin' => $user->isAdmin(),
            // The organizers this person may add one under; an admin searches every organizer instead.
            'organizers' => $user->isAdmin() ? [] : Organizer::belongingTo($user)
                ->where('can_create_festivals', true)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Organizer $organizer) => $organizer->only(['id', 'name']))
                ->values(),
        ]]);
    }

    /**
     * Add a festival, or (admins only) a collection. An invited team's page
     * waits for a moderator (status r, the approval queue); an admin's is
     * published at once. The address is made from the name; an admin can
     * change it on the editor afterwards.
     */
    public function store(Request $request, string $kind = EventCollection::KIND_FESTIVAL)
    {
        $this->authorize('create', [EventCollection::class, $kind]);
        $user = $request->user();
        $organizer = null;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', 'regex:/[\p{L}\p{N}]/u'],
            // A festival always belongs to an organizer; a collection never does.
            'organizer_id' => $kind === EventCollection::KIND_FESTIVAL ? ['required', 'integer'] : ['prohibited'],
        ]);

        if ($kind === EventCollection::KIND_FESTIVAL) {
            $organizer = Organizer::find($validated['organizer_id']);

            if (! CollectionWriter::mayAddUnder($user, $organizer)) {
                if ($user->isAdmin()) {
                    throw ValidationException::withMessages(['organizer_id' => 'That organizer does not exist.']);
                }

                // One refusal whether the organizer is unknown, someone else's or
                // not invited: it confirms nothing about other organizers.
                abort(403, CollectionWriter::NOT_INVITED);
            }
        }

        try {
            $collection = CollectionWriter::create($user, $kind, $validated['name'], $organizer);
        } catch (UniqueConstraintViolationException) {
            // Two people naming one at once: the second asks again and gets the next free address.
            throw ValidationException::withMessages(['name' => 'That name was taken just now. Please try again.']);
        }

        return response()->json(['collection' => $this->row($collection->load('editor:id,name'))], 201);
    }

    /** The page listing every one of a kind: /hosting/festivals or /hosting/collections. */
    private static function pagesUrl(string $kind): string
    {
        return route($kind === EventCollection::KIND_COLLECTION ? 'hosting.lists' : 'hosting.festivals', [], false);
    }

    /** A page that was sent back goes to the moderators again once its keeper has changed it. */
    public function submit(Request $request, EventCollection $collection)
    {
        // The row decides, under the lock a moderator's approval takes: one
        // approved meanwhile stays approved.
        DB::transaction(function () use ($collection) {
            $locked = EventCollection::whereKey($collection->id)->lockForUpdate()->first();
            abort_unless($locked?->status === EventCollection::STATUS_REJECTED, 422, 'Only a festival that was sent back can be sent for review again.');
            $locked->update(['status' => EventCollection::STATUS_REVIEW]);
        });

        AuditLog::record($collection, 'collection.submitted', $request->user());

        return $request->expectsJson()
            ? response()->json($this->pageData($collection->refresh()))
            : redirect()->route('hosting.festivals');
    }

    // ----- the editor -----

    public function edit(EventCollection $collection)
    {
        return view('collections.edit', ['pageCollection' => $this->pageData($collection)]);
    }

    /**
     * Admins only (EventCollectionPolicy::update, on the route): the page's
     * address and who keeps it. Shown on the editor to admins alone.
     */
    public function settings(Request $request, EventCollection $collection)
    {
        $validated = $request->validate([
            // Nobody keeps a collection but the admins.
            'editor_organizer_id' => $collection->isCollection() ? ['prohibited'] : ['sometimes', 'required', 'integer'],
            'slug' => ['sometimes', 'required', 'string', 'max:255', 'regex:'.EventCollection::SLUG_PATTERN],
        ]);

        if (isset($validated['editor_organizer_id']) && ! Organizer::whereKey($validated['editor_organizer_id'])->exists()) {
            throw ValidationException::withMessages(['editor_organizer_id' => 'That organizer does not exist.']);
        }

        try {
            // One transaction under a lock on the row: the address check, the
            // write, the redirect the updated hook keeps for the old address
            // and the audit row land together, and two admins' edits queue up.
            $collection = DB::transaction(function () use ($request, $validated, $collection) {
                $collection = EventCollection::whereKey($collection->id)->lockForUpdate()->firstOrFail();

                if (isset($validated['slug']) && $validated['slug'] !== $collection->slug && EventCollection::slugTaken($validated['slug'], $collection->kind, $collection->id)) {
                    throw ValidationException::withMessages(['slug' => self::taken($validated['slug'])]);
                }

                $before = $collection->only(array_keys($validated));
                $collection->update($validated);

                if ($collection->wasChanged()) {
                    AuditLog::record($collection, 'collection.updated', $request->user(), ['before' => $before, 'after' => $collection->only(array_keys($validated))]);
                }

                return $collection;
            });
        } catch (UniqueConstraintViolationException) {
            // Two admins at once: the second finds the address taken after all.
            throw ValidationException::withMessages(['slug' => self::taken($validated['slug'] ?? $collection->slug)]);
        }

        return response()->json($this->pageData($collection->refresh()));
    }

    /** Admins only (EventCollectionPolicy::delete): taken off the site; its editions and picks stay with the soft-deleted row, so a restore is possible. */
    public function destroy(Request $request, EventCollection $collection)
    {
        $collection->delete();

        AuditLog::record($collection, 'collection.deleted', $request->user());

        return response()->json(['deleted' => true, 'redirect' => self::pagesUrl($collection->kind)]);
    }

    private static function taken(string $slug): string
    {
        return "The address \"{$slug}\" is taken.";
    }

    public function update(Request $request, EventCollection $collection)
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', 'regex:/[\p{L}\p{N}]/u'],
            'intro' => ['sometimes', 'nullable', 'string', 'max:20000'],
        ]);

        if (array_key_exists('intro', $validated)) {
            $validated['intro'] = CollectionWriter::cleanIntro($validated['intro']);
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

    /** A new edition (which leads the page, see CollectionWriter::addPart), or a collection's new list, last. */
    public function storeEdition(Request $request, EventCollection $collection)
    {
        CollectionWriter::addPart($collection, $request->validate($this->editionRules($collection)), $request->user());

        return response()->json($this->pageData($collection->refresh()));
    }

    /** A collection's lists in their new order: every one of them, once each. */
    public function orderLists(Request $request, EventCollection $collection)
    {
        abort_unless($collection->isCollection(), 404);

        $validated = $request->validate(['list_ids' => ['required', 'array'], 'list_ids.*' => ['integer', 'distinct']]);

        if (! CollectionWriter::orderParts($collection, array_map('intval', $validated['list_ids']), $request->user())) {
            throw ValidationException::withMessages(['list_ids' => 'That order does not match the lists here. Please reload and try again.']);
        }

        return response()->json($this->pageData($collection->refresh()));
    }

    public function updateEdition(Request $request, EventCollection $collection, CollectionEdition $edition)
    {
        $this->assertBelongs($collection, $edition);

        $edition->update($request->validate($this->editionRules($collection)));

        AuditLog::record($collection, 'collection.edition_updated', $request->user(), ['edition' => $edition->only(['id', 'name'])]);

        return response()->json($this->pageData($collection->refresh()));
    }

    /** Staff or the keeper may lead with an older edition (a year added for history should not take over). */
    public function makeCurrent(Request $request, EventCollection $collection, CollectionEdition $edition)
    {
        $this->assertBelongs($collection, $edition);
        // A collection's lists all show open: none of them leads.
        abort_if($collection->isCollection(), 404);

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

        $alreadyIn = fn () => ValidationException::withMessages(['event_id' => "That show is already in this {$collection->partNoun()}."]);

        try {
            CollectionWriter::locked($collection, function () use ($collection, $edition, $validated, $alreadyIn) {
                if ($edition->events()->whereKey($validated['event_id'])->exists()) {
                    throw $alreadyIn();
                }

                $position = ((int) $edition->events()->max('collection_edition_event.position')) + 1;
                $edition->events()->attach($validated['event_id'], ['position' => $position]);
                $collection->touch();
            });
        } catch (UniqueConstraintViolationException) {
            // Two saves at once: the second finds it there after all.
            throw $alreadyIn();
        }

        AuditLog::record($collection, 'collection.show_added', $request->user(), ['edition' => $edition->id, 'event_id' => (int) $validated['event_id']]);

        return response()->json($this->pageData($collection->refresh()));
    }

    public function removeEvent(Request $request, EventCollection $collection, CollectionEdition $edition, int $event)
    {
        $this->assertBelongs($collection, $edition);

        CollectionWriter::locked($collection, function () use ($collection, $edition, $event) {
            abort_unless($edition->events()->detach($event) > 0, 404);

            $collection->touch();
        });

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

        $sent = collect($validated['event_ids'])->map(fn ($id) => (int) $id)->sort()->values();

        CollectionWriter::locked($collection, function () use ($collection, $edition, $validated, $sent) {
            $held = $edition->events()->pluck('events.id')->map(fn ($id) => (int) $id)->sort()->values();

            if ($held->all() !== $sent->all()) {
                throw ValidationException::withMessages(['event_ids' => "That order does not match the shows in this {$collection->partNoun()}. Please reload and try again."]);
            }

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
    private function editionRules(EventCollection $collection): array
    {
        $name = ['name' => ['required', 'string', 'max:60', 'regex:/[\p{L}\p{N}]/u']];

        // A collection's lists have no dates: any sent are left out.
        return $collection->isCollection() ? $name : [
            ...$name,
            'starts_on' => ['nullable', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
        ];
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

    /** Not open to visitors yet: why, for the keeper. Null once it is public. */
    private function statusNote(EventCollection $collection): ?string
    {
        return match (true) {
            $collection->status === EventCollection::STATUS_REVIEW => 'Waiting for a moderator to approve it. You can keep editing; it opens to visitors once approved and a published show is in it.',
            $collection->status === EventCollection::STATUS_REJECTED => 'Sent back by a moderator. Change it, then send it again.',
            ! $collection->rowIsPublic() => $collection->isCollection() ? 'It opens to visitors once a published show is in one of its lists.' : 'Approved. It opens to visitors once a published show is in one of its editions.',
            default => null,
        };
    }

    /** One row of the Festivals page (festivals-list.vue). */
    private function row(EventCollection $collection): array
    {
        return [
            'id' => $collection->id,
            'name' => $collection->name,
            'slug' => $collection->slug,
            'image' => $collection->largeImagePath,
            'editor' => $collection->editor?->name,
            'status' => $collection->status,
            'public' => $collection->rowIsPublic(),
            'reason' => $collection->rejectionReason(),
            'open_url' => $collection->editPath(),
            'show_url' => $collection->publicPath(),
            'submit_url' => $collection->status === EventCollection::STATUS_REJECTED ? $collection->hostingPath().'/submit' : null,
        ];
    }

    /** @return array<string, mixed> */
    private function pageData(EventCollection $collection): array
    {
        // Every listing picked, published or not, so the keeper sees what will
        // appear once a show is approved; the public page filters.
        $editions = $collection->editions()->with([
            'events' => fn ($query) => $query->with(['organizer:id,name,slug,status,user_id', 'location', 'remotelocations', 'images']),
        ])->get();

        InstanceAddress::primeFirstDays($editions->flatMap->events);

        $user = request()->user();

        return [
            'id' => $collection->id,
            'kind' => $collection->kind,
            'status' => $collection->status,
            // Why the page is not open yet, in the keeper's words; null once it is.
            'status_note' => $this->statusNote($collection),
            'rejection_reason' => $collection->rejectionReason(),
            'name' => $collection->name,
            'slug' => $collection->slug,
            'intro' => $collection->intro,
            'largeImagePath' => $collection->largeImagePath,
            'photos' => PhotoGallery::present($collection),
            'max_photos' => self::MAX_PHOTOS,
            'public_url' => $collection->publicPath(),
            // Where this page's saves go: one place to rename the address.
            'edit_base' => $collection->hostingPath(),
            'festivals_url' => self::pagesUrl($collection->kind),
            'editor' => $collection->editor?->only(['id', 'name']),
            // The admin-only settings (address, who keeps it, delete): shown to admins alone.
            'manage' => (bool) $user?->can('update', $collection),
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
