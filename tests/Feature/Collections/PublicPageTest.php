<?php

use App\Models\CollectionEdition;
use App\Models\Event;
use App\Models\EventCollection;
use App\Models\Organizer;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

// A festival's public page at /festival/{slug}: the top box, this edition's
// shows with their taglines, past editions folded up. Public only once a
// show in it is published.

/** A festival with an edition that leads its page. */
function festivalWithEdition(string $editionName = '2027', array $attributes = []): array
{
    $festival = EventCollection::factory()->create(array_merge(['name' => 'Kick and Push Festival', 'slug' => 'kick-and-push'], $attributes));
    $edition = $festival->editions()->create(['name' => $editionName, 'starts_on' => '2027-08-06', 'ends_on' => '2027-08-15']);
    $festival->update(['current_edition_id' => $edition->id]);

    return [$festival->fresh(), $edition];
}

function showIn(CollectionEdition $edition, string $name, array $overrides = [], int $position = 1): Event
{
    $event = publishedListing($name, 'Kingston', array_merge(['tag_line' => "Tagline of {$name}", 'description' => "Long description of {$name} that must stay off the festival page."], $overrides));
    $edition->events()->attach($event->id, ['position' => $position]);

    return $event;
}

beforeEach(function () {
    Storage::fake('digitalocean');
});

test('the page carries the name, the core info, this edition\'s dates and each show\'s tagline, never its description', function () {
    [$festival, $edition] = festivalWithEdition('2027', ['intro' => '<p>Ten days of <strong>site-specific</strong> theatre in Kingston.</p>']);
    showIn($edition, 'Night Walk');
    showIn($edition, 'River Play', [], 2);

    $this->get('/festival/kick-and-push')->assertOk()
        ->assertViewIs('collections.show')
        ->assertSee('Kick and Push Festival')
        ->assertSee('<strong>site-specific</strong>', false)
        ->assertSee('Aug 6 to Aug 15, 2027')
        ->assertSee('Night Walk')
        ->assertSee('Tagline of Night Walk')
        ->assertSee('Tagline of River Play')
        ->assertDontSee('Long description of')
        ->assertSee('data-show-count>2<', false)
        ->assertSee('<link rel="canonical" href="'.url('/festival/kick-and-push').'"', false)
        ->assertSee('"@type": "Festival"', false);
});

/** The page's event block for Google, or null when it has none. */
function festivalSchema($test): ?array
{
    $html = $test->get('/festival/kick-and-push')->assertOk()->getContent();

    return preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $found)
        ? json_decode($found[1], true, 512, JSON_THROW_ON_ERROR)
        : null;
}

test('Google is told where the festival is: its shows\' city once, or every city when there are several', function () {
    [, $edition] = festivalWithEdition();
    $newYork = ['region' => 'NY', 'country' => 'US'];
    showIn($edition, 'Night Walk')->location->update($newYork);
    showIn($edition, 'River Play', [], 2)->location->update($newYork);

    expect(festivalSchema($this))
        ->toMatchArray(['@type' => 'Festival', 'startDate' => '2027-08-06', 'location' => ['@type' => 'Place', 'name' => 'Kingston, NY', 'address' => 'Kingston, NY']]);

    showIn($edition, 'Far Show', [], 3)->location->update(['city' => 'Albany'] + $newYork);

    expect(festivalSchema($this)['location'])->toBe([
        ['@type' => 'Place', 'name' => 'Kingston, NY', 'address' => 'Kingston, NY'],
        ['@type' => 'Place', 'name' => 'Albany, NY', 'address' => 'Albany, NY'],
    ]);
});

test('an online show gives a festival no place: only its in-person shows do', function () {
    [, $edition] = festivalWithEdition();
    showIn($edition, 'Stream', ['hasLocation' => false]);
    expect(festivalSchema($this))->toBeNull();

    // In person, but nobody said where: still no place, and not an online festival.
    $walk = showIn($edition, 'Night Walk', [], 2);
    $walk->location->update(['city' => null, 'region' => null, 'country' => null, 'country_long' => null]);
    expect(festivalSchema($this))->toBeNull();

    $walk->location->update(['city' => 'Kingston', 'region' => 'NY', 'country' => 'US']);
    expect(festivalSchema($this)['location'])->toBe(['@type' => 'Place', 'name' => 'Kingston, NY', 'address' => 'Kingston, NY']);
});

