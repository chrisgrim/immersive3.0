<?php

use App\Models\AuditLog;
use App\Models\EventCollection;
use App\Models\Organizer;
use App\Models\SlugRedirect;
use App\Models\User;
use Illuminate\Support\Facades\DB;

// The admin-only side of a festival page, on its editor (EventCollectionPolicy
// update/delete): its address, who keeps it, and taking it down. Everything
// else about making one is on the Festivals page (FestivalFlowTest).

/** Sign in as an admin and change a festival's admin-only settings. */
function adminSettings($test, string $slug, array $settings)
{
    return $test->actingAs($test->admin)->postJson("/hosting/festival/{$slug}/settings", $settings);
}

beforeEach(function () {
    $this->admin = User::factory()->create(['type' => 'a']);
    $this->team = Organizer::factory()->create(['status' => 'p', 'name' => 'Kick and Push']);
});

test('an admin\'s festival gets an address made from the name, and a second with the same name the next free one', function () {
    $this->actingAs($this->admin)->postJson('/hosting/festivals', ['name' => 'Kick and Push Festival', 'organizer_id' => $this->team->id])
        ->assertCreated()
        ->assertJsonPath('collection.slug', 'kick-and-push-festival')
        ->assertJsonPath('collection.show_url', '/festival/kick-and-push-festival');

    EventCollection::factory()->create(['slug' => 'fringe']);
    $this->postJson('/hosting/festivals', ['name' => 'Fringe', 'organizer_id' => $this->team->id])->assertCreated()->assertJsonPath('collection.slug', 'fringe-2');

    $collection = EventCollection::where('slug', 'kick-and-push-festival')->sole();
    expect($collection->created_by)->toBe($this->admin->id)->and($collection->kind)->toBe('festival')
        ->and(AuditLog::where('subject_type', $collection->getMorphClass())->where('subject_id', $collection->id)->where('action', 'collection.created')->exists())->toBeTrue();
});

test('the editor shows the admin settings to admins alone', function () {
    EventCollection::factory()->create(['slug' => 'fest', 'editor_organizer_id' => $this->team->id]);
    $keeper = User::factory()->create(['type' => 'u']);
    $this->team->users()->attach($keeper->id, ['role' => 'member']);

    expect($this->actingAs($keeper)->get('/hosting/festival/fest/edit')->assertOk()->viewData('pageCollection')['manage'])->toBeFalse()
        ->and($this->actingAs(staffModerator())->get('/hosting/festival/fest/edit')->assertOk()->viewData('pageCollection')['manage'])->toBeFalse()
        ->and($this->actingAs($this->admin)->get('/hosting/festival/fest/edit')->assertOk()->viewData('pageCollection')['manage'])->toBeTrue();
});

test('an admin moves a festival\'s address and hands it to another organizer; the old address redirects', function () {
    $collection = EventCollection::factory()->create(['name' => 'Old Fest', 'slug' => 'old-fest', 'editor_organizer_id' => $this->team->id]);
    $collection->editions()->create(['name' => '2027'])->events()->attach(publishedListing('A Show', 'Kingston')->id, ['position' => 1]);
    $other = Organizer::factory()->create(['status' => 'p']);

    adminSettings($this, 'old-fest', ['slug' => 'new-fest', 'editor_organizer_id' => $other->id])
        ->assertOk()->assertJsonPath('slug', 'new-fest')->assertJsonPath('editor.id', $other->id)->assertJsonPath('edit_base', '/hosting/festival/new-fest');

    expect($collection->fresh()->editor_organizer_id)->toBe($other->id)
        ->and(SlugRedirect::where('path', 'festival/old-fest')->sole()->redirectable_id)->toBe($collection->id)
        ->and(EventCollection::slugTaken('old-fest', 'festival'))->toBeTrue()
        ->and(AuditLog::where('action', 'collection.updated')->where('subject_id', $collection->id)->exists())->toBeTrue();

    // It always belongs to an organizer: it can change hands, never be left without one.
    adminSettings($this, 'new-fest', ['editor_organizer_id' => null])->assertStatus(422)->assertJsonValidationErrors('editor_organizer_id');
    expect($collection->fresh()->editor_organizer_id)->toBe($other->id);
    adminSettings($this, 'new-fest', ['editor_organizer_id' => 999999])->assertStatus(422)->assertJsonValidationErrors('editor_organizer_id');

    // Visitors land on the new address.
    $this->get('/festival/old-fest')->assertRedirect('/festival/new-fest');
});

