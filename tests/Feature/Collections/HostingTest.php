<?php

use App\Models\CollectionEdition;
use App\Models\Event;
use App\Models\EventCollection;
use App\Models\Organizer;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

// The team of the organizer that keeps a festival page edits it at
// /hosting/festival/{slug}: words, photo, editions and the shows in each.

function festivalMember(Organizer $organizer): User
{
    $user = User::factory()->create(['type' => 'u']);
    $organizer->users()->attach($user->id, ['role' => 'member']);

    return $user;
}

beforeEach(function () {
    Storage::fake('digitalocean');
    $this->team = Organizer::factory()->create(['status' => 'p', 'name' => 'Kick and Push']);
    $this->festival = EventCollection::factory()->create(['name' => 'Kick and Push Festival', 'slug' => 'kick-and-push', 'editor_organizer_id' => $this->team->id]);
    $this->keeper = festivalMember($this->team);
    $this->stranger = festivalMember(Organizer::factory()->create(['status' => 'p']));
    $this->base = '/hosting/festival/kick-and-push';
});

// ----- who may -----

test('the keeper and staff open the editor; other organizers and plain users do not', function () {
    // A guest first: actingAs() below sticks for the rest of the test.
    $this->get($this->base.'/edit')->assertRedirect();

    $this->actingAs($this->keeper)->get($this->base.'/edit')->assertOk()->assertViewIs('collections.edit');
    $this->actingAs(staffModerator())->get($this->base.'/edit')->assertOk();
    $this->actingAs(User::factory()->create(['type' => 'a']))->get($this->base.'/edit')->assertOk();

    $this->actingAs($this->stranger)->get($this->base.'/edit')->assertForbidden();
    $this->actingAs($this->stranger)->postJson($this->base, ['name' => 'Mine now'])->assertForbidden();
    $this->actingAs(User::factory()->create(['type' => 'u']))->get($this->base.'/edit')->assertForbidden();

    expect($this->festival->fresh()->name)->toBe('Kick and Push Festival');
});

test('a festival nobody keeps is staff\'s only', function () {
    $this->festival->update(['editor_organizer_id' => null]);

    $this->actingAs($this->keeper)->get($this->base.'/edit')->assertForbidden();
    $this->actingAs(staffModerator())->get($this->base.'/edit')->assertOk();
});

// ----- words and photo -----

test('the keeper writes the name and the core info, which is cleaned like a curated blurb', function () {
    $this->actingAs($this->keeper)->postJson($this->base, [
        'name' => 'Kick & Push Festival',
        'intro' => '<h3>Kingston, every August</h3><p>Ten days of <strong>site-specific</strong> theatre.<script>alert(1)</script></p><p onclick="x()">Tickets at the door.</p>',
    ])->assertOk()->assertJsonPath('name', 'Kick & Push Festival');

    $intro = $this->festival->fresh()->intro;

    expect($intro)->toContain('<h3>Kingston, every August</h3>')
        ->and($intro)->toContain('<strong>site-specific</strong>')
        ->and($intro)->not->toContain('<script')
        ->and($intro)->not->toContain('onclick');
});

test('an empty info box is stored as nothing, and the address never moves on a rename', function () {
    $this->actingAs($this->keeper)->postJson($this->base, ['name' => 'Renamed', 'intro' => '<p></p>'])->assertOk()->assertJsonPath('slug', 'kick-and-push');

    expect($this->festival->fresh()->intro)->toBeNull();
});

test('a new main image lands in the festival\'s own folder', function () {
    $this->actingAs($this->keeper)->post($this->base.'/photos', [
        'images' => [UploadedFile::fake()->image('fest.jpg', 900, 1300)], 'ranks' => [0],
    ], ['Accept' => 'application/json'])->assertOk();

    expect($this->festival->fresh()->largeImagePath)->toStartWith('collection-images/kick-and-push/')
        ->and($this->festival->images()->count())->toBe(1);
});

