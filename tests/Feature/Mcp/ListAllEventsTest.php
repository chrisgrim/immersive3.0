<?php

use App\Mcp\Servers\EiServer;
use App\Mcp\Tools\ListAllEvents;
use App\Models\Category;
use App\Models\Event;
use App\Models\Genre;
use App\Models\Organizer;
use App\Models\User;

function catalogUser(string $type = 'u'): User
{
    return User::factory()->create(['type' => $type, 'email_verified_at' => now()]);
}

/** An event under an organizer nobody in the test belongs to. */
function strangerEvent(array $overrides = [], ?Organizer $organizer = null): Event
{
    $owner = User::factory()->create(['type' => 'u', 'email_verified_at' => now()]);
    $organizer ??= Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'p']);

    return Event::factory()->create(array_merge([
        'organizer_id' => $organizer->id,
        'user_id' => $owner->id,
        'status' => 'p',
        'published_at' => now(),
    ], $overrides));
}

// ── the gap this tool exists to close ──────────────────────────────────

test('a moderator sees events under organizers they do not belong to', function () {
    strangerEvent(['name' => 'Imaginarium Utopia']);
    strangerEvent(['name' => 'Universal Horror Unleashed']);

    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class)
        ->assertOk()
        ->assertSee(['Imaginarium Utopia', 'Universal Horror Unleashed'])
        ->assertSee('not limited to your own organizers');
});

test('an admin sees every status, including other people\'s drafts', function () {
    strangerEvent(['name' => 'Someone Elses Draft', 'status' => '3', 'published_at' => null]);
    strangerEvent(['name' => 'Someone Elses Review', 'status' => 'r', 'published_at' => null]);

    EiServer::actingAs(catalogUser('a'))->tool(ListAllEvents::class)
        ->assertOk()
        ->assertSee(['Someone Elses Draft', 'Someone Elses Review']);
});

test('a regular user only sees the public catalog, never unpublished events', function () {
    strangerEvent(['name' => 'Public Listing']);
    strangerEvent(['name' => 'Private Draft', 'status' => '3', 'published_at' => null]);
    strangerEvent(['name' => 'Queued For Review', 'status' => 'r', 'published_at' => null]);

    EiServer::actingAs(catalogUser())->tool(ListAllEvents::class)
        ->assertOk()
        ->assertSee('Public Listing')
        ->assertDontSee(['Private Draft', 'Queued For Review']);
});

test('a regular user cannot widen the scope with the status filter', function () {
    strangerEvent(['name' => 'Private Draft', 'status' => '3', 'published_at' => null]);

    EiServer::actingAs(catalogUser())->tool(ListAllEvents::class, ['status' => 'draft'])
        ->assertOk()
        ->assertDontSee('Private Draft');
});

// ── filters ────────────────────────────────────────────────────────────

test('search matches on name', function () {
    strangerEvent(['name' => 'The Matrix Experience']);
    strangerEvent(['name' => 'Every Brilliant Thing']);

    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class, ['search' => 'matrix'])
        ->assertOk()
        ->assertSee('The Matrix Experience')
        ->assertDontSee('Every Brilliant Thing');
});

test('LIKE wildcards in the search term are matched literally', function () {
    strangerEvent(['name' => '100% Immersive']);
    strangerEvent(['name' => '1000 Doors']);

    // Unescaped, "100%" would also drag in "1000 Doors".
    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class, ['search' => '100%'])
        ->assertOk()
        ->assertSee('100% Immersive')
        ->assertDontSee('1000 Doors');
});

// Kathryn, 2026-09-30: finding every piece by one artist (Moment Factory,
// teamLab...) missed shows named after the piece, because the artist is only
// credited in the description. `text` searches that copy; `search` stays
// name-only so ordinary lookups stay precise.

test('text finds a show credited only in its description', function () {
    strangerEvent(['name' => 'Terra Lumina', 'description' => 'A night walk created by Moment Factory.']);
    strangerEvent(['name' => 'Every Brilliant Thing', 'description' => 'A solo show.']);

    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class, ['text' => 'moment factory'])
        ->assertOk()
        ->assertSee('Terra Lumina')
        ->assertDontSee('Every Brilliant Thing');
});

test('text also looks at the tag line and the online-show description', function () {
    strangerEvent(['name' => 'Tagline Credit', 'tag_line' => 'From the makers at teamLab']);
    strangerEvent(['name' => 'Remote Credit', 'remote_description' => 'Streamed live by teamLab']);
    strangerEvent(['name' => 'No Credit', 'description' => 'Nothing to see.']);

    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class, ['text' => 'teamlab'])
        ->assertOk()
        ->assertSee(['Tagline Credit', 'Remote Credit'])
        ->assertDontSee('No Credit');
});