test('a chosen address must look like one and be free', function () {
    EventCollection::factory()->create(['slug' => 'taken']);
    EventCollection::factory()->create(['slug' => 'fest']);

    adminSettings($this, 'fest', ['slug' => 'Bad Slug!'])->assertStatus(422)->assertJsonValidationErrors('slug');
    adminSettings($this, 'fest', ['slug' => 'deleted--9'])->assertStatus(422)->assertJsonValidationErrors('slug');
    adminSettings($this, 'fest', ['slug' => 'taken'])->assertStatus(422)->assertJsonValidationErrors('slug');
    adminSettings($this, 'fest', ['slug' => 'chosen-fest'])->assertOk()->assertJsonPath('slug', 'chosen-fest');
});

test('two admins naming festivals at once: the second is told to try again, not a 500', function () {
    $slipped = false;

    // Right after the free address is picked, the other admin's row lands at it.
    EventCollection::creating(function () use (&$slipped) {
        if (! $slipped) {
            $slipped = true;
            DB::connection()->getPdo()->exec("insert into collections (kind, slug, name, created_at, updated_at) values ('festival', 'raced-fest', 'Their Fest', now(), now())");
        }
    });

    $this->actingAs($this->admin)->postJson('/hosting/festivals', ['name' => 'Raced Fest', 'organizer_id' => $this->team->id])
        ->assertStatus(422)->assertJsonValidationErrors('name');

    // (The rival row went in on this connection, so the rollback took it too; in life it is another admin's.)
    expect($slipped)->toBeTrue()
        ->and(EventCollection::where('name', 'Raced Fest')->exists())->toBeFalse()
        ->and(AuditLog::where('action', 'collection.created')->exists())->toBeFalse();
});

test('two admins moving festivals to the same address at once: the second is told it is taken, and nothing of its edit sticks', function () {
    $ours = EventCollection::factory()->create(['name' => 'Our Fest', 'slug' => 'ours', 'editor_organizer_id' => $this->team->id]);
    $theirs = EventCollection::factory()->create(['name' => 'Their Fest', 'slug' => 'theirs']);
    $other = Organizer::factory()->create(['status' => 'p']);
    $slipped = false;

    EventCollection::updating(function (EventCollection $collection) use (&$slipped, $theirs) {
        if (! $slipped && $collection->slug === 'wanted') {
            $slipped = true;
            DB::connection()->getPdo()->exec("update collections set slug = 'wanted' where id = {$theirs->id}");
        }
    });

    adminSettings($this, 'ours', ['slug' => 'wanted', 'editor_organizer_id' => $other->id])
        ->assertStatus(422)->assertJsonValidationErrors('slug');

    expect($slipped)->toBeTrue()
        ->and($ours->fresh()->slug)->toBe('ours')
        ->and($ours->fresh()->editor_organizer_id)->toBe($this->team->id)
        ->and(SlugRedirect::where('path', 'festival/ours')->exists())->toBeFalse()
        ->and(AuditLog::where('action', 'collection.updated')->where('subject_id', $ours->id)->exists())->toBeFalse();
});

test('an old address of a festival that is not public yet gives its new one away to nobody', function () {
    $collection = EventCollection::factory()->create(['slug' => 'secret-fest']);
    $edition = $collection->editions()->create(['name' => '2027']);

    adminSettings($this, 'secret-fest', ['slug' => 'announced-fest'])->assertOk();

    $this->get('/festival/secret-fest')->assertNotFound();

    // Once a show in it is published, the old address follows it; a page still in review does not.
    $edition->events()->attach(publishedListing('A Show', 'Kingston')->id, ['position' => 1]);
    $collection->update(['status' => EventCollection::STATUS_REVIEW]);
    $this->get('/festival/secret-fest')->assertNotFound();

    $collection->update(['status' => EventCollection::STATUS_PUBLISHED]);
    $this->get('/festival/secret-fest')->assertRedirect('/festival/announced-fest');
});