test('with no place or no start date to give, the page has no event block for Google to refuse', function () {
    [$festival, $edition] = festivalWithEdition();
    // Next year is announced and leads, with no show in it yet; last year's keeps the page public.
    $next = $festival->editions()->create(['name' => '2028', 'starts_on' => '2028-08-04', 'ends_on' => '2028-08-13']);
    showIn($edition, 'Night Walk');
    $festival->update(['current_edition_id' => $next->id]);
    expect(festivalSchema($this))->toBeNull();

    $festival->update(['current_edition_id' => $edition->id]);
    expect(festivalSchema($this))->not->toBeNull();
    $edition->update(['starts_on' => null, 'ends_on' => null]);
    expect(festivalSchema($this))->toBeNull();
});

test('a show tile carries the picture, the name and the tagline only: no place, dates or presenter', function () {
    [$festival, $edition] = festivalWithEdition();
    $show = showIn($edition, 'Night Walk', ['largeImagePath' => 'event-images/night-walk.webp']);

    $html = $this->get('/festival/kick-and-push')->assertOk()->getContent();
    // The body only: the head's JSON-LD still names the place and dates for search engines.
    $body = Str::after($html, '<body');
    preg_match_all('/<a href="[^"]*"[^>]*data-festival-show>.*?<\/a>/s', $body, $tiles);

    expect($tiles[0])->toHaveCount(1);
    $tile = $tiles[0][0];
    expect($tile)->toContain('Night Walk')
        ->and($tile)->toContain('Tagline of Night Walk')
        ->and($tile)->toContain('event-images/night-walk.webp')
        ->and($tile)->not->toContain('Kingston')
        ->and($tile)->not->toContain('Presented by')
        ->and($tile)->not->toContain($show->organizer->name)
        ->and($tile)->not->toContain('Dec');
});

test('the core info\'s plain text is the page\'s description, its characters as written, in the meta tag and the JSON-LD alike', function () {
    [$festival, $edition] = festivalWithEdition('2027', ['intro' => '<p>Arts &amp; Theatre, &quot;Night&quot; <strong>&#039;27</strong></p>']);
    showIn($edition, 'A Show');

    $html = $this->get('/festival/kick-and-push')->assertOk()->getContent();

    // Blade escapes the meta tag once; @json hex-escapes the JSON-LD once. Neither sees an &amp; to escape again.
    expect($html)->toContain('<meta name="description" content="Arts &amp; Theatre, &quot;Night&quot; &#039;27" />')
        ->and($html)->toContain('"description": "Arts \u0026 Theatre, \u0022Night\u0022 \u002727"')
        ->and($html)->not->toContain('&amp;amp;')
        ->and($html)->not->toContain('\u0026amp;');
});

test('without a picture of its own, the page leads with the current edition\'s first picture, not a newer past edition\'s', function () {
    [$festival, $current] = festivalWithEdition('2026', ['largeImagePath' => null]);
    $current->update(['starts_on' => '2026-08-01', 'ends_on' => '2026-08-10']);
    $newer = $festival->editions()->create(['name' => '2027', 'starts_on' => '2027-08-06', 'ends_on' => '2027-08-15']);
    showIn($newer, 'Preview Show', ['largeImagePath' => 'event-images/newer-preview.webp']);
    showIn($current, 'No Picture Show', ['largeImagePath' => null]);
    showIn($current, 'Current Show', ['largeImagePath' => 'event-images/current-show.webp'], 2);

    // The keeper leads with 2026 (festivalWithEdition made it current); 2027 lists first by date.
    $html = $this->get('/festival/kick-and-push')->assertOk()->getContent();

    expect($html)->toContain('<meta property="og:image" content="'.config('app.image_url').'event-images/current-show.webp" />')
        ->and($html)->not->toContain('og:image" content="'.config('app.image_url').'event-images/newer-preview.webp');
});

test('shows keep the order their keeper gave them', function () {
    [$festival, $edition] = festivalWithEdition();
    showIn($edition, 'Second Show', [], 2);
    showIn($edition, 'First Show', [], 1);

    $html = $this->get('/festival/kick-and-push')->assertOk()->getContent();

    expect(strpos($html, 'First Show'))->toBeLessThan(strpos($html, 'Second Show'));
});