// ----- editions -----

test('a new edition leads the page and the one before it becomes past', function () {
    $first = $this->actingAs($this->keeper)->postJson($this->base.'/editions', ['name' => '2026', 'starts_on' => '2026-08-01', 'ends_on' => '2026-08-10'])
        ->assertOk()->assertJsonPath('editions.0.name', '2026')->assertJsonPath('editions.0.current', true);

    $this->postJson($this->base.'/editions', ['name' => '2027', 'starts_on' => '2027-08-06', 'ends_on' => '2027-08-15'])
        ->assertOk()
        ->assertJsonPath('editions.0.name', '2027')->assertJsonPath('editions.0.current', true)
        ->assertJsonPath('editions.1.name', '2026')->assertJsonPath('editions.1.current', false)
        ->assertJsonPath('editions.0.dates', 'Aug 6 to Aug 15, 2027');

    expect($this->festival->fresh()->current_edition_id)->toBe(CollectionEdition::where('name', '2027')->sole()->id)
        ->and($first->json('current_edition_id'))->toBe(CollectionEdition::where('name', '2026')->sole()->id);
});

test('a year may hold two editions, and the keeper can lead with an older one', function () {
    $this->actingAs($this->keeper)->postJson($this->base.'/editions', ['name' => '2027 Winter', 'starts_on' => '2027-01-10', 'ends_on' => '2027-01-20'])->assertOk();
    $this->postJson($this->base.'/editions', ['name' => '2027 Summer', 'starts_on' => '2027-07-10', 'ends_on' => '2027-07-20'])->assertOk()->assertJsonPath('editions.0.name', '2027 Summer')->assertJsonPath('editions.0.current', true);

    $winter = CollectionEdition::where('name', '2027 Winter')->sole();

    $this->postJson($this->base."/editions/{$winter->id}/current")->assertOk()->assertJsonPath('current_edition_id', $winter->id);
});

test('editions list by start date, newest first, undated ones last, and a year added for history does not take over', function () {
    $this->actingAs($this->keeper)->postJson($this->base.'/editions', ['name' => '2026', 'starts_on' => '2026-08-01', 'ends_on' => '2026-08-10'])->assertOk();
    // Undated: nothing says it is earlier, so it leads (though it lists last).
    $someday = $this->postJson($this->base.'/editions', ['name' => 'Someday'])->assertOk();
    expect($someday->json('current_edition_id'))->toBe(CollectionEdition::where('name', 'Someday')->sole()->id)
        ->and(collect($someday->json('editions'))->pluck('name')->all())->toBe(['2026', 'Someday']);
    $this->postJson($this->base.'/editions', ['name' => '2027', 'starts_on' => '2027-08-06', 'ends_on' => '2027-08-15'])->assertOk()->assertJsonPath('editions.0.current', true);

    // Back-filling 2024 under a live 2027: listed in its place, 2027 still leads.
    $response = $this->postJson($this->base.'/editions', ['name' => '2024', 'starts_on' => '2024-08-01', 'ends_on' => '2024-08-10'])->assertOk();

    expect(collect($response->json('editions'))->pluck('name')->all())->toBe(['2027', '2026', '2024', 'Someday'])
        ->and(collect($response->json('editions'))->firstWhere('current', true)['name'])->toBe('2027');

    // The page agrees: 2027's shows lead, the others fold up in the same order.
    $y2027 = CollectionEdition::where('name', '2027')->sole();
    $y2024 = CollectionEdition::where('name', '2024')->sole();
    $y2026 = CollectionEdition::where('name', '2026')->sole();
    $y2027->events()->attach(publishedListing('Show 2027', 'Kingston')->id, ['position' => 1]);
    $y2024->events()->attach(publishedListing('Show 2024', 'Kingston')->id, ['position' => 1]);
    $y2026->events()->attach(publishedListing('Show 2026', 'Kingston')->id, ['position' => 1]);

    // The body only: the head's JSON-LD names the shows too.
    $html = Str::after($this->get('/festival/kick-and-push')->assertOk()->getContent(), '<body');
    expect(strpos($html, 'data-current-edition'))->toBeLessThan(strpos($html, 'Show 2027'))
        ->and(strpos($html, 'Show 2027'))->toBeLessThan(strpos($html, 'Show 2026'))
        ->and(strpos($html, 'Show 2026'))->toBeLessThan(strpos($html, 'Show 2024'));

    // Deleting the leading edition hands the lead to the newest by date, not the last one made.
    $this->deleteJson($this->base."/editions/{$y2027->id}")->assertOk()->assertJsonPath('current_edition_id', $y2026->id);
});

