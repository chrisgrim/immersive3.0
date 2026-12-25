<?php

use App\Models\CollectionEdition;
use App\Models\EventCollection;
use App\Models\Organizer;
use App\Models\SlugRedirect;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

// Collections: Everything Immersive's own lists at /series/{slug}, on the
// festival tables, editor and page. Admins only, start to finish (Chris,
// 2026-12-23): no moderator, curator, team or user can add, open or change one.

/** A collection with these lists, each holding published listings of these names. */
function collectionWith(array $lists, array $attributes = []): EventCollection
{
    $collection = EventCollection::factory()->collection()->create(array_merge(['name' => 'TERPECA 2026', 'slug' => 'terpeca-2026'], $attributes));
    $position = 0;

    foreach ($lists as $name => $shows) {
        $list = $collection->editions()->create(['name' => $name, 'position' => ++$position]);
        foreach ($shows as $index => $show) {
            $list->events()->attach(is_string($show) ? publishedListing($show, 'Rome')->id : $show->id, ['position' => $index + 1]);
        }
    }

    return $collection;
}

beforeEach(function () {
    Storage::fake('digitalocean');
    $this->admin = User::factory()->create(['type' => 'a']);
    $this->base = '/hosting/series/terpeca-2026';
});

// ----- who may -----

test('nobody but an admin can list, add, open or change a collection', function () {
    $collection = collectionWith(['Winners' => ['The Dome']]);
    $list = $collection->editions()->sole();
    $event = publishedListing('Another Room', 'Rome');

    // An invited team, whose organizer someone wrote onto the row anyway.
    $team = Organizer::factory()->create(['status' => 'p']);
    $team->forceFill(['can_create_festivals' => true])->saveQuietly();
    $member = User::factory()->create(['type' => 'u']);
    $team->users()->attach($member->id, ['role' => 'admin']);
    DB::table('collections')->where('id', $collection->id)->update(['editor_organizer_id' => $team->id]);

    $calls = [
        ['get', '/hosting/collections', []],
        ['get', '/hosting/collections/new', []],
        ['postJson', '/hosting/collections', ['name' => 'Mine']],
        ['get', "{$this->base}/edit", []],
        ['postJson', $this->base, ['name' => 'Mine']],
        ['postJson', "{$this->base}/settings", ['slug' => 'mine']],
        ['deleteJson', $this->base, []],
        ['postJson', "{$this->base}/submit", []],
        ['postJson', "{$this->base}/photos", []],
        ['get', "{$this->base}/events?keywords=dome", []],
        ['postJson', "{$this->base}/order", ['list_ids' => [$list->id]]],
        ['postJson', "{$this->base}/editions", ['name' => 'Mine']],
        ['postJson', "{$this->base}/editions/{$list->id}", ['name' => 'Mine']],
        ['deleteJson', "{$this->base}/editions/{$list->id}", []],
        ['postJson', "{$this->base}/editions/{$list->id}/current", []],
        ['postJson', "{$this->base}/editions/{$list->id}/events", ['event_id' => $event->id]],
        ['postJson', "{$this->base}/editions/{$list->id}/order", ['event_ids' => []]],
        ['deleteJson', "{$this->base}/editions/{$list->id}/events/{$event->id}", []],
        // The festival door to the same record.
        ['get', '/hosting/festival/terpeca-2026/edit', []],
        ['postJson', '/hosting/festival/terpeca-2026', ['name' => 'Mine']],
        // The moderators' approval screens.
        ['postJson', '/api/admin/approve/collections/terpeca-2026/reject', ['reason' => 'No']],
        ['postJson', '/api/admin/approve/collections/terpeca-2026/approve', []],
        ['getJson', '/api/admin/collections/terpeca-2026', []],
    ];

    foreach ([staffModerator(), User::factory()->create(['type' => 'c']), $member, User::factory()->create(['type' => 'u'])] as $user) {
        foreach ($calls as [$method, $path, $data]) {
            $response = $method === 'get' ? $this->actingAs($user)->get($path) : ($method === 'getJson' ? $this->actingAs($user)->getJson($path) : $this->actingAs($user)->{$method}($path, $data));
            expect($response->status())->toBeIn([302, 403, 404], "{$user->type} {$method} {$path}")
                ->and($response->getContent())->not->toContain('The Dome');
        }

        expect($user->fresh()->can('create', [EventCollection::class, 'collection']))->toBeFalse()
            ->and($user->fresh()->can('edit', $collection->fresh()))->toBeFalse();
    }

    expect(EventCollection::count())->toBe(1)
        ->and($collection->fresh()->only(['name', 'slug', 'status']))->toBe(['name' => 'TERPECA 2026', 'slug' => 'terpeca-2026', 'status' => 'p'])
        ->and($list->fresh()->name)->toBe('Winners')
        ->and($list->events()->count())->toBe(1);
});