test('only published shows appear; a draft, an embargoed and a deleted one are not announced', function () {
    [$festival, $edition] = festivalWithEdition();
    showIn($edition, 'Live Show');
    $draft = Event::factory()->create(['name' => 'Draft Show', 'status' => 'd']);
    $embargoed = Event::factory()->create(['name' => 'Embargoed Show', 'status' => 'e']);
    $deleted = showIn($edition, 'Deleted Show', [], 3);
    $deleted->delete();
    $edition->events()->attach([$draft->id => ['position' => 4], $embargoed->id => ['position' => 5]]);

    $this->get('/festival/kick-and-push')->assertOk()
        ->assertSee('Live Show')
        ->assertDontSee('Draft Show')
        ->assertDontSee('Embargoed Show')
        ->assertDontSee('Deleted Show')
        ->assertSee('data-show-count>1<', false);
});

test('past editions fold up below this one, newest first, and the current one is not among them', function () {
    [$festival, $current] = festivalWithEdition('2027');
    $y2025 = $festival->editions()->create(['name' => '2025', 'starts_on' => '2025-08-01', 'ends_on' => '2025-08-10']);
    $y2026 = $festival->editions()->create(['name' => '2026', 'starts_on' => '2026-08-01', 'ends_on' => '2026-08-10']);
    showIn($current, 'Show Now');
    showIn($y2025, 'Show Then', [], 1);
    showIn($y2026, 'Show Last Year', [], 1);

    $response = $this->get('/festival/kick-and-push')->assertOk();
    $html = $response->getContent();

    $response->assertSee('data-past-editions', false)->assertSee('Past</h2>', false)->assertSee('Show Then')->assertSee('Show Last Year');

    // The current edition first, then past ones as closed <details>, 2026 before 2025.
    expect(substr_count($html, '<details class="group'))->toBe(2)
        ->and(strpos($html, 'data-current-edition'))->toBeLessThan(strpos($html, 'data-past-editions'))
        ->and(strpos($html, 'Show Now'))->toBeLessThan(strpos($html, 'Show Last Year'))
        ->and(strpos($html, 'Show Last Year'))->toBeLessThan(strpos($html, 'Show Then'))
        ->and($html)->not->toContain('<details open');
    preg_match_all('/<details[^>]*>\s*<summary.*?<span class="block text-\[1\.8rem\][^>]*>([^<]+)</s', $html, $names);
    expect($names[1])->toBe(['2026', '2025']);
});

test('a past edition with nothing published is left out', function () {
    [$festival, $current] = festivalWithEdition('2027');
    $empty = $festival->editions()->create(['name' => '2019']);
    $empty->events()->attach(Event::factory()->create(['name' => 'Old Draft', 'status' => 'd'])->id, ['position' => 1]);
    showIn($current, 'Show Now');

    $this->get('/festival/kick-and-push')->assertOk()->assertDontSee('data-past-editions', false)->assertDontSee('2019');
});

test('a festival with no published show is not public, but its keeper and staff can preview it', function () {
    $team = Organizer::factory()->create(['status' => 'p']);
    [$festival, $edition] = festivalWithEdition('2027', ['editor_organizer_id' => $team->id]);
    $edition->events()->attach(Event::factory()->create(['name' => 'Coming Show', 'status' => 'd'])->id, ['position' => 1]);
    $keeper = User::factory()->create(['type' => 'u']);
    $team->users()->attach($keeper->id, ['role' => 'member']);

    $this->get('/festival/kick-and-push')->assertNotFound();
    $this->actingAs(User::factory()->create(['type' => 'u']))->get('/festival/kick-and-push')->assertNotFound();

    $this->actingAs($keeper)->get('/festival/kick-and-push')->assertOk()->assertSee('Preview')->assertSee('noindex', false)->assertDontSee('Coming Show');
    $this->actingAs(User::factory()->create(['type' => 'a']))->get('/festival/kick-and-push')->assertOk()->assertSee('Preview');

    // Nothing to fold up either, and the empty festival is not in the sitemap.
    expect($this->get('/sitemap.xml')->getContent())->not->toContain('/festival/kick-and-push');
});

test('the organizer a festival belongs to is under its picture, linked to its page', function () {
    $team = Organizer::factory()->create(['status' => 'p', 'name' => 'Kick Company', 'thumbImagePath' => 'organizer-images/kick/kick.webp']);
    [, $edition] = festivalWithEdition('2027', ['editor_organizer_id' => $team->id]);
    showIn($edition, 'Show Now');

    $this->get('/festival/kick-and-push')->assertOk()
        ->assertSee('Presented by')
        ->assertSee('alt="Logo of Kick Company"', false)
        ->assertSee('organizer-images/kick/kick.webp', false)
        ->assertSee('href="'.$team->publicPath().'"', false);
});

