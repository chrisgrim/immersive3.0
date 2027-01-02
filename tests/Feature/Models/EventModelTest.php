<?php

use App\Models\Event;
use App\Models\Events\Location;
use App\Models\Events\RemoteLocation;
use App\Models\Events\Show;
use App\Models\Genre;
use App\Models\Image;
use App\Models\Organizer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->user = User::factory()->create();
});

// ----- newEvent() -----

test('newEvent creates a draft event with status 0 and a location and advisories', function () {
    $organizer = Organizer::factory()->create();

    $this->actingAs($this->user);
    $event = Event::newEvent($organizer->id);

    expect($event)->toBeInstanceOf(Event::class);
    expect($event->status)->toBe('0');
    expect($event->organizer_id)->toBe($organizer->id);
    expect($event->user_id)->toBe($this->user->id);
    expect($event->slug)->toStartWith('new-event-');

    // location + advisories rows created via the relations
    expect($event->location()->exists())->toBeTrue();
    expect($event->advisories()->exists())->toBeTrue();
});

test('newEvent uses the authenticated user id as the owner', function () {
    $organizer = Organizer::factory()->create();
    $other = User::factory()->create();

    $this->actingAs($other);
    $event = Event::newEvent($organizer->id);

    expect($event->user_id)->toBe($other->id);
});

// ----- finalSlug() -----

test('finalSlug returns the plain base slug when no collision exists', function () {
    $event = Event::factory()->create(['name' => 'Unique Show Name']);

    expect(Event::finalSlug($event))->toBe('unique-show-name');
});

test('finalSlug excludes the event itself so its own slug does not count as a collision', function () {
    // event already owns slug 'taken-name'; finalSlug should still return base
    $event = Event::factory()->create(['name' => 'Taken Name', 'slug' => 'taken-name']);

    expect(Event::finalSlug($event))->toBe('taken-name');
});

test('finalSlug falls back to the city when the base slug is taken', function () {
    Event::factory()->create(['name' => 'Shared Title', 'slug' => 'shared-title']);

    $event = Event::factory()->create(['name' => 'Shared Title', 'slug' => 'placeholder-slug']);
    Location::factory()->create(['event_id' => $event->id, 'city' => 'London']);
    $event->load('location');

    expect(Event::finalSlug($event))->toBe('shared-title-london');
});

test('finalSlug never doubles a city the name already ends with', function () {
    Event::factory()->create(['name' => 'The Magic Table (Hong Kong)', 'slug' => 'the-magic-table-hong-kong']);

    $organizer = Organizer::factory()->create(['name' => 'Magic Table']);
    $event = Event::factory()->create(['name' => 'The Magic Table (Hong Kong)', 'slug' => 'placeholder-hk', 'organizer_id' => $organizer->id]);
    Location::factory()->create(['event_id' => $event->id, 'city' => 'Hong Kong']);
    $event->load(['location', 'organizer']);

    // Not "...-hong-kong-hong-kong": the organizer suffix, or a number.
    expect(Event::finalSlug($event))->toBe('the-magic-table-hong-kong-magic-table');
});

test('finalSlug falls back to the organizer name when base and city are taken', function () {
    Event::factory()->create(['name' => 'Shared Title', 'slug' => 'shared-title']);
    Event::factory()->create(['name' => 'x', 'slug' => 'shared-title-paris']);

    $organizer = Organizer::factory()->create(['name' => 'Cool Org']);
    $event = Event::factory()->create([
        'name' => 'Shared Title',
        'slug' => 'placeholder-2',
        'organizer_id' => $organizer->id,
    ]);
    Location::factory()->create(['event_id' => $event->id, 'city' => 'Paris']);
    $event->load(['location', 'organizer']);

    expect(Event::finalSlug($event))->toBe('shared-title-cool-org');
});