test('changing editions or their shows moves the festival\'s own timestamp, so the sitemap notices', function () {
    $stale = fn () => DB::table('collections')->where('id', $this->festival->id)->update(['updated_at' => '2020-01-01 00:00:00']);
    $moved = fn () => expect($this->festival->fresh()->updated_at->year)->toBe((int) now()->year);

    $stale();
    $this->actingAs($this->keeper)->postJson($this->base.'/editions', ['name' => '2027'])->assertOk();
    $moved();
    $edition = CollectionEdition::where('name', '2027')->sole();
    $a = publishedListing('Show A', 'Kingston');
    $b = publishedListing('Show B', 'Kingston');

    $stale();
    $this->postJson($this->base."/editions/{$edition->id}/events", ['event_id' => $a->id])->assertOk();
    $moved();

    $stale();
    $this->postJson($this->base."/editions/{$edition->id}/events", ['event_id' => $b->id])->assertOk();
    $this->postJson($this->base."/editions/{$edition->id}/order", ['event_ids' => [$b->id, $a->id]])->assertOk();
    $moved();

    $stale();
    $this->deleteJson($this->base."/editions/{$edition->id}/events/{$a->id}")->assertOk();
    $moved();

    $stale();
    $this->postJson($this->base."/editions/{$edition->id}", ['name' => '2027 Summer'])->assertOk();
    $moved();
});

test('edition dates must make sense and a name is required', function () {
    $this->actingAs($this->keeper)->postJson($this->base.'/editions', ['name' => '', 'starts_on' => '2027-08-01'])->assertStatus(422)->assertJsonValidationErrors('name');
    $this->postJson($this->base.'/editions', ['name' => '2027', 'starts_on' => '2027-08-10', 'ends_on' => '2027-08-01'])->assertStatus(422)->assertJsonValidationErrors('ends_on');
});

test('the keeper renames an edition and changes its dates', function () {
    $edition = $this->festival->editions()->create(['name' => '2027']);
    $this->festival->update(['current_edition_id' => $edition->id]);

    $this->actingAs($this->keeper)->postJson($this->base."/editions/{$edition->id}", ['name' => '2027 Summer', 'starts_on' => '2027-07-01', 'ends_on' => '2027-07-09'])
        ->assertOk()->assertJsonPath('editions.0.name', '2027 Summer')->assertJsonPath('editions.0.dates', 'Jul 1 to Jul 9, 2027');
});

test('deleting the current edition hands the lead to the newest left', function () {
    $old = $this->festival->editions()->create(['name' => '2026']);
    $new = $this->festival->editions()->create(['name' => '2027']);
    $this->festival->update(['current_edition_id' => $new->id]);
    $new->events()->attach(publishedListing('A Show', 'Kingston')->id, ['position' => 1]);

    $this->actingAs($this->keeper)->deleteJson($this->base."/editions/{$new->id}")->assertOk()->assertJsonPath('current_edition_id', $old->id);

    expect(CollectionEdition::find($new->id))->toBeNull()
        ->and(DB::table('collection_edition_event')->where('collection_edition_id', $new->id)->exists())->toBeFalse()
        ->and(Event::where('name', 'A Show')->exists())->toBeTrue();
});