test('only admins see Collections in the menu, and a page of one shows nobody else an edit button', function () {
    collectionWith(['Winners' => ['The Dome']]);

    $this->actingAs(staffModerator())->get('/menu')->assertOk()->assertDontSee('/hosting/collections', false);
    $this->get('/series/terpeca-2026')->assertOk()->assertDontSee('Edit this collection');

    $this->actingAs($this->admin)->get('/menu')->assertOk()->assertSee('href="/hosting/collections"', false);
    $this->get('/series/terpeca-2026')->assertOk()->assertSee('Edit this collection')->assertSee('href="/hosting/series/terpeca-2026/edit"', false);
});

// ----- making one -----

test('an admin adds a collection with just a name: live at /series, no organizer, no approval', function () {
    $this->actingAs($this->admin)->get('/hosting/collections/new')->assertOk()->assertViewIs('collections.create');

    $this->postJson('/hosting/collections', ['name' => ' TERPECA 2026 '])->assertCreated()
        ->assertJsonPath('collection.slug', 'terpeca-2026')
        ->assertJsonPath('collection.open_url', '/hosting/series/terpeca-2026/edit')
        ->assertJsonPath('collection.show_url', '/series/terpeca-2026');

    $collection = EventCollection::sole();
    expect($collection->only(['kind', 'status', 'editor_organizer_id']))->toBe(['kind' => 'collection', 'status' => 'p', 'editor_organizer_id' => null]);

    // An organizer can be given neither here nor on the settings.
    $organizer = Organizer::factory()->create(['status' => 'p']);
    $this->postJson('/hosting/collections', ['name' => 'Kept', 'organizer_id' => $organizer->id])->assertStatus(422);
    $this->postJson($this->base.'/settings', ['editor_organizer_id' => $organizer->id])->assertStatus(422);
    expect($collection->fresh()->editor_organizer_id)->toBeNull();
});

test('festivals and collections each list on their own page', function () {
    collectionWith(['Winners' => ['The Dome']]);
    EventCollection::factory()->create(['name' => 'Fringe', 'slug' => 'fringe']);
    $slugs = fn (string $path) => collect($this->actingAs($this->admin)->get($path)->assertOk()->viewData('festivals')->items())->pluck('slug')->all();

    expect($slugs('/hosting/collections'))->toBe(['terpeca-2026'])->and($slugs('/hosting/festivals'))->toBe(['fringe']);
});

// ----- the public page -----

test('every list shows open in its order, with a link of its own, and a show in two lists counts once', function () {
    $both = publishedListing('In Both', 'Rome');
    collectionWith(['Winners' => ['First Room', 'Second Room', $both], 'Finalists' => [$both, 'Third Room'], 'Empty' => []]);

    $html = $this->get('/series/terpeca-2026')->assertOk()
        ->assertSee('id="winners"', false)->assertSee('href="#finalists"', false)
        ->assertSee('data-show-count>4<', false)
        ->assertSee('"@type": "ItemList"', false)->assertDontSee('"@type": "Festival"', false)
        ->assertDontSee('data-past-editions', false)->assertDontSee('Presented by')->assertDontSee('id="empty"', false)
        ->assertSee('<link rel="canonical" href="'.url('/series/terpeca-2026').'"', false)
        ->getContent();

    $body = Str::after($html, '<body');
    $order = array_map(fn ($text) => strpos($body, $text), ['id="winners"', '>First Room<', '>Second Room<', 'id="finalists"', '>Third Room<']);
    expect($order)->not->toContain(false)->and($order)->toBe(collect($order)->sort()->values()->all());

    preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $html, $ld);
    expect(json_decode($ld[1], true))->toMatchArray(['numberOfItems' => 4])->and(json_decode($ld[1], true)['itemListElement'])->toHaveCount(4);
});

test('a collection opens to visitors once a published show is in it, and each kind answers at its own address only', function () {
    $draft = publishedListing('Not Yet', 'Rome', ['status' => 'r']);
    $collection = collectionWith(['Winners' => [$draft]]);

    $this->get('/series/terpeca-2026')->assertNotFound();
    $this->actingAs(staffModerator())->get('/series/terpeca-2026')->assertNotFound();
    $this->actingAs($this->admin)->get('/series/terpeca-2026')->assertOk()->assertSee('noindex')->assertDontSee('Not Yet');

    $collection->editions()->sole()->events()->attach(publishedListing('The Dome', 'Rome')->id, ['position' => 2]);
    auth()->logout();
    $this->get('/series/terpeca-2026')->assertOk()->assertDontSee('Not Yet');
    $this->get('/festival/terpeca-2026')->assertNotFound();
    $this->get('/sitemap.xml')->assertOk()->assertSee(url('/series/terpeca-2026'))->assertDontSee(url('/festival/terpeca-2026'));
});

