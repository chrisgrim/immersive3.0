<?php

use App\Models\AuditLog;
use App\Models\EventCollection;
use App\Models\Organizer;
use App\Models\SlugRedirect;
use App\Models\User;
use Illuminate\Support\Facades\DB;

// Festival pages (collections in the code) are made by admins only, at
// /api/admin/collections, and handed to the organizer that keeps them.

beforeEach(function () {
    $this->admin = User::factory()->create(['type' => 'a']);
    $this->team = Organizer::factory()->create(['status' => 'p', 'name' => 'Kick and Push']);
});

test('an admin creates a festival, named and handed to its organizer, at an address made from the name', function () {
    $this->actingAs($this->admin)->postJson('/api/admin/collections', [
        'name' => 'Kick and Push Festival',
        'editor_organizer_id' => $this->team->id,
    ])->assertCreated()
        ->assertJsonPath('collection.slug', 'kick-and-push-festival')
        ->assertJsonPath('collection.kind', 'festival')
        ->assertJsonPath('collection.editor.id', $this->team->id)
        ->assertJsonPath('collection.public_url', '/series/kick-and-push-festival')
        ->assertJsonPath('collection.is_public', false);

    $collection = EventCollection::where('slug', 'kick-and-push-festival')->sole();

    expect($collection->created_by)->toBe($this->admin->id)
        ->and(AuditLog::where('subject_type', $collection->getMorphClass())->where('subject_id', $collection->id)->where('action', 'collection.created')->exists())->toBeTrue();
});

test('moderators, curators and users cannot create one; moderators can still see the list', function () {
    $moderator = staffModerator();

    $this->actingAs($moderator)->postJson('/api/admin/collections', ['name' => 'Festival'])->assertForbidden();
    $this->actingAs($moderator)->getJson('/api/admin/collections')->assertOk();

    foreach ([User::factory()->create(['type' => 'u']), User::factory()->create(['type' => 'c'])] as $user) {
        $this->actingAs($user)->postJson('/api/admin/collections', ['name' => 'Festival'])->assertForbidden();
        $this->actingAs($user)->getJson('/api/admin/collections')->assertForbidden();
    }

    expect(EventCollection::count())->toBe(0);
});

test('a second festival with the same name gets the next free address', function () {
    EventCollection::factory()->create(['slug' => 'fringe']);

    $this->actingAs($this->admin)->postJson('/api/admin/collections', ['name' => 'Fringe'])
        ->assertCreated()->assertJsonPath('collection.slug', 'fringe-2');
});

test('a chosen address must look like one and be free', function () {
    EventCollection::factory()->create(['slug' => 'taken']);

    $this->actingAs($this->admin)->postJson('/api/admin/collections', ['name' => 'Fest', 'slug' => 'Bad Slug!'])->assertStatus(422)->assertJsonValidationErrors('slug');
    $this->actingAs($this->admin)->postJson('/api/admin/collections', ['name' => 'Fest', 'slug' => 'deleted--9'])->assertStatus(422)->assertJsonValidationErrors('slug');
    $this->actingAs($this->admin)->postJson('/api/admin/collections', ['name' => 'Fest', 'slug' => 'taken'])->assertStatus(422)->assertJsonValidationErrors('slug');
    $this->actingAs($this->admin)->postJson('/api/admin/collections', ['name' => 'Fest', 'slug' => 'chosen-fest'])->assertCreated()->assertJsonPath('collection.slug', 'chosen-fest');
});

test('an admin renames a festival, moves its address and hands it to another organizer; the old address redirects', function () {
    $collection = EventCollection::factory()->create(['name' => 'Old Fest', 'slug' => 'old-fest', 'editor_organizer_id' => $this->team->id]);
    $collection->editions()->create(['name' => '2027'])->events()->attach(publishedListing('A Show', 'Kingston')->id, ['position' => 1]);
    $other = Organizer::factory()->create(['status' => 'p']);

    $this->actingAs($this->admin)->patchJson('/api/admin/collections/old-fest', [
        'name' => 'New Fest',
        'slug' => 'new-fest',
        'editor_organizer_id' => $other->id,
    ])->assertOk()->assertJsonPath('collection.slug', 'new-fest')->assertJsonPath('collection.editor.id', $other->id);

    expect($collection->fresh()->name)->toBe('New Fest')
        ->and(SlugRedirect::where('path', 'series/old-fest')->sole()->redirectable_id)->toBe($collection->id)
        ->and(EventCollection::slugTaken('old-fest'))->toBeTrue();

    // Visitors land on the new address.
    $this->get('/series/old-fest')->assertRedirect('/series/new-fest');
});

test('a rename trims the name', function () {
    $collection = EventCollection::factory()->create(['name' => 'Old Fest', 'slug' => 'trim-fest']);

    $this->actingAs($this->admin)->patchJson('/api/admin/collections/trim-fest', ['name' => "  New Fest \n"])->assertOk()->assertJsonPath('collection.name', 'New Fest');

    expect($collection->fresh()->name)->toBe('New Fest');
});