test('search stays name-only and never matches the description', function () {
    strangerEvent(['name' => 'Terra Lumina', 'description' => 'Created by Moment Factory.']);

    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class, ['search' => 'moment factory'])
        ->assertOk()
        ->assertDontSee('Terra Lumina');
});

test('LIKE wildcards in the text term are matched literally', function () {
    strangerEvent(['name' => 'Percent Show', 'description' => 'Now 100% interactive.']);
    strangerEvent(['name' => 'Thousand Show', 'description' => '1000 rooms to explore.']);

    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class, ['text' => '100%'])
        ->assertOk()
        ->assertSee('Percent Show')
        ->assertDontSee('Thousand Show');
});

test('text search still shows a regular user published events only', function () {
    strangerEvent(['name' => 'Public Credit', 'description' => 'By Marshmallow Laser Feast.']);
    strangerEvent(['name' => 'Draft Credit', 'description' => 'By Marshmallow Laser Feast.', 'status' => '3', 'published_at' => null]);

    EiServer::actingAs(catalogUser())->tool(ListAllEvents::class, ['text' => 'marshmallow laser feast'])
        ->assertOk()
        ->assertSee('Public Credit')
        ->assertDontSee('Draft Credit');
});

test('straight and curly apostrophes match each other', function () {
    strangerEvent(['name' => 'Curly Credit', 'description' => 'Part of Punchdrunk’s new season.']);
    strangerEvent(['name' => 'Straight Credit', 'description' => "Part of Punchdrunk's new season."]);

    foreach (["Punchdrunk's", 'Punchdrunk’s'] as $typed) {
        EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class, ['text' => $typed])
            ->assertOk()
            ->assertSee(['Curly Credit', 'Straight Credit']);
    }
});

test('spaces around a search term are ignored', function () {
    strangerEvent(['name' => 'Terra Lumina', 'description' => 'Created by Moment Factory.']);

    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class, ['text' => '  moment factory  '])
        ->assertOk()
        ->assertSee('Terra Lumina');
    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class, ['search' => '  terra lumina '])
        ->assertOk()
        ->assertSee('Terra Lumina');
});

test('the organizer filter accepts an id or a name fragment', function () {
    $owner = catalogUser();
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'p', 'name' => 'Meow Wolf']);
    strangerEvent(['name' => 'Omega Mart'], $organizer);
    strangerEvent(['name' => 'Unrelated Show']);

    $moderator = catalogUser('m');

    EiServer::actingAs($moderator)->tool(ListAllEvents::class, ['organizer' => (string) $organizer->id])
        ->assertOk()->assertSee('Omega Mart')->assertDontSee('Unrelated Show');

    EiServer::actingAs($moderator)->tool(ListAllEvents::class, ['organizer' => 'meow'])
        ->assertOk()->assertSee('Omega Mart')->assertDontSee('Unrelated Show');
});

// ── category / genre ───────────────────────────────────────────────────
//
// Added after a tag-cleanup pass missed 2 of 72 events: with no category
// filter here, the only way to enumerate a category was scraping the site's
// own category page, which lazy-loads and drops cards silently.

test('the category filter accepts an id or a name fragment', function () {
    $escapeRooms = Category::factory()->create(['name' => 'Escape Rooms & Games']);
    strangerEvent(['name' => 'The Locked Vault', 'category_id' => $escapeRooms->id]);
    strangerEvent(['name' => 'A Theatre Show', 'category_id' => Category::factory()->create(['name' => 'Theatre'])->id]);

    $moderator = catalogUser('m');

    EiServer::actingAs($moderator)->tool(ListAllEvents::class, ['category' => (string) $escapeRooms->id])
        ->assertOk()->assertSee('The Locked Vault')->assertDontSee('A Theatre Show');

    EiServer::actingAs($moderator)->tool(ListAllEvents::class, ['category' => 'escape rooms'])
        ->assertOk()->assertSee('The Locked Vault')->assertDontSee('A Theatre Show');
});

test('a category name that matches nothing returns nothing, not everything', function () {
    strangerEvent(['name' => 'Some Event', 'category_id' => Category::factory()->create(['name' => 'Theatre'])->id]);

    // The failure mode being guarded: an empty id set turning into no filter,
    // which would silently answer a narrow question with the whole catalog.
    EiServer::actingAs(catalogUser('m'))
        ->tool(ListAllEvents::class, ['category' => 'no such category'])
        ->assertOk()->assertDontSee('Some Event')->assertSee('"total_matching":0');
});