test('a changed address redirects, under /series', function () {
    collectionWith(['Winners' => ['The Dome']]);
    $this->actingAs($this->admin)->postJson($this->base.'/settings', ['slug' => 'terpeca'])->assertOk()->assertJsonPath('edit_base', '/hosting/series/terpeca');

    $this->get('/series/terpeca-2026')->assertRedirect('/series/terpeca');
    expect(SlugRedirect::sole()->path)->toBe('series/terpeca-2026');
    $this->deleteJson('/hosting/series/terpeca')->assertOk()->assertJsonPath('redirect', '/hosting/collections');
    $this->get('/series/terpeca')->assertNotFound();
});

// ----- lists -----

test('a new list goes last, carries no dates, and none ever leads', function () {
    collectionWith([]);
    $this->actingAs($this->admin)->postJson($this->base.'/editions', ['name' => 'Winners'])->assertOk();
    $response = $this->postJson($this->base.'/editions', ['name' => 'Finalists', 'starts_on' => '2026-01-01'])->assertOk();

    expect(collect($response->json('editions'))->pluck('name')->all())->toBe(['Winners', 'Finalists'])
        ->and($response->json('current_edition_id'))->toBeNull()
        ->and(CollectionEdition::where('name', 'Finalists')->sole()->starts_on)->toBeNull();

    $this->postJson($this->base.'/editions/'.CollectionEdition::first()->id.'/current')->assertNotFound();
});

test('lists change places, and an order that is not every list once is refused', function () {
    $collection = collectionWith(['Winners' => [], 'Finalists' => [], 'Honourable' => []]);
    [$a, $b, $c] = $collection->editions()->pluck('id')->all();

    $response = $this->actingAs($this->admin)->postJson($this->base.'/order', ['list_ids' => [$b, $a, $c]])->assertOk();
    expect(collect($response->json('editions'))->pluck('id')->all())->toBe([$b, $a, $c]);

    $other = EventCollection::factory()->create()->editions()->create(['name' => '2027']);
    foreach ([[$a, $b], [$a, $b, $other->id], [$a, $a, $b]] as $bad) {
        $this->postJson($this->base.'/order', ['list_ids' => $bad])->assertStatus(422);
    }
    expect($collection->editions()->pluck('id')->all())->toBe([$b, $a, $c]);

    // A festival's editions go by date.
    $festival = EventCollection::factory()->create(['slug' => 'fringe']);
    $this->postJson('/hosting/festival/fringe/order', ['list_ids' => []])->assertNotFound();
});

test('a visit to an open collection is a page view, a preview is not', function () {
    config(['analytics.enabled' => true, 'analytics.capture.page_views' => true]);
    $collection = collectionWith(['Winners' => []]);
    $viewed = fn () => $this->withoutVite()->get('/series/terpeca-2026')->assertOk()->baseRequest->attributes->get(\App\Http\Middleware\RecordPageView::VIEW_ID);

    $this->actingAs($this->admin);
    expect($viewed())->toBeNull();
    $collection->editions()->sole()->events()->attach(publishedListing('The Dome', 'Rome')->id, ['position' => 1]);
    expect($viewed())->not->toBeNull();
});

test('two batches for one new list fill one list, and a show gone meanwhile is reported, not fatal', function () {
    $collection = collectionWith([]);
    [$one, $two] = [publishedListing('One', 'Rome'), publishedListing('Two', 'Rome')];
    $write = App\Support\Collections\CollectionWriter::class;

    $list = $write::addPart($collection, ['name' => 'Winners'], $this->admin, reuse: true);
    expect($write::addPart($collection, ['name' => 'winners'], $this->admin, reuse: true)->id)->toBe($list->id);

    $write::setShows($collection, $list, fn () => [$one->id, $two->id], $this->admin);
    $two->delete();
    $result = $write::setShows($collection, $list, fn () => [$two->id, $one->id], $this->admin);

    expect($result['gone'])->toBe([$two->id])->and($result['removed'])->toBe([])
        ->and($list->events()->pluck('events.id')->all())->toBe([$one->id])
        ->and(DB::table('collection_edition_event')->where('event_id', $two->id)->exists())->toBeTrue();
});

test('a list named like something already on the page, or like another list, still gets a link of its own', function () {
    collectionWith(['Shows' => ['One'], 'Shows 2' => ['Two'], 'shows!' => ['Three']]);

    $html = $this->get('/series/terpeca-2026')->assertOk()->getContent();
    preg_match_all('/<section id="([^"]+)"/', $html, $ids);
    preg_match_all('/<a href="#([^"]+)"/', $html, $links);

    expect($ids[1])->toBe(['shows-2', 'shows-2-2', 'shows-3'])->and(array_values(array_intersect($links[1], $ids[1])))->toBe($ids[1]);
});

test('a list named in another script keeps the same link on every load', function () {
    $list = collectionWith(['Winners' => ['One'], '你好世界' => ['Two']])->editions()->where('name', '你好世界')->sole();

    foreach ([1, 2] as $load) {
        $this->get('/series/terpeca-2026')->assertOk()->assertSee('<section id="list-'.$list->id.'"', false)->assertSee('href="#list-'.$list->id.'"', false);
    }
});
