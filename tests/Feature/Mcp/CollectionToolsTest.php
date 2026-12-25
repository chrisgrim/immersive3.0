<?php

use App\Mcp\Tools\CreateCollection;
use App\Mcp\Tools\ListCollections;
use App\Mcp\Tools\SetCollectionShows;
use App\Mcp\Tools\UpdateCollection;
use App\Models\EventCollection;
use App\Models\Organizer;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * Claude's side of festival and collection pages: make one, fill its lists
 * from typed names, change its words. Collections are admins' alone, on a
 * connection with moderator powers.
 */
const FULL = ['mcp:use', User::MODERATE_SCOPE];

function person(string $type = 'u'): User
{
    return User::factory()->create(['type' => $type, 'email_verified_at' => now()]);
}

/** The names in one list, in order. */
function inList(string $slug, string $list): array
{
    return EventCollection::where('slug', $slug)->sole()->editions()->where('name', $list)->sole()->events()->pluck('events.name')->all();
}

function listingId(string $name): int
{
    return \App\Models\Event::where('name', $name)->sole()->id;
}

beforeEach(function () {
    Storage::fake('digitalocean');
    $this->admin = person('a');
    $this->ask = fn (string $tool, array $args, ?User $as = null, array $scopes = FULL) => viaToken($as ?? $this->admin, $scopes)->tool($tool, $args);
});

test('an admin makes TERPECA 2026 and fills both lists from ranked names, and hears which did not go in', function () {
    foreach (['The Dome', 'Molly’s Game', 'Café Noir', 'Lost & Found'] as $name) {
        publishedListing($name, 'Rome');
    }
    publishedListing('Waiting Room', 'Rome', ['status' => 'r']);

    ($this->ask)(CreateCollection::class, ['kind' => 'collection', 'name' => 'TERPECA 2026', 'intro' => "The best rooms.\n\nVoted by players."])
        ->assertOk()->assertSee('terpeca-2026');

    ($this->ask)(SetCollectionShows::class, ['slug' => 'terpeca-2026', 'list' => 'Winners', 'mode' => 'replace', 'shows' => ["molly's game", 'THE DOME', 'Cafe Noir', 'Waiting Room', 'Never Heard Of It', 'The Dome']])
        ->assertOk()->assertSee('"new_list":true')->assertSee('"added":3')
        ->assertSee('not_live')->assertSee('not_found')->assertSee('repeated');
    ($this->ask)(SetCollectionShows::class, ['slug' => 'terpeca-2026', 'list' => 'Finalists', 'shows' => ['Lost and Found']])->assertOk()->assertSee('"added":1');

    $page = EventCollection::sole();
    expect(inList('terpeca-2026', 'Winners'))->toBe(['Molly’s Game', 'The Dome', 'Café Noir'])
        ->and(inList('terpeca-2026', 'Finalists'))->toBe(['Lost & Found'])
        ->and($page->only(['kind', 'status', 'editor_organizer_id', 'current_edition_id']))->toBe(['kind' => 'collection', 'status' => 'p', 'editor_organizer_id' => null, 'current_edition_id' => null])
        ->and($page->intro)->toContain('<p>The best rooms.</p>')
        ->and($page->editions()->pluck('name')->all())->toBe(['Winners', 'Finalists']);

    $this->get('/series/terpeca-2026')->assertOk()->assertSee('Café Noir');
});

test('collections are closed to moderators, invited teams, users, and an admin whose connection lacks moderator powers', function () {
    $room = publishedListing('The Dome', 'Rome');
    $collection = EventCollection::factory()->collection()->create(['name' => 'Secret Plans', 'slug' => 'secret-plans']);
    $team = Organizer::factory()->create(['status' => 'p']);
    $team->forceFill(['can_create_festivals' => true])->saveQuietly();

    foreach ([[person('m'), FULL], [person('m'), ['mcp:use']], [person('c'), ['mcp:use']], [person(), ['mcp:use']], [$team->owner, ['mcp:use']], [$this->admin, ['mcp:use']]] as [$user, $scopes]) {
        ($this->ask)(CreateCollection::class, ['kind' => 'collection', 'name' => 'Mine'], $user, $scopes)->assertHasErrors()->assertSee('admins only');
        ($this->ask)(UpdateCollection::class, ['slug' => 'secret-plans', 'name' => 'Mine'], $user, $scopes)->assertHasErrors()->assertDontSee('Secret Plans');
        ($this->ask)(SetCollectionShows::class, ['slug' => 'secret-plans', 'list' => 'Winners', 'shows' => ['The Dome']], $user, $scopes)->assertHasErrors();
        ($this->ask)(ListCollections::class, ['slug' => 'secret-plans'], $user, $scopes)->assertHasErrors()->assertDontSee('Secret Plans');
        ($this->ask)(ListCollections::class, [], $user, $scopes)->assertOk()->assertDontSee('Secret Plans');
        ($this->ask)(ListCollections::class, ['kind' => 'collection'], $user, $scopes)->assertOk()->assertDontSee('Secret Plans');
    }

    expect(EventCollection::count())->toBe(1)->and($collection->editions()->count())->toBe(0)->and($collection->fresh()->name)->toBe('Secret Plans');
});