test('finalSlug adds an incremental numeric suffix when base city and organizer all collide', function () {
    $organizer = Organizer::factory()->create(['name' => 'Repeat Org']);

    Event::factory()->create(['name' => 'Repeat Title', 'slug' => 'repeat-title']);
    Event::factory()->create(['name' => 'x', 'slug' => 'repeat-title-berlin']);
    Event::factory()->create(['name' => 'x', 'slug' => 'repeat-title-repeat-org']);

    $event = Event::factory()->create([
        'name' => 'Repeat Title',
        'slug' => 'placeholder-3',
        'organizer_id' => $organizer->id,
    ]);
    Location::factory()->create(['event_id' => $event->id, 'city' => 'Berlin']);
    $event->load(['location', 'organizer']);

    // incremental suffix starts at 2
    expect(Event::finalSlug($event))->toBe('repeat-title-2');
});

test('finalSlug counts soft-deleted events as collisions via withTrashed', function () {
    // Deleting now releases the slug; a row deleted before that still holds
    // it, and events.slug is unique across trashed rows too.
    $trashed = Event::factory()->create(['name' => 'Ghost Title', 'slug' => 'ghost-title']);
    $trashed->delete();
    DB::table('events')->where('id', $trashed->id)->update(['slug' => 'ghost-title']);

    $organizer = Organizer::factory()->create(['name' => 'Ghost Org']);
    $event = Event::factory()->create([
        'name' => 'Ghost Title',
        'slug' => 'placeholder-ghost',
        'organizer_id' => $organizer->id,
    ]);
    $event->load('organizer');

    // base 'ghost-title' is taken by the trashed row, no location => org fallback
    expect(Event::finalSlug($event))->toBe('ghost-title-ghost-org');
});

// ----- getMostExpensive() -----

test('getMostExpensive returns the highest price across published live events', function () {
    $event = Event::factory()->published()->create([
        'closingDate' => now()->addDays(10),
    ]);
    $event->tickets()->create(['name' => 'Tier 10', 'ticket_price' => 10, 'currency' => 'USD', 'description' => '']);
    $event->tickets()->create(['name' => 'Tier 55', 'ticket_price' => 55, 'currency' => 'USD', 'description' => '']);

    $other = Event::factory()->published()->create([
        'closingDate' => now()->addDays(10),
    ]);
    $other->tickets()->create(['name' => 'Tier 30', 'ticket_price' => 30, 'currency' => 'USD', 'description' => '']);

    expect(Event::getMostExpensive())->toEqual(55);
});

test('getMostExpensive returns null when there are no qualifying events', function () {
    // a draft (not status p) and a closed published event => neither qualifies
    $draft = Event::factory()->draft()->create(['closingDate' => now()->addDays(5)]);
    $draft->tickets()->create(['name' => 'Tier 99', 'ticket_price' => 99, 'currency' => 'USD', 'description' => '']);

    expect(Event::getMostExpensive())->toBeNull();
});

test('getMostExpensive ignores published events whose closingDate is in the past', function () {
    $closed = Event::factory()->published()->create(['closingDate' => now()->subDay()]);
    $closed->tickets()->create(['name' => 'Tier 200', 'ticket_price' => 200, 'currency' => 'USD', 'description' => '']);

    $live = Event::factory()->published()->create(['closingDate' => now()->addDay()]);
    $live->tickets()->create(['name' => 'Tier 12', 'ticket_price' => 12, 'currency' => 'USD', 'description' => '']);

    expect(Event::getMostExpensive())->toEqual(12);
});

// ----- countUnpublishedEvents() -----

test('countUnpublishedEvents counts drafts and rejected, not live, embargoed or in review', function () {
    $organizer = Organizer::factory()->create();

    Event::factory()->create(['organizer_id' => $organizer->id, 'status' => 'd']);
    Event::factory()->create(['organizer_id' => $organizer->id, 'status' => '0']);
    Event::factory()->create(['organizer_id' => $organizer->id, 'status' => 'n']);
    // excluded (in review waits on EI, not on the organizer):
    Event::factory()->create(['organizer_id' => $organizer->id, 'status' => 'r']);
    Event::factory()->published()->create(['organizer_id' => $organizer->id]);
    Event::factory()->create(['organizer_id' => $organizer->id, 'status' => 'e']);

    expect(Event::countUnpublishedEvents($organizer->id))->toBe(3);
});