test('the keeper sees Edit buttons on the page; visitors do not', function () {
    $team = Organizer::factory()->create(['status' => 'p']);
    [$festival, $edition] = festivalWithEdition('2027', ['editor_organizer_id' => $team->id]);
    showIn($edition, 'A Show');
    $keeper = User::factory()->create(['type' => 'u']);
    $team->users()->attach($keeper->id, ['role' => 'member']);

    $this->get('/festival/kick-and-push')->assertOk()->assertDontSee('/hosting/festival/kick-and-push/edit');
    $this->actingAs($keeper)->get('/festival/kick-and-push')->assertOk()->assertSee('/hosting/festival/kick-and-push/edit')->assertSee('Edit this festival');
});

test('a public festival is in the sitemap', function () {
    [$festival, $edition] = festivalWithEdition();
    showIn($edition, 'A Show');

    expect($this->get('/sitemap.xml')->assertOk()->getContent())->toContain(url('/festival/kick-and-push'));
});

test('an unknown address is a 404, and a renamed one redirects', function () {
    [$festival, $edition] = festivalWithEdition();
    showIn($edition, 'A Show');

    $this->get('/festival/nobody-here')->assertNotFound();

    $festival->update(['slug' => 'kick-push']);

    $this->get('/festival/kick-and-push')->assertRedirect('/festival/kick-push');
    $this->get('/festival/kick-push')->assertOk();
});

test('user text cannot run as Vue on the page', function () {
    [$festival, $edition] = festivalWithEdition('2027', ['name' => '{{ constructor.constructor("alert(1)")() }}', 'intro' => '<p>{{ 1 + 1 }}</p>']);
    showIn($edition, 'A Show', ['tag_line' => '{{ 7 * 7 }} people']);

    $html = $this->get('/festival/kick-and-push')->assertOk()->getContent();
    $body = preg_replace('#<script\b.*?</script>#s', '', Str::after($html, '<body id="app">'));

    expect($body)->not->toContain('{{');
});

// ----- the show run page's second Edit button -----

test('the run page shows a second Edit button under the picture to whoever keeps it, and keeps the first', function () {
    $maker = Organizer::factory()->create(['status' => 'p']);
    $project = Project::factory()->create(['organizer_id' => $maker->id, 'name' => 'Ha Ha Ha', 'slug' => 'ha-ha-ha']);
    publishedListing('Ha Ha Ha', 'Chicago')->update(['project_id' => $project->id, 'instance_slug' => 'chicago-2026']);
    $keeper = User::factory()->create(['type' => 'u']);
    $maker->users()->attach($keeper->id, ['role' => 'member']);

    // A visitor first: actingAs() below sticks for the rest of the test.
    $this->get('/events/ha-ha-ha')->assertOk()->assertDontSee('data-edit-show-run', false)->assertDontSee('/hosting/show-runs/ha-ha-ha/edit');

    $html = $this->actingAs($keeper)->get('/events/ha-ha-ha')->assertOk()->getContent();

    expect(substr_count($html, 'href="'.url('/hosting/show-runs/ha-ha-ha/edit').'"'))->toBe(2)
        ->and($html)->toContain('data-edit-show-run')
        ->and($html)->toContain('aria-label="Edit this show run"')
        ->and($html)->toContain('Edit this show run');
});

test("a visit to What's New or an open festival is a page view; a preview is not", function () {
    config(['analytics.enabled' => true, 'analytics.capture.page_views' => true]);
    [$festival, $edition] = festivalWithEdition();
    $keeper = User::factory()->create(['type' => 'u']);
    $festival->editor->users()->attach($keeper->id, ['role' => 'member']);
    $viewed = fn (string $path) => $this->withoutVite()->get($path)->assertOk()->baseRequest->attributes->get(\App\Http\Middleware\RecordPageView::VIEW_ID);

    $this->actingAs($keeper);
    expect($viewed($festival->publicPath()))->toBeNull();

    showIn($edition, 'Night Walk');
    expect($viewed($festival->publicPath()))->not->toBeNull()
        ->and($viewed('/whatsnew'))->not->toBeNull();
});