test('a name several listings share is asked about, never guessed, and id:N or the address settles it', function () {
    $rome = publishedListing('The Vault', 'Rome');
    $oslo = publishedListing('The Vault', 'Oslo');
    EventCollection::factory()->collection()->create(['slug' => 'best']);

    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'Winners', 'shows' => ['The Vault']])
        ->assertOk()->assertSee('several')->assertSee('"id":'.$rome->id)->assertSee('"id":'.$oslo->id)->assertSee('Oslo');
    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'Winners', 'shows' => ["id:{$oslo->id}", url($rome->publicPath())]])->assertOk()->assertSee('"added":2');

    expect(EventCollection::sole()->editions()->sole()->events()->pluck('events.id')->all())->toBe([$oslo->id, $rome->id]);
});

test('a near miss is offered back with choices, and a room named with digits is a name, not an id', function () {
    $long = publishedListing('The Dome: Amsterdam', 'Amsterdam');
    publishedListing('1408', 'Rome');
    EventCollection::factory()->collection()->create(['slug' => 'best']);

    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'Winners', 'shows' => ['The Dome', (string) $long->id, '1408']])
        ->assertOk()->assertSee('"added":1')->assertSee('The Dome: Amsterdam');
    expect(inList('best', 'Winners'))->toBe(['1408']);
});

test('a replace that would take shows out changes nothing until it is confirmed', function () {
    foreach (['One', 'Two', 'Three'] as $name) {
        publishedListing($name, 'Rome');
    }
    EventCollection::factory()->collection()->create(['slug' => 'best']);
    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'Winners', 'shows' => ['One', 'Two', 'Three']])->assertOk();

    // A typo would have dropped Two.
    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'winners', 'mode' => 'replace', 'shows' => ['Three', 'Twoo', 'One'], 'rename_to' => 'Top'])
        ->assertOk()->assertSee('"saved":false')->assertSee('would_remove')->assertSee('Two');
    expect(inList('best', 'Winners'))->toBe(['One', 'Two', 'Three']);

    // Only a new order: nothing leaves, nothing to confirm.
    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'Winners', 'mode' => 'replace', 'shows' => ['Three', 'Two', 'One']])->assertOk()->assertSee('"saved":true');
    expect(inList('best', 'Winners'))->toBe(['Three', 'Two', 'One']);

    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'Winners', 'mode' => 'replace', 'shows' => ['One'], 'confirm_removals' => [listingId('Two')]])
        ->assertOk()->assertSee('"saved":false');
    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'Winners', 'mode' => 'replace', 'shows' => ['One'], 'confirm_removals' => [listingId('Two'), listingId('Three')]])->assertOk()->assertSee('"shows_in_list":1');
    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'Winners', 'mode' => 'remove', 'shows' => ['One']])->assertOk()->assertSee('"shows_in_list":0');
});

test('a deleted show keeps its place in the list for when it is restored', function () {
    [$one, $two] = [publishedListing('One', 'Rome'), publishedListing('Two', 'Rome')];
    publishedListing('Three', 'Rome');
    EventCollection::factory()->collection()->create(['slug' => 'best']);
    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'Winners', 'shows' => ['One', 'Two']])->assertOk();

    $two->delete();
    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'Winners', 'shows' => ['Three']])->assertOk()->assertSee('"shows_in_list":2');
    $two->restore();
    expect(inList('best', 'Winners'))->toContain('One', 'Two', 'Three');
});