test('countUnpublishedEvents is scoped to the given organizer', function () {
    $a = Organizer::factory()->create();
    $b = Organizer::factory()->create();

    Event::factory()->draft()->create(['organizer_id' => $a->id]);
    Event::factory()->draft()->create(['organizer_id' => $b->id]);
    Event::factory()->draft()->create(['organizer_id' => $b->id]);

    expect(Event::countUnpublishedEvents($a->id))->toBe(1);
    expect(Event::countUnpublishedEvents($b->id))->toBe(2);
});

// ----- getFirstShowTicketsAttribute -----

test('firstShowTickets returns the event tiers and ignores leftover show copies', function () {
    $event = Event::factory()->create();

    $show = Show::factory()->create(['event_id' => $event->id, 'date' => now()->addDays(1)]);
    $event->tickets()->create(['name' => 'General', 'ticket_price' => 20]);
    // A stale per-show copy from before tiers moved onto the event.
    $show->tickets()->create(['name' => 'Old Copy', 'ticket_price' => 99]);

    expect(Event::findOrFail($event->id)->firstShowTickets->pluck('name')->all())->toBe(['General']);
    expect(Event::with('shows.tickets')->findOrFail($event->id)->firstShowTickets->pluck('name')->all())->toBe(['General']);
});

test('firstShowTickets returns an empty collection when the event has no shows', function () {
    $event = Event::factory()->create();
    $fresh = Event::findOrFail($event->id);

    expect($fresh->firstShowTickets)->toHaveCount(0);
});

// ----- duplicate() -----

test('duplicate creates a distinct row with its own slug copy name and draft status', function () {
    Storage::fake('digitalocean');

    $event = Event::factory()->published()->create([
        'name' => 'Original Event',
        'attendance_type_id' => 1,
    ]);
    $event->advisories()->create([]);
    $event->location()->create(['city' => 'Toronto']);

    $copy = $event->duplicate();

    expect($copy->id)->not->toBe($event->id);
    expect($copy->slug)->not->toBe($event->slug);
    expect($copy->slug)->toStartWith('new-event-');
    expect($copy->name)->toBe('Original Event (Copy)');
    expect($copy->status)->toBe('0');
    expect($copy->published_at)->toBeNull();
    // hasLocation is derived from attendance_type_id === 1 (in-person)
    expect($copy->hasLocation)->toBeTrue();

    // distinct rows persisted
    expect(Event::withTrashed()->whereIn('id', [$event->id, $copy->id])->count())->toBe(2);
});

test('duplicate leaves the old show history behind, like the shows', function () {
    Storage::fake('digitalocean');

    $event = Event::factory()->published()->create(['attendance_type_id' => 1]);
    $event->advisories()->create([]);
    $event->forceFill(['show_history' => \App\Support\ShowHistory::pack(['2001-05-01', '2001-05-02'], '2001-12-31')])->save();

    expect(Event::findOrFail($event->id)->show_history['runs'])->toHaveCount(1);

    $copy = $event->duplicate();

    expect(Event::findOrFail($copy->id)->show_history)->toBeNull();
});

test('duplicate clones genres and creates fresh empty location and advisories rows', function () {
    Storage::fake('digitalocean');

    $event = Event::factory()->create(['attendance_type_id' => 2]);
    $event->advisories()->create(['audience' => 'adults']);
    $event->location()->create(['city' => 'Madrid']);

    $g1 = Genre::factory()->create();
    $g2 = Genre::factory()->create();
    $event->genres()->sync([$g1->id, $g2->id]);

    $copy = $event->duplicate();

    // genres carried over
    expect($copy->genres->pluck('id')->sort()->values()->all())
        ->toBe(collect([$g1->id, $g2->id])->sort()->values()->all());

    // a new location row exists for the copy, distinct from the original
    expect($copy->location)->not->toBeNull();
    expect($copy->location->id)->not->toBe($event->location->id);
    // note: duplicate() intentionally creates an EMPTY location (city not copied)
    expect($copy->location->city)->toBeNull();

    // advisories replicated (audience carried over) with its own row
    expect($copy->advisories)->not->toBeNull();
    expect($copy->advisories->id)->not->toBe($event->advisories->id);
    expect($copy->advisories->audience)->toBe('adults');

    // attendance_type_id 2 (remote) => hasLocation false
    expect($copy->hasLocation)->toBeFalse();
});