test('the genre filter accepts an id or a name fragment and matches any of an event\'s genres', function () {
    $horror = Genre::factory()->create(['name' => 'Horror']);
    $tagged = strangerEvent(['name' => 'Haunted House']);
    $tagged->genres()->attach([$horror->id, Genre::factory()->create(['name' => 'Comedy'])->id]);
    strangerEvent(['name' => 'Untagged Show']);

    $moderator = catalogUser('m');

    EiServer::actingAs($moderator)->tool(ListAllEvents::class, ['genre' => (string) $horror->id])
        ->assertOk()->assertSee('Haunted House')->assertDontSee('Untagged Show');

    // "Comedy" is the event's second genre — matching must not require the first.
    EiServer::actingAs($moderator)->tool(ListAllEvents::class, ['genre' => 'comedy'])
        ->assertOk()->assertSee('Haunted House')->assertDontSee('Untagged Show');
});

test('an event matching two genres is not returned twice', function () {
    // whereHas, not a join — a join would duplicate the row per matching genre
    // and corrupt total_matching, which is what an audit counts against.
    $event = strangerEvent(['name' => 'Double Tagged']);
    $event->genres()->attach([
        Genre::factory()->create(['name' => 'Dark Comedy'])->id,
        Genre::factory()->create(['name' => 'Comedy Horror'])->id,
    ]);

    EiServer::actingAs(catalogUser('m'))
        ->tool(ListAllEvents::class, ['genre' => 'comedy'])
        ->assertOk()->assertSee(['Double Tagged', '"total_matching":1']);
});

test('summary rows carry the category and genres, so an audit needs no follow-up call', function () {
    $event = strangerEvent(['name' => 'Tagged Show', 'category_id' => Category::factory()->create(['name' => 'Escape Rooms & Games'])->id]);
    $event->genres()->attach(Genre::factory()->create(['name' => 'Puzzle'])->id);

    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class, ['search' => 'Tagged Show'])
        ->assertOk()
        ->assertSee('Escape Rooms & Games')
        ->assertSee('Puzzle');
});

test('closing_before finds the runs that are about to expire', function () {
    strangerEvent(['name' => 'Expiring Soon', 'closingDate' => now()->addDays(10)]);
    strangerEvent(['name' => 'Runs For Ages', 'closingDate' => now()->addYear()]);

    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class, [
        'closing_before' => now()->addDays(30)->format('Y-m-d H:i:s'),
    ])->assertOk()->assertSee('Expiring Soon')->assertDontSee('Runs For Ages');
});

test('closing_before and closing_after bound a window', function () {
    strangerEvent(['name' => 'Already Closed', 'closingDate' => now()->subMonth()]);
    strangerEvent(['name' => 'In The Window', 'closingDate' => now()->addDays(10)]);
    strangerEvent(['name' => 'Far Future', 'closingDate' => now()->addYear()]);

    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class, [
        'closing_after' => now()->format('Y-m-d H:i:s'),
        'closing_before' => now()->addDays(30)->format('Y-m-d H:i:s'),
    ])->assertOk()->assertSee('In The Window')->assertDontSee(['Already Closed', 'Far Future']);
});

test('the draft status group covers the wizard step markers, not just d', function () {
    strangerEvent(['name' => 'Marker Draft', 'status' => 'B', 'published_at' => null]);
    strangerEvent(['name' => 'Plain Draft', 'status' => 'd', 'published_at' => null]);
    strangerEvent(['name' => 'Live Listing']);

    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class, ['status' => 'draft'])
        ->assertOk()
        ->assertSee(['Marker Draft', 'Plain Draft'])
        ->assertDontSee('Live Listing');
});

test('the live status group covers published and embargoed', function () {
    strangerEvent(['name' => 'Published One']);
    strangerEvent(['name' => 'Embargoed One', 'status' => 'e', 'embargo_date' => now()->addMonth()]);
    strangerEvent(['name' => 'Rejected One', 'status' => 'n', 'published_at' => null]);

    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class, ['status' => 'live'])
        ->assertOk()
        ->assertSee(['Published One', 'Embargoed One'])
        ->assertDontSee('Rejected One');
});

test('archived events are excluded unless asked for', function () {
    strangerEvent(['name' => 'Shelved Show', 'archived' => true]);

    $moderator = catalogUser('m');

    EiServer::actingAs($moderator)->tool(ListAllEvents::class)
        ->assertOk()->assertDontSee('Shelved Show');

    EiServer::actingAs($moderator)->tool(ListAllEvents::class, ['include_archived' => true])
        ->assertOk()->assertSee('Shelved Show');
});