test('the Festivals page says which festivals are public', function () {
    $public = EventCollection::factory()->create(['name' => 'Public Fest']);
    $public->editions()->create(['name' => '2027'])->events()->attach(publishedListing('A Show', 'Kingston')->id, ['position' => 1]);
    $quiet = EventCollection::factory()->create(['name' => 'Quiet Fest']);
    $quiet->editions()->create(['name' => '2027'])->events()->attach(App\Models\Event::factory()->create(['status' => 'd'])->id, ['position' => 1]);
    $waiting = EventCollection::factory()->create(['name' => 'Waiting Fest', 'status' => 'r']);
    $waiting->editions()->create(['name' => '2027'])->events()->attach(publishedListing('B Show', 'Kingston')->id, ['position' => 1]);

    $rows = collect($this->actingAs($this->admin)->get('/hosting/festivals')->assertOk()->viewData('festivals')->items());

    expect($rows->firstWhere('name', 'Public Fest')['public'])->toBeTrue()
        ->and($rows->firstWhere('name', 'Quiet Fest')['public'])->toBeFalse()
        ->and($rows->firstWhere('name', 'Waiting Fest')['public'])->toBeFalse();
});

test('taking an old address back drops its redirect', function () {
    $collection = EventCollection::factory()->create(['slug' => 'first']);

    adminSettings($this, 'first', ['slug' => 'second'])->assertOk();
    adminSettings($this, 'second', ['slug' => 'first'])->assertOk();

    expect(SlugRedirect::where('path', 'festival/first')->exists())->toBeFalse()
        ->and(SlugRedirect::where('path', 'festival/second')->sole()->redirectable_id)->toBe($collection->id);
});

test('an address another festival once went by is not free', function () {
    EventCollection::factory()->create(['slug' => 'was-here'])->update(['slug' => 'moved-on']);
    EventCollection::factory()->create(['slug' => 'fest']);

    adminSettings($this, 'fest', ['slug' => 'was-here'])->assertStatus(422)->assertJsonValidationErrors('slug');
});

test('only admins change who keeps a festival or its address, or delete it: keepers and moderators are refused', function () {
    EventCollection::factory()->create(['slug' => 'fest', 'editor_organizer_id' => $this->team->id]);
    $keeper = User::factory()->create(['type' => 'u']);
    $this->team->users()->attach($keeper->id, ['role' => 'member']);
    $other = Organizer::factory()->create(['status' => 'p']);

    foreach ([$keeper, staffModerator()] as $user) {
        $this->actingAs($user)->postJson('/hosting/festival/fest/settings', ['slug' => 'stolen'])->assertForbidden();
        $this->postJson('/hosting/festival/fest/settings', ['editor_organizer_id' => $other->id])->assertForbidden();
        $this->deleteJson('/hosting/festival/fest')->assertForbidden();
    }

    // The keeper's own saves never move the address or the keeper either.
    $this->actingAs($keeper)->postJson('/hosting/festival/fest', ['name' => 'Renamed', 'slug' => 'stolen', 'editor_organizer_id' => $other->id])->assertOk()->assertJsonPath('slug', 'fest');

    $collection = EventCollection::where('slug', 'fest')->sole();
    expect($collection->editor_organizer_id)->toBe($this->team->id)->and($collection->name)->toBe('Renamed');
});

test('a deleted festival gives its address up and its page is gone', function () {
    $collection = EventCollection::factory()->create(['slug' => 'gone-fest']);

    $this->actingAs($this->admin)->deleteJson('/hosting/festival/gone-fest')->assertOk()->assertJsonPath('redirect', '/hosting/festivals');

    expect(EventCollection::withTrashed()->find($collection->id)->slug)->toBe('deleted--'.$collection->id)
        ->and(EventCollection::slugTaken('gone-fest', 'festival'))->toBeFalse()
        ->and(AuditLog::where('action', 'collection.deleted')->where('subject_id', $collection->id)->exists())->toBeTrue();

    $this->get('/festival/gone-fest')->assertNotFound();
    $this->get('/hosting/festivals')->assertOk()->assertDontSee('gone-fest');
});

test('the old admin management endpoints are gone', function () {
    EventCollection::factory()->create(['slug' => 'fest']);

    // 404 or 405: no route answers these any more (a catch-all may still take the GET).
    expect($this->actingAs($this->admin)->getJson('/api/admin/collections')->status())->toBeIn([404, 405])
        ->and($this->postJson('/api/admin/collections', ['name' => 'Fest'])->status())->toBeIn([404, 405])
        ->and($this->patchJson('/api/admin/collections/fest', ['slug' => 'x'])->status())->toBeIn([404, 405])
        ->and($this->deleteJson('/api/admin/collections/fest')->status())->toBeIn([404, 405]);
    expect(EventCollection::where('slug', 'fest')->exists())->toBeTrue()->and(EventCollection::count())->toBe(1);
});