test('duplicate copies image records through ImageHandler when source files exist', function () {
    Storage::fake('digitalocean');

    $event = Event::factory()->create(['attendance_type_id' => 1, 'slug' => 'has-image-event']);
    $event->advisories()->create([]);
    $event->location()->create([]);

    $image = Image::factory()->create([
        'imageable_id' => $event->id,
        'imageable_type' => Event::class,
        'large_image_path' => 'event-images/has-image-event/orig.webp',
        'thumb_image_path' => 'event-images/has-image-event/orig-thumb.webp',
        'rank' => 0,
    ]);

    // ImageHandler only copies files that already exist on the disk
    Storage::disk('digitalocean')->put('/public/'.$image->large_image_path, 'large-webp');
    Storage::disk('digitalocean')->put('/public/event-images/has-image-event/orig.jpg', 'large-jpg');
    Storage::disk('digitalocean')->put('/public/'.$image->thumb_image_path, 'thumb-webp');
    Storage::disk('digitalocean')->put('/public/event-images/has-image-event/orig-thumb.jpg', 'thumb-jpg');

    $copy = $event->duplicate();

    // a new image record is attached to the copy
    expect($copy->images)->toHaveCount(1);
    $newImage = $copy->images->first();
    expect($newImage->id)->not->toBe($image->id);
    // new image path is namespaced under the copy's slug directory
    expect($newImage->large_image_path)->toContain('event-images/'.$copy->slug);
    // rank-0 primary image also updates the model's own image columns
    expect($copy->largeImagePath)->toBe($newImage->large_image_path);
});

// ----- toSearchableArray() -----

test('toSearchableArray reflects a show added after showsSelect was already loaded once', function () {
    // Regression test for the exact bug commit 2647957 fixed: without an
    // explicit reload scoped to showsSelect, a show added later in the same
    // request — after something earlier already lazy-loaded showsSelect —
    // would read back stale cached relation data here instead of the real
    // current set.
    $event = Event::factory()->published()->create();
    $event->shows()->create(['date' => now()->addWeek()]);

    $event->load('showsSelect'); // simulates something else in the request having already touched it
    expect($event->showsSelect)->toHaveCount(1);

    $event->shows()->create(['date' => now()->addWeeks(2)]); // added AFTER that load

    $array = $event->toSearchableArray();

    expect($array['shows'])->toHaveCount(2);
});

test('toSearchableArray sends only recent and upcoming shows, so years of history stay indexable', function () {
    // Each show is a nested object and Elasticsearch refuses a document with
    // more than 10,000; search only ever asks about today onward.
    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-09-27 15:00:00', 'UTC'));
    $event = Event::factory()->published()->create();
    $event->shows()->create(['date' => '2011-06-01 12:00:00']);
    $event->shows()->create(['date' => '2026-09-24 23:59:59']); // just before the window
    $event->shows()->create(['date' => '2026-09-25 00:00:00']); // first moment kept
    $event->shows()->create(['date' => '2026-10-04 12:00:00']);

    $dates = collect($event->toSearchableArray()['shows'])->map(fn ($s) => (string) $s->date)->all();

    expect($dates)->toBe(['2026-09-25 00:00:00', '2026-10-04 12:00:00']);
});