test('soft-deleted events never appear', function () {
    $event = strangerEvent(['name' => 'Deleted Show']);
    $event->delete();

    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class)
        ->assertOk()->assertDontSee('Deleted Show');
});

// ── paging and ordering ────────────────────────────────────────────────

test('results page with limit/offset and report where to continue', function () {
    foreach (range(1, 5) as $i) {
        strangerEvent(['name' => "Paged Show {$i}", 'closingDate' => now()->addDays($i)]);
    }

    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class, ['limit' => 2])
        ->assertOk()
        ->assertSee(['"total_matching":5', '"returned":2', '"next_offset":2'])
        ->assertSee(['Paged Show 1', 'Paged Show 2'])
        ->assertDontSee('Paged Show 3');

    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class, ['limit' => 2, 'offset' => 4])
        ->assertOk()
        ->assertSee(['"returned":1', '"next_offset":null'])
        ->assertSee('Paged Show 5');
});

test('closing_date sort puts the soonest first and undated events last', function () {
    strangerEvent(['name' => 'No Closing Date', 'closingDate' => null]);
    strangerEvent(['name' => 'Closes Later', 'closingDate' => now()->addMonths(6)]);
    strangerEvent(['name' => 'Closes First', 'closingDate' => now()->addDay()]);

    $response = EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class);
    $response->assertOk();

    $ref = new ReflectionObject($response);
    $prop = $ref->getProperty('response');
    $prop->setAccessible(true);
    $text = json_encode($prop->getValue($response)->toArray());

    expect(strpos($text, 'Closes First'))
        ->toBeLessThan(strpos($text, 'Closes Later'))
        ->and(strpos($text, 'Closes Later'))
        ->toBeLessThan(strpos($text, 'No Closing Date'));
});

// ── payload ────────────────────────────────────────────────────────────

test('each row carries what an expiry sweep needs to triage without a second call', function () {
    $event = strangerEvent(['name' => 'Triage Me', 'showtype' => 'o', 'closingDate' => now()->addDays(3)]);
    $event->shows()->create(['date' => now()->addDay()->format('Y-m-d H:i:s')]);
    $event->shows()->create(['date' => now()->addDays(2)->format('Y-m-d H:i:s')]);

    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class, ['search' => 'Triage Me'])
        ->assertOk()
        ->assertSee(['Triage Me', $event->slug, '"shows":2', 'ongoing/recurring', '"status_label":"published"']);
});

test('a retired limited-type event is labelled so the client knows to convert it', function () {
    strangerEvent(['name' => 'Legacy Limited', 'showtype' => 'l']);

    EiServer::actingAs(catalogUser('m'))->tool(ListAllEvents::class, ['search' => 'Legacy Limited'])
        ->assertOk()
        ->assertSee('retired type');
});

// ── place: saved as a code, a name or both ─────────────────────────────

function placedEvent(string $name, array $location, array $event = []): Event
{
    $event = strangerEvent($event + ['name' => $name, 'attendance_type_id' => 1, 'hasLocation' => true]);
    $event->location()->create($location);

    return $event;
}

test('country matches a listing however its country was saved, code or name', function () {
    placedEvent('Saved As Code', ['city' => 'Shibuya', 'region' => 'Tokyo', 'country' => 'JP', 'country_long' => 'Japan']);
    placedEvent('Saved As Code Only', ['city' => 'Osaka', 'country' => 'JP']);
    placedEvent('Saved As Name Only', ['city' => 'Kyoto', 'country' => 'Japan']);
    placedEvent('Somewhere Else', ['city' => 'Seoul', 'country' => 'KR', 'country_long' => 'South Korea']);

    foreach (['Japan', 'JP', 'japan'] as $term) {
        EiServer::actingAs(catalogUser())->tool(ListAllEvents::class, ['country' => $term])
            ->assertOk()
            ->assertSee(['Saved As Code', 'Saved As Code Only', 'Saved As Name Only'])
            ->assertDontSee('Somewhere Else');
    }
});