test('lists are renamed and moved, and festival-only settings are refused on a collection', function () {
    EventCollection::factory()->collection()->create(['slug' => 'best']);
    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'Finalists'])->assertOk();
    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'Winners', 'position' => 1])->assertOk();
    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'finalists', 'rename_to' => 'Runners up'])->assertOk();
    expect(EventCollection::sole()->editions()->pluck('name')->all())->toBe(['Winners', 'Runners up']);

    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'Winners', 'starts_on' => '2026-01-01'])->assertHasErrors();
    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'Nope', 'mode' => 'remove', 'shows' => ['x']])->assertHasErrors();
    ($this->ask)(CreateCollection::class, ['kind' => 'collection', 'name' => 'Kept', 'organizer' => Organizer::factory()->create()->slug])->assertHasErrors();
});

test('festivals: an admin\'s is approved at once, an invited team\'s waits, and nobody else can', function () {
    $team = Organizer::factory()->create(['status' => 'p']);
    $team->forceFill(['can_create_festivals' => true])->saveQuietly();
    $member = person();
    $team->users()->attach($member->id, ['role' => 'member']);
    $other = Organizer::factory()->create(['status' => 'p']);
    publishedListing('Night Walk', 'Kingston');

    ($this->ask)(CreateCollection::class, ['kind' => 'festival', 'name' => 'Under the Radar', 'organizer' => $other->slug])->assertOk();
    ($this->ask)(CreateCollection::class, ['kind' => 'festival', 'name' => 'Kick and Push', 'organizer' => $team->slug], $member, ['mcp:use'])->assertOk()->assertSee('waiting for a moderator');
    ($this->ask)(CreateCollection::class, ['kind' => 'festival', 'name' => 'Nope', 'organizer' => $other->slug], $member, ['mcp:use'])->assertHasErrors();
    ($this->ask)(CreateCollection::class, ['kind' => 'festival', 'name' => 'Nope'])->assertHasErrors();
    ($this->ask)(CreateCollection::class, ['kind' => 'festival', 'name' => 'Nope', 'organizer' => $other->slug], person('m'))->assertHasErrors();

    expect(EventCollection::where('slug', 'under-the-radar')->sole()->status)->toBe('p')
        ->and(EventCollection::where('slug', 'kick-and-push')->sole()->status)->toBe('r')
        ->and(EventCollection::count())->toBe(2);

    // Its own editions: dated, the new one leads, one added for history does not.
    ($this->ask)(SetCollectionShows::class, ['slug' => 'kick-and-push', 'list' => '2027', 'starts_on' => '2027-08-06', 'ends_on' => '2027-08-15', 'shows' => ['Night Walk']], $member, ['mcp:use'])->assertOk()->assertSee('"added":1');
    ($this->ask)(SetCollectionShows::class, ['slug' => 'kick-and-push', 'list' => '2025', 'starts_on' => '2025-08-06'], $member, ['mcp:use'])->assertOk();
    expect(EventCollection::where('slug', 'kick-and-push')->sole()->currentEdition->name)->toBe('2027');
    ($this->ask)(SetCollectionShows::class, ['slug' => 'kick-and-push', 'list' => '2025', 'ends_on' => '2025-01-01'], $member, ['mcp:use'])->assertHasErrors();
    ($this->ask)(SetCollectionShows::class, ['slug' => 'kick-and-push', 'list' => '2025', 'position' => 1], $member, ['mcp:use'])->assertHasErrors();

    // The other team's festival is not theirs to see or fill.
    ($this->ask)(SetCollectionShows::class, ['slug' => 'under-the-radar', 'list' => '2027'], $member, ['mcp:use'])->assertHasErrors();
    ($this->ask)(ListCollections::class, [], $member, ['mcp:use'])->assertOk()->assertSee('kick-and-push')->assertDontSee('under-the-radar');
});