test('toSearchableArray keeps every upcoming show of a schedule at the cap, plus the just-past ones', function () {
    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-09-27 15:00:00', 'UTC'));
    $event = Event::factory()->published()->create();
    $now = now();
    $rows = collect(range(1, \App\Models\Events\Show::MAX_ROWS))
        ->map(fn ($i) => ['event_id' => $event->id, 'date' => $now->copy()->addDays($i)->format('Y-m-d 12:00:00'), 'created_at' => $now, 'updated_at' => $now])
        ->push(['event_id' => $event->id, 'date' => '2026-09-26 12:00:00', 'created_at' => $now, 'updated_at' => $now])
        ->push(['event_id' => $event->id, 'date' => '2026-09-25 12:00:00', 'created_at' => $now, 'updated_at' => $now]);
    $rows->chunk(1000)->each(fn ($chunk) => \App\Models\Events\Show::insert($chunk->values()->all()));

    $shows = $event->toSearchableArray()['shows'];

    expect($shows)->toHaveCount(\App\Models\Events\Show::MAX_ROWS + 2)
        ->and((string) collect($shows)->last()->date)->toBe($now->copy()->addDays(\App\Models\Events\Show::MAX_ROWS)->format('Y-m-d 12:00:00'));
});

test('toSearchableArray returns the ids of every attached remote location', function () {
    $event = Event::factory()->published()->create();
    $zoom = RemoteLocation::create(['name' => 'Zoom', 'slug' => 'zoom', 'admin' => true, 'rank' => 0, 'user_id' => $this->user->id]);
    $telephone = RemoteLocation::create(['name' => 'Telephone', 'slug' => 'telephone', 'admin' => true, 'rank' => 0, 'user_id' => $this->user->id]);
    $event->remotelocations()->attach([$zoom->id, $telephone->id]);

    $array = $event->fresh()->toSearchableArray();

    expect($array['remote_location_ids'])->toEqualCanonicalizing([$zoom->id, $telephone->id]);
});

test('searchableWith declares every relation toSearchableArray reads, except showsSelect', function () {
    // showsSelect is deliberately excluded — see its own explicit load() in
    // toSearchableArray and the staleness test above for why a loadMissing()
    // (which skips an already-loaded relation) isn't safe for it specifically.
    $event = Event::factory()->published()->create();

    expect($event->searchableWith())->toEqualCanonicalizing(['location', 'tickets', 'genreSelect', 'remotelocations']);
});

test('toSearchableArray does not issue extra queries for relations already eager-loaded via searchableWith', function () {
    // This is what DocumentFactory::makeFromModels() does for every
    // searchable operation (bulk reindex and single-model sync alike) — see
    // Elastic\ScoutDriverPlus\Searchable::registerSearchableMacros() and
    // Event::searchableWith(). Proves the eager-loading actually gets used
    // (property access, not a fresh method-chained query) rather than just
    // being declared and ignored.
    $event = Event::factory()->published()->create();
    $genre = Genre::factory()->create();
    $event->genres()->attach($genre->id);
    $event->tickets()->create(['name' => 'Tier 25', 'ticket_price' => 25, 'currency' => 'USD', 'description' => '']);
    $zoom = RemoteLocation::create(['name' => 'Zoom', 'slug' => 'zoom', 'admin' => true, 'rank' => 0, 'user_id' => $this->user->id]);
    $event->remotelocations()->attach($zoom->id);

    $preloaded = Event::with($event->searchableWith())->findOrFail($event->id);
    // showsSelect is loaded explicitly by toSearchableArray itself regardless.
    $preloaded->load('showsSelect');

    DB::enableQueryLog();
    $array = $preloaded->toSearchableArray();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    // Only showsSelect's own explicit (always-fresh) reload should query —
    // location/tickets/genreSelect/remotelocations were already
    // loaded above and must not be queried again.
    expect($queries)->toHaveCount(1);
    expect($queries[0]['query'])->toContain('shows');

    // Not just "no extra queries" — the eager-loaded data has to actually
    // come through correctly too. A hasMany relation with a partial
    // select() (showsSelect) silently returns EMPTY
    // results when eager-loaded unless its own foreign key is in that
    // select list, since Eloquent needs it to match rows back to the
    // parent — a real bug this same fix caught and corrected.
    expect(collect($array['priceranges'])->pluck('price')->all())->toBe([25]);
    expect(collect($array['genres'])->pluck('genre_id')->all())->toBe([$genre->id]);
    expect($array['remote_location_ids'])->toBe([$zoom->id]);
});