test('an edition of another festival is not reachable through this one', function () {
    $elsewhere = CollectionEdition::factory()->create();

    $this->actingAs($this->keeper)->postJson($this->base."/editions/{$elsewhere->id}", ['name' => 'Taken over'])->assertNotFound();
    $this->postJson($this->base."/editions/{$elsewhere->id}/events", ['event_id' => publishedListing('A Show', 'Rome')->id])->assertNotFound();
});

// ----- the shows in an edition -----

test('the keeper adds published shows from any organizer, in order, and takes them off', function () {
    $edition = $this->festival->editions()->create(['name' => '2027']);
    $this->festival->update(['current_edition_id' => $edition->id]);
    $one = publishedListing('First Show', 'Kingston');
    $two = publishedListing('Second Show', 'Toronto');

    $this->actingAs($this->keeper)->postJson($this->base."/editions/{$edition->id}/events", ['event_id' => $one->id])
        ->assertOk()->assertJsonPath('editions.0.events.0.id', $one->id);
    $this->postJson($this->base."/editions/{$edition->id}/events", ['event_id' => $two->id])
        ->assertOk()->assertJsonPath('editions.0.events.1.id', $two->id)->assertJsonPath('editions.0.events.1.organizer.name', $two->organizer->name);

    // Already in: refused, not doubled.
    $this->postJson($this->base."/editions/{$edition->id}/events", ['event_id' => $one->id])->assertStatus(422);
    expect($edition->events()->count())->toBe(2);

    $this->deleteJson($this->base."/editions/{$edition->id}/events/{$one->id}")->assertOk()->assertJsonCount(1, 'editions.0.events');
    $this->deleteJson($this->base."/editions/{$edition->id}/events/{$one->id}")->assertNotFound();
});

test('two saves adding the same show at once: the second is told it is already there, not a 500', function () {
    $edition = $this->festival->editions()->create(['name' => '2027']);
    $event = publishedListing('Raced Show', 'Kingston');
    $slipped = false;

    // Right after the "is it there already?" check answers no, another save lands the row.
    DB::listen(function ($query) use (&$slipped, $edition, $event) {
        if (! $slipped && str_contains($query->sql, 'select exists') && str_contains($query->sql, 'collection_edition_event')) {
            $slipped = true;
            DB::connection()->getPdo()->exec("insert into collection_edition_event (collection_edition_id, event_id, position, created_at, updated_at) values ({$edition->id}, {$event->id}, 1, now(), now())");
        }
    });

    $this->actingAs($this->keeper)->postJson($this->base."/editions/{$edition->id}/events", ['event_id' => $event->id])
        ->assertStatus(422)->assertJsonValidationErrors('event_id');

    // (The slipped-in row shares this test's connection, so it is undone with the refused save;
    // a real second save waits for the page's lock and finds the first one's row.)
    expect($slipped)->toBeTrue()
        ->and($edition->events()->count())->toBeLessThanOrEqual(1);
});

test('only published shows can be added: drafts, embargoed and deleted ones cannot', function () {
    $edition = $this->festival->editions()->create(['name' => '2027']);
    $draft = Event::factory()->create(['status' => 'd']);
    $embargoed = Event::factory()->create(['status' => 'e']);
    $deleted = publishedListing('Gone Show', 'Rome');
    $deleted->delete();

    foreach ([$draft, $embargoed, $deleted] as $event) {
        $this->actingAs($this->keeper)->postJson($this->base."/editions/{$edition->id}/events", ['event_id' => $event->id])->assertStatus(422)->assertJsonValidationErrors('event_id');
    }

    expect($edition->events()->count())->toBe(0);
});