test('a festival\'s team is never told that an unannounced show exists', function () {
    $team = Organizer::factory()->create(['status' => 'p']);
    $member = person();
    $team->users()->attach($member->id, ['role' => 'member']);
    $festival = EventCollection::factory()->create(['slug' => 'fringe', 'editor_organizer_id' => $team->id]);
    $secret = publishedListing('Hush Hush', 'Oslo', ['status' => 'e']);

    foreach (['Hush Hush', "id:{$secret->id}", $secret->slug, "/events/{$secret->slug}"] as $entry) {
        ($this->ask)(SetCollectionShows::class, ['slug' => 'fringe', 'list' => '2027', 'shows' => [$entry]], $member, ['mcp:use'])
            ->assertOk()->assertSee('not_found')->assertDontSee('not_live')->assertDontSee('Oslo');
    }

    // Picked while live, then taken off the site: there, but not named, and it can still be taken out.
    $gone = publishedListing('Was Public', 'Bergen');
    $edition = $festival->editions()->first();
    $edition->events()->attach($gone->id, ['position' => 1]);
    $gone->update(['status' => 'e', 'name' => 'New Secret Name']);
    ($this->ask)(ListCollections::class, ['slug' => 'fringe'], $member, ['mcp:use'])->assertOk()->assertSee('"id":'.$gone->id)->assertDontSee('New Secret Name')->assertDontSee('Bergen');
    ($this->ask)(SetCollectionShows::class, ['slug' => 'fringe', 'list' => '2027', 'mode' => 'remove', 'shows' => ["id:{$gone->id}"]], $member, ['mcp:use'])->assertOk()->assertDontSee('New Secret Name');
    expect($edition->events()->count())->toBe(0);
});

test('the words and the photo change, and a refused download changes nothing', function () {
    $collection = EventCollection::factory()->collection()->create(['slug' => 'best', 'name' => 'Best']);
    $picture = \Illuminate\Http\UploadedFile::fake()->image('pic.jpg', 1000, 1400);
    $this->mock(\App\Services\RemoteImageIngest::class, function ($mock) use ($picture) {
        $mock->shouldReceive('fetch')->with('https://example.com/bad.jpg', Mockery::any())->andThrow(new \App\Services\ImageIngestException('403'));
        $mock->shouldReceive('fetch')->with('https://example.com/pic.jpg', Mockery::any())->andReturn($picture);
    });

    ($this->ask)(UpdateCollection::class, ['slug' => 'best', 'name' => 'Better', 'image_url' => 'https://example.com/bad.jpg'])->assertHasErrors()->assertSee('/hosting/series/best/edit');
    expect($collection->fresh()->name)->toBe('Best');

    ($this->ask)(UpdateCollection::class, ['slug' => 'best', 'name' => 'Better', 'intro' => '<p>Hi<script>x</script></p>', 'image_url' => 'https://example.com/pic.jpg'])->assertOk();
    expect($collection->fresh()->only(['name', 'slug']))->toBe(['name' => 'Better', 'slug' => 'best'])
        ->and($collection->fresh()->intro)->not->toContain('script')
        ->and($collection->fresh()->largeImagePath)->toStartWith('collection-images/best/');
});

test('a show\'s own page stands for all its runs, so its address is asked about, not taken for the first run', function () {
    $first = publishedListing('Night Walk', 'Rome');
    $second = publishedListing('Night Walk Oslo', 'Oslo');
    $project = App\Models\Project::factory()->create(['slug' => $first->slug]);
    $first->update(['project_id' => $project->id, 'instance_slug' => 'rome']);
    $second->update(['project_id' => $project->id, 'instance_slug' => 'oslo']);
    EventCollection::factory()->collection()->create(['slug' => 'best']);

    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'Winners', 'shows' => ["/events/{$first->slug}"]])->assertOk()->assertSee('several')->assertSee('"added":0');
    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'Winners', 'shows' => ["/events/{$first->slug}/oslo"]])->assertOk()->assertSee('"added":1');
    expect(inList('best', 'Winners'))->toBe(['Night Walk Oslo']);
});

test('a list can be called 0, and an older owner sees the name of their own show that is off the site', function () {
    EventCollection::factory()->collection()->create(['slug' => 'best']);
    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'Winners'])->assertOk();
    ($this->ask)(SetCollectionShows::class, ['slug' => 'best', 'list' => 'Winners', 'rename_to' => '0'])->assertOk();
    expect(EventCollection::sole()->editions()->sole()->name)->toBe('0');

    // An owner with no organizer_user row.
    $team = Organizer::factory()->create(['status' => 'p']);
    $team->users()->detach();
    $festival = EventCollection::factory()->create(['slug' => 'fringe', 'editor_organizer_id' => $team->id]);
    $own = publishedListing('My Own Show', 'Oslo', ['status' => 'r'], $team);
    $festival->editions()->create(['name' => '2027'])->events()->attach($own->id, ['position' => 1]);
    ($this->ask)(ListCollections::class, ['slug' => 'fringe'], $team->owner, ['mcp:use'])->assertOk()->assertSee('My Own Show');
});