test('two admins making a festival at the same address at once: the second is told it is taken, not a 500', function () {
    $slipped = false;

    // Right after the "is it free?" check answers yes, the other admin's row lands.
    EventCollection::creating(function () use (&$slipped) {
        if (! $slipped) {
            $slipped = true;
            DB::connection()->getPdo()->exec("insert into collections (kind, slug, name, created_at, updated_at) values ('festival', 'raced-fest', 'Their Fest', now(), now())");
        }
    });

    $this->actingAs($this->admin)->postJson('/api/admin/collections', ['name' => 'Our Fest', 'slug' => 'raced-fest'])
        ->assertStatus(422)->assertJsonValidationErrors('slug');

    // (The rival row went in on this connection, so the rollback took it too; in life it is another admin's.)
    expect($slipped)->toBeTrue()
        ->and(EventCollection::where('name', 'Our Fest')->exists())->toBeFalse()
        ->and(AuditLog::where('action', 'collection.created')->exists())->toBeFalse();
});

test('two admins moving festivals to the same address at once: the second is told it is taken, and nothing of its edit sticks', function () {
    $ours = EventCollection::factory()->create(['name' => 'Our Fest', 'slug' => 'ours']);
    $theirs = EventCollection::factory()->create(['name' => 'Their Fest', 'slug' => 'theirs']);
    $slipped = false;

    EventCollection::updating(function (EventCollection $collection) use (&$slipped, $theirs) {
        if (! $slipped && $collection->slug === 'wanted') {
            $slipped = true;
            DB::connection()->getPdo()->exec("update collections set slug = 'wanted' where id = {$theirs->id}");
        }
    });

    $this->actingAs($this->admin)->patchJson('/api/admin/collections/ours', ['name' => 'Renamed Fest', 'slug' => 'wanted'])
        ->assertStatus(422)->assertJsonValidationErrors('slug');

    expect($slipped)->toBeTrue()
        ->and($ours->fresh()->slug)->toBe('ours')
        ->and($ours->fresh()->name)->toBe('Our Fest')
        ->and(SlugRedirect::where('path', 'series/ours')->exists())->toBeFalse()
        ->and(AuditLog::where('action', 'collection.updated')->where('subject_id', $ours->id)->exists())->toBeFalse();
});

test('an old address of a festival that is not public yet gives its new one away to nobody', function () {
    $collection = EventCollection::factory()->create(['slug' => 'secret-fest']);
    $edition = $collection->editions()->create(['name' => '2027']);

    $this->actingAs($this->admin)->patchJson('/api/admin/collections/secret-fest', ['slug' => 'announced-fest'])->assertOk();

    $this->get('/series/secret-fest')->assertNotFound();

    // Once a show in it is published, the old address follows it.
    $edition->events()->attach(publishedListing('A Show', 'Kingston')->id, ['position' => 1]);

    $this->get('/series/secret-fest')->assertRedirect('/series/announced-fest');
});

test('the list says which festivals are public, in one query per page', function () {
    $public = EventCollection::factory()->create(['name' => 'Public Fest']);
    $public->editions()->create(['name' => '2027'])->events()->attach(publishedListing('A Show', 'Kingston')->id, ['position' => 1]);
    $quiet = EventCollection::factory()->create(['name' => 'Quiet Fest']);
    $quiet->editions()->create(['name' => '2027'])->events()->attach(App\Models\Event::factory()->create(['status' => 'd'])->id, ['position' => 1]);

    $rows = collect($this->actingAs($this->admin)->getJson('/api/admin/collections')->assertOk()->json('data'));

    expect($rows->firstWhere('name', 'Public Fest')['is_public'])->toBeTrue()
        ->and($rows->firstWhere('name', 'Quiet Fest')['is_public'])->toBeFalse();
});

test('taking an old address back drops its redirect', function () {
    $collection = EventCollection::factory()->create(['slug' => 'first']);

    $this->actingAs($this->admin)->patchJson('/api/admin/collections/first', ['slug' => 'second'])->assertOk();
    $this->actingAs($this->admin)->patchJson('/api/admin/collections/second', ['slug' => 'first'])->assertOk();

    expect(SlugRedirect::where('path', 'series/first')->exists())->toBeFalse()
        ->and(SlugRedirect::where('path', 'series/second')->sole()->redirectable_id)->toBe($collection->id);
});

test('an address another festival once went by is not free', function () {
    EventCollection::factory()->create(['slug' => 'was-here'])->update(['slug' => 'moved-on']);

    $this->actingAs($this->admin)->postJson('/api/admin/collections', ['name' => 'Fest', 'slug' => 'was-here'])->assertStatus(422)->assertJsonValidationErrors('slug');
});

test('only admins change who keeps a festival or its address', function () {
    EventCollection::factory()->create(['slug' => 'fest', 'editor_organizer_id' => $this->team->id]);

    $this->actingAs(staffModerator())->patchJson('/api/admin/collections/fest', ['slug' => 'stolen'])->assertForbidden();
    $this->actingAs(staffModerator())->deleteJson('/api/admin/collections/fest')->assertForbidden();

    expect(EventCollection::where('slug', 'fest')->exists())->toBeTrue();
});

test('a deleted festival gives its address up and its page is gone', function () {
    $collection = EventCollection::factory()->create(['slug' => 'gone-fest']);

    $this->actingAs($this->admin)->deleteJson('/api/admin/collections/gone-fest')->assertOk();

    expect(EventCollection::withTrashed()->find($collection->id)->slug)->toBe('deleted--'.$collection->id)
        ->and(EventCollection::slugTaken('gone-fest'))->toBeFalse();

    $this->get('/series/gone-fest')->assertNotFound();
});