test('the keeper puts the shows in a new order, and a list that does not match is refused', function () {
    $edition = $this->festival->editions()->create(['name' => '2027']);
    $this->festival->update(['current_edition_id' => $edition->id]);
    $a = publishedListing('Show A', 'Kingston');
    $b = publishedListing('Show B', 'Kingston');
    $c = publishedListing('Show C', 'Kingston');
    $edition->events()->attach([$a->id => ['position' => 1], $b->id => ['position' => 2], $c->id => ['position' => 3]]);

    $this->actingAs($this->keeper)->postJson($this->base."/editions/{$edition->id}/order", ['event_ids' => [$c->id, $a->id, $b->id]])
        ->assertOk()->assertJsonPath('editions.0.events.0.id', $c->id)->assertJsonPath('editions.0.events.1.id', $a->id)->assertJsonPath('editions.0.events.2.id', $b->id);

    $this->postJson($this->base."/editions/{$edition->id}/order", ['event_ids' => [$c->id, $a->id]])->assertStatus(422);
    $this->postJson($this->base."/editions/{$edition->id}/order", ['event_ids' => [$c->id, $a->id, $b->id, 999999]])->assertStatus(422);

    expect($edition->events()->pluck('events.id')->all())->toBe([$c->id, $a->id, $b->id]);
});

test('the show search offers published listings only, from any organizer', function () {
    publishedListing('Night Walk', 'Kingston');
    Event::factory()->create(['name' => 'Night Walk Draft', 'status' => 'd']);
    Event::factory()->create(['name' => 'Night Walk Embargoed', 'status' => 'e']);

    $this->actingAs($this->keeper)->getJson($this->base.'/events?keywords=night+walk')
        ->assertOk()->assertJsonCount(1)->assertJsonPath('0.name', 'Night Walk')->assertJsonPath('0.place', fn ($place) => str_starts_with($place, 'Kingston'));

    $this->getJson($this->base.'/events?keywords=n')->assertOk()->assertJsonCount(0);
    $this->actingAs($this->stranger)->getJson($this->base.'/events?keywords=night')->assertForbidden();
});

test('the dashboard tells the keeper\'s team which festivals it keeps', function () {
    // The organizer is JSON in the page (slashes escaped), so look for the key and the slug.
    $this->actingAs($this->keeper)->get('/hosting/events')->assertOk()
        ->assertSee('kept_collections', false)
        ->assertSee('kick-and-push', false);
});

test('a show that goes off the site after it was picked shows the keepers nothing of its new self', function () {
    $edition = $this->festival->editions()->create(['name' => '2027']);
    $theirs = publishedListing('Their Show', 'Kingston');
    $ours = publishedListing('Our Show', 'Kingston', [], $this->team);
    $edition->events()->attach($theirs->id, ['position' => 1]);
    $edition->events()->attach($ours->id, ['position' => 2]);

    // Both go back under embargo, and the other organizer renames theirs.
    $theirs->forceFill(['status' => 'e', 'name' => 'Secret New Title', 'tag_line' => 'Secret line'])->saveQuietly();
    $ours->forceFill(['status' => 'e'])->saveQuietly();

    $events = $this->actingAs($this->keeper)
        ->postJson($this->base."/editions/{$edition->id}/order", ['event_ids' => [$theirs->id, $ours->id]])
        ->assertOk()->json('editions.0.events');

    expect($events[0])->toMatchArray(['id' => $theirs->id, 'hidden' => true, 'name' => null, 'tag_line' => null, 'image' => null])
        ->and(json_encode($events))->not->toContain('Secret')
        // Their own listing they can manage, so they see it whole.
        ->and($events[1]['name'])->toBe('Our Show')
        ->and($events[1])->not->toHaveKey('hidden');

    // Staff see everything.
    $staff = $this->actingAs(staffModerator())
        ->postJson($this->base."/editions/{$edition->id}/order", ['event_ids' => [$theirs->id, $ours->id]])
        ->json('editions.0.events');
    expect($staff[0]['name'])->toBe('Secret New Title');
});