test('region matches a state or province by name or code, and ignores accents', function () {
    placedEvent('LA Show', ['city' => 'Los Angeles', 'region' => 'CA', 'region_long' => 'California', 'country' => 'US']);
    placedEvent('SF Show', ['city' => 'San Francisco', 'region' => 'CA', 'country' => 'US']);
    placedEvent('Vancouver Show', ['city' => 'Vancouver', 'region' => 'BC', 'region_long' => 'British Columbia', 'country' => 'CA', 'country_long' => 'Canada']);
    placedEvent('Victoria Show', ['city' => 'Victoria', 'region' => 'British Columbia', 'country' => 'Canada']);
    placedEvent('Montreal Show', ['city' => 'Montréal', 'region' => 'Québec', 'country' => 'CA']);

    EiServer::actingAs(catalogUser())->tool(ListAllEvents::class, ['region' => 'California'])
        ->assertSee(['LA Show', 'SF Show'])->assertDontSee(['Vancouver Show', 'Montreal Show']);
    EiServer::actingAs(catalogUser())->tool(ListAllEvents::class, ['region' => 'BC'])
        ->assertSee(['Vancouver Show', 'Victoria Show'])->assertDontSee('LA Show');
    EiServer::actingAs(catalogUser())->tool(ListAllEvents::class, ['region' => 'Quebec'])
        ->assertSee('Montreal Show')->assertDontSee('Vancouver Show');
});

test('a region name keeps to its own country when two places share a code', function () {
    placedEvent('Seattle Show', ['city' => 'Seattle', 'region' => 'WA', 'region_long' => 'Washington', 'country' => 'US', 'country_long' => 'United States']);
    placedEvent('Perth Show', ['city' => 'Perth', 'region' => 'WA', 'region_long' => 'Western Australia', 'country' => 'AU', 'country_long' => 'Australia']);

    EiServer::actingAs(catalogUser())->tool(ListAllEvents::class, ['region' => 'Washington'])
        ->assertSee('Seattle Show')->assertDontSee('Perth Show');
    EiServer::actingAs(catalogUser())->tool(ListAllEvents::class, ['region' => 'WA', 'country' => 'Australia'])
        ->assertSee('Perth Show')->assertDontSee('Seattle Show');
});

test('a place that matches nothing returns nothing, not everything', function () {
    placedEvent('Real Place', ['city' => 'Paris', 'country' => 'FR', 'country_long' => 'France']);

    EiServer::actingAs(catalogUser())->tool(ListAllEvents::class, ['country' => 'Atlantis'])
        ->assertOk()->assertSee('"total_matching":0', false)->assertDontSee('Real Place');
});

test('each row says where it is, so a regional sweep needs no follow-up call', function () {
    placedEvent('Tokyo Show', ['city' => 'Shibuya', 'region' => 'Tokyo', 'country' => 'JP', 'country_long' => 'Japan', 'street' => '1-2-3 Secret St']);

    EiServer::actingAs(catalogUser())->tool(ListAllEvents::class, ['city' => 'shibu'])
        ->assertSee(['"city":"Shibuya"', '"region":"Tokyo"', '"country":"Japan"'], false)
        ->assertDontSee('Secret St');
});

test('an online listing never matches a place, even with an old location row left over', function () {
    placedEvent('Moved Online', ['city' => 'Kyoto', 'country' => 'JP', 'country_long' => 'Japan'], ['attendance_type_id' => 2, 'hasLocation' => false]);
    placedEvent('Still In Kyoto', ['city' => 'Kyoto', 'country' => 'JP', 'country_long' => 'Japan']);

    EiServer::actingAs(catalogUser())->tool(ListAllEvents::class, ['country' => 'Japan'])
        ->assertSee('Still In Kyoto')->assertDontSee('Moved Online');
    EiServer::actingAs(catalogUser())->tool(ListAllEvents::class, ['search' => 'Moved Online'])
        ->assertSee('"city":null', false);
});

test('a region row with no country saved still matches', function () {
    placedEvent('Seattle Show', ['city' => 'Seattle', 'region' => 'WA', 'region_long' => 'Washington', 'country' => 'US']);
    placedEvent('Tacoma Show', ['city' => 'Tacoma', 'region' => 'Washington']);

    EiServer::actingAs(catalogUser())->tool(ListAllEvents::class, ['region' => 'Washington'])
        ->assertSee(['Seattle Show', 'Tacoma Show']);
});

test('a region paired only on a row with no country does not let in the same code elsewhere', function () {
    placedEvent('Tacoma Show', ['city' => 'Tacoma', 'region' => 'WA', 'region_long' => 'Washington']);
    placedEvent('Perth Show', ['city' => 'Perth', 'region' => 'WA', 'region_long' => 'Western Australia', 'country' => 'AU', 'country_long' => 'Australia']);

    EiServer::actingAs(catalogUser())->tool(ListAllEvents::class, ['region' => 'Washington'])
        ->assertSee('Tacoma Show')->assertDontSee('Perth Show');
    EiServer::actingAs(catalogUser())->tool(ListAllEvents::class, ['region' => 'Western Australia'])
        ->assertSee('Perth Show')->assertDontSee('Tacoma Show');
});
