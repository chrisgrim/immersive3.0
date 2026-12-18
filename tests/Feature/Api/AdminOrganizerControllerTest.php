<?php

use App\Mail\Comments;
use App\Models\Event;
use App\Models\Organizer;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Mail::fake();
    $this->moderator = User::factory()->create(['type' => 'm']);
});

// ----- getPending() -----

test('getPending returns only organizers with status r', function () {
    Organizer::factory()->count(2)->create(['status' => 'r']);
    Organizer::factory()->count(3)->create(['status' => 'p']);

    $response = $this->actingAs($this->moderator)
        ->getJson('/api/admin/approve/organizers')
        ->assertOk();

    expect($response->json('total'))->toBe(2);
});

test('getPending is denied to non-moderators', function () {
    $user = User::factory()->create(['type' => 'u']);
    $this->actingAs($user)->getJson('/api/admin/approve/organizers')->assertStatus(403);
});

// ----- approve() -----

test('approve flips an in-review organizer to published and emails the owner', function () {
    $owner = User::factory()->create();
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'r']);

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/approve/organizers/{$organizer->slug}/approve")
        ->assertOk();

    expect($organizer->fresh()->status)->toBe('p');
    Mail::assertQueued(Comments::class, fn ($mail) => $mail->hasTo($owner->email));
});

test('approve does not email when moderator approves their own organizer', function () {
    $organizer = Organizer::factory()->create(['user_id' => $this->moderator->id, 'status' => 'r']);

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/approve/organizers/{$organizer->slug}/approve")
        ->assertOk();

    Mail::assertNothingQueued();
});

test('approve is denied to non-moderators', function () {
    $user = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['status' => 'r']);

    $this->actingAs($user)
        ->postJson("/api/admin/approve/organizers/{$organizer->slug}/approve")
        ->assertStatus(403);

    expect($organizer->fresh()->status)->toBe('r');
});

// ----- reject() -----

test('reject sets status to n and emails the owner with the reason', function () {
    $owner = User::factory()->create();
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'r']);

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/approve/organizers/{$organizer->slug}/reject", [
            'reason' => 'Name conflicts with an existing org',
        ])
        ->assertOk()
        ->assertJsonPath('organizer.status', 'n');

    Mail::assertQueued(Comments::class, fn ($mail) => $mail->hasTo($owner->email));
});

test('reject is worded as a question: the organizer is sent back, not deleted, and can resubmit', function () {
    $owner = User::factory()->create();
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'r']);

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/approve/organizers/{$organizer->slug}/reject", ['reason' => 'Is this a real company?'])
        ->assertOk();

    expect(\App\Models\Messaging\Message::latest('id')->value('message'))
        ->toBe("We have a question about your organization before we can approve it.\n\nQuestion: Is this a real company?\n\nReply here, or update your organization and resubmit it.")
        ->and($organizer->fresh())->not->toBeNull()
        ->and($this->getJson('/api/admin/approve/organizers')->json('data'))->toBeEmpty();

    $this->actingAs($owner)->postJson("/organizers/{$organizer->slug}/submit")->assertOk();
    expect($organizer->fresh()->status)->toBe('r');
});

test('reject requires a reason', function () {
    $organizer = Organizer::factory()->create(['status' => 'r']);

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/approve/organizers/{$organizer->slug}/reject", [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['reason']);
});

test('reject does not email when moderator rejects their own organizer', function () {
    $organizer = Organizer::factory()->create(['user_id' => $this->moderator->id, 'status' => 'r']);

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/approve/organizers/{$organizer->slug}/reject", [
            'reason' => 'changed my mind',
        ])
        ->assertOk();

    Mail::assertNothingQueued();
});

test('reject is denied to non-moderators', function () {
    $user = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['status' => 'r']);

    $this->actingAs($user)
        ->postJson("/api/admin/approve/organizers/{$organizer->slug}/reject", ['reason' => 'no'])
        ->assertStatus(403);
});

// ----- remove() -----

test('remove deletes a waiting organizer with its unpublished events and tells the submitter why', function () {
    \Illuminate\Support\Facades\Storage::fake('digitalocean');
    $owner = User::factory()->create();
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'r']);
    $draft = Event::factory()->create(['organizer_id' => $organizer->id, 'status' => 'd']);
    $image = \App\Models\Image::factory()->create([
        'imageable_id' => $organizer->id,
        'imageable_type' => Organizer::class,
        'large_image_path' => "organizer-images/{$organizer->slug}/logo.webp",
        'thumb_image_path' => "organizer-images/{$organizer->slug}/logo-thumb.webp",
    ]);
    \Illuminate\Support\Facades\Storage::disk('digitalocean')->put("/public/organizer-images/{$organizer->slug}/logo.webp", 'x');

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/approve/organizers/{$organizer->slug}/remove", ['reason' => 'Not a real company'])
        ->assertOk();

    expect(Organizer::find($organizer->id))->toBeNull()
        ->and(Event::withTrashed()->find($draft->id)->trashed())->toBeTrue()
        ->and(\App\Models\Image::find($image->id))->toBeNull()
        ->and(\App\Models\AuditLog::where('action', 'organizer.removed')->where('subject_id', $organizer->id)->exists())->toBeTrue()
        ->and(\App\Models\Messaging\Message::latest('id')->value('message'))
        ->toBe("We've reviewed your organization {$organizer->name} and it was not added to Everything Immersive.\n\nReason: Not a real company");
    \Illuminate\Support\Facades\Storage::disk('digitalocean')->assertMissing("/public/organizer-images/{$organizer->slug}/logo.webp");
    Mail::assertQueued(Comments::class, fn ($mail) => $mail->hasTo($owner->email));
});

test('remove refuses an organizer that is not waiting for review', function (string $status) {
    $organizer = Organizer::factory()->create(['status' => $status]);

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/approve/organizers/{$organizer->slug}/remove", ['reason' => 'Junk'])
        ->assertStatus(422);

    expect(Organizer::find($organizer->id))->not->toBeNull();
    Mail::assertNothingQueued();
})->with(['p', 'n', 'd']);

test('remove refuses an organizer with a live event', function (string $status) {
    $organizer = Organizer::factory()->create(['status' => 'r']);
    $event = Event::factory()->create(['organizer_id' => $organizer->id, 'status' => $status]);

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/approve/organizers/{$organizer->slug}/remove", ['reason' => 'Junk'])
        ->assertStatus(422);

    expect(Organizer::find($organizer->id))->not->toBeNull()
        ->and(Event::find($event->id))->not->toBeNull();
})->with(['p', 'e']);

test('remove refuses an organizer that makes or keeps a show run', function (string $column) {
    $organizer = Organizer::factory()->create(['status' => 'r']);
    \App\Models\Project::factory()->create([$column => $organizer->id]);

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/approve/organizers/{$organizer->slug}/remove", ['reason' => 'Junk'])
        ->assertStatus(422);

    expect(Organizer::find($organizer->id))->not->toBeNull();
})->with(['organizer_id', 'editor_organizer_id']);

test('remove does not hold back for a festival the organizer kept: the page stays, staff\'s only', function () {
    $organizer = Organizer::factory()->create(['status' => 'r']);
    $festival = \App\Models\EventCollection::factory()->create(['editor_organizer_id' => $organizer->id]);

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/approve/organizers/{$organizer->slug}/remove", ['reason' => 'Junk'])
        ->assertOk();

    expect(Organizer::find($organizer->id))->toBeNull()
        ->and($festival->fresh())->not->toBeNull()
        ->and($festival->fresh()->editor_organizer_id)->toBeNull();
});

test('remove requires a reason', function () {
    $organizer = Organizer::factory()->create(['status' => 'r']);

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/approve/organizers/{$organizer->slug}/remove", [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['reason']);

    expect(Organizer::find($organizer->id))->not->toBeNull();
});

test('remove does not email when the moderator removes their own organizer', function () {
    $organizer = Organizer::factory()->create(['user_id' => $this->moderator->id, 'status' => 'r']);

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/approve/organizers/{$organizer->slug}/remove", ['reason' => 'test'])
        ->assertOk();

    expect(Organizer::find($organizer->id))->toBeNull()
        ->and(\App\Models\Messaging\Message::count())->toBe(0);
    Mail::assertNothingQueued();
});

test('remove is denied to non-moderators', function () {
    $user = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['user_id' => $user->id, 'status' => 'r']);

    $this->actingAs($user)
        ->postJson("/api/admin/approve/organizers/{$organizer->slug}/remove", ['reason' => 'no'])
        ->assertStatus(403);

    expect(Organizer::find($organizer->id))->not->toBeNull();
});

// ----- moveEvents() -----

test('moveEvents moves all source events to destination', function () {
    $source = Organizer::factory()->create();
    $destination = Organizer::factory()->create();
    Event::factory()->count(3)->create(['organizer_id' => $source->id]);
    Event::factory()->count(1)->create(['organizer_id' => $destination->id]);

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/manage/organizers/{$source->slug}/move-events", [
            'destination_organizer_id' => $destination->id,
        ])
        ->assertOk()
        ->assertJsonPath('moved_count', 3);

    expect(Event::where('organizer_id', $source->id)->count())->toBe(0);
    expect(Event::where('organizer_id', $destination->id)->count())->toBe(4);
});

test('moveEvents hands the festivals the source keeps to the destination, deleted ones too, and leaves others alone', function () {
    $source = Organizer::factory()->create();
    $destination = Organizer::factory()->create();
    $kept = \App\Models\EventCollection::factory()->create(['editor_organizer_id' => $source->id]);
    $trashed = \App\Models\EventCollection::factory()->create(['editor_organizer_id' => $source->id]);
    $trashed->delete();
    $someoneElses = \App\Models\EventCollection::factory()->create();

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/manage/organizers/{$source->slug}/move-events", [
            'destination_organizer_id' => $destination->id,
        ])
        ->assertOk();

    expect($kept->fresh()->editor_organizer_id)->toBe($destination->id)
        ->and(\App\Models\EventCollection::withTrashed()->find($trashed->id)->editor_organizer_id)->toBe($destination->id)
        ->and($someoneElses->fresh()->editor_organizer_id)->not->toBe($destination->id);
});

test('moveEvents with swap_slug renames source to -old and destination to clean slug', function () {
    // Note: Organizer model auto-generates slugs from name on create. Using the
    // same name twice gives "the-music-center" and "the-music-center-1".
    $source = Organizer::factory()->create(['name' => 'The Music Center']);
    $destination = Organizer::factory()->create(['name' => 'The Music Center']);
    expect($source->slug)->toBe('the-music-center');
    expect($destination->slug)->toBe('the-music-center-1');

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/manage/organizers/{$source->slug}/move-events", [
            'destination_organizer_id' => $destination->id,
            'swap_slug' => true,
        ])
        ->assertOk();

    expect($source->fresh()->slug)->toBe('the-music-center-old');
    expect($destination->fresh()->slug)->toBe('the-music-center');
});

test('moveEvents picks -old-2 when -old is already taken', function () {
    $source = Organizer::factory()->create(['name' => 'Venue']);
    $destination = Organizer::factory()->create(['name' => 'Venue']);
    // Pre-existing "venue-old" — update slug post-create since the model's
    // creating hook auto-generates it.
    $taken = Organizer::factory()->create(['name' => 'Some Other Name']);
    $taken->slug = 'venue-old';
    $taken->saveQuietly();

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/manage/organizers/{$source->slug}/move-events", [
            'destination_organizer_id' => $destination->id,
            'swap_slug' => true,
        ])
        ->assertOk();

    expect($source->fresh()->slug)->toBe('venue-old-2');
    expect($destination->fresh()->slug)->toBe('venue');
});

test('moveEvents leaves slugs alone when swap_slug is false', function () {
    $source = Organizer::factory()->create(['name' => 'Source Org']);
    $destination = Organizer::factory()->create(['name' => 'Destination Org']);
    $originalSourceSlug = $source->slug;
    $originalDestSlug = $destination->slug;

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/manage/organizers/{$source->slug}/move-events", [
            'destination_organizer_id' => $destination->id,
        ])
        ->assertOk();

    expect($source->fresh()->slug)->toBe($originalSourceSlug);
    expect($destination->fresh()->slug)->toBe($originalDestSlug);
});

test('moveEvents refuses to move to the same organizer', function () {
    $organizer = Organizer::factory()->create();

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/manage/organizers/{$organizer->slug}/move-events", [
            'destination_organizer_id' => $organizer->id,
        ])
        ->assertStatus(422);
});

test('moveEvents requires a valid destination', function () {
    $source = Organizer::factory()->create();

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/manage/organizers/{$source->slug}/move-events", [
            'destination_organizer_id' => 99999,
        ])
        ->assertStatus(422);
});

test('moveEvents emails the source owner when admin is not the owner', function () {
    $owner = User::factory()->create();
    $source = Organizer::factory()->create(['user_id' => $owner->id]);
    $destination = Organizer::factory()->create();
    Event::factory()->count(2)->create(['organizer_id' => $source->id]);

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/manage/organizers/{$source->slug}/move-events", [
            'destination_organizer_id' => $destination->id,
        ])
        ->assertOk();

    Mail::assertQueued(Comments::class, fn ($m) => $m->hasTo($owner->email));
});

test('moveEvents does NOT email when moderator is the source owner', function () {
    $source = Organizer::factory()->create(['user_id' => $this->moderator->id]);
    $destination = Organizer::factory()->create();
    Event::factory()->create(['organizer_id' => $source->id]);

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/manage/organizers/{$source->slug}/move-events", [
            'destination_organizer_id' => $destination->id,
        ])
        ->assertOk();

    Mail::assertNothingQueued();
});

test('moveEvents is denied to non-moderators', function () {
    $user = User::factory()->create(['type' => 'u']);
    $source = Organizer::factory()->create();
    $destination = Organizer::factory()->create();

    $this->actingAs($user)
        ->postJson("/api/admin/manage/organizers/{$source->slug}/move-events", [
            'destination_organizer_id' => $destination->id,
        ])
        ->assertStatus(403);
});

// ----- update(): members and ownership -----

test('remove_member refuses to remove the owner, who would keep access through ownership', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'p']);

    $this->actingAs($this->moderator)
        ->patchJson("/api/admin/manage/organizers/{$organizer->slug}", ['action' => 'remove_member', 'user_id' => $owner->id])
        ->assertStatus(422);

    expect($organizer->fresh()->user_id)->toBe($owner->id)
        ->and($organizer->users()->whereKey($owner->id)->exists())->toBeTrue();
});

test('remove_member takes a regular member off the team and away from edit access', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'p']);
    $member = User::factory()->create(['type' => 'u', 'current_team_id' => $organizer->id]);
    $organizer->users()->attach($member->id, ['role' => 'moderator']);

    $this->actingAs($this->moderator)
        ->patchJson("/api/admin/manage/organizers/{$organizer->slug}", ['action' => 'remove_member', 'user_id' => $member->id])
        ->assertOk();

    expect($member->fresh()->can('edit', $organizer->fresh()))->toBeFalse()
        ->and($member->fresh()->current_team_id)->toBeNull();
});

test('update_owner hands over ownership, so the old owner can then be removed for good', function () {
    // The Palace Theater case: the old contact must lose access, the new one
    // must have it.
    $oldOwner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['user_id' => $oldOwner->id, 'status' => 'p']);
    $newOwner = User::factory()->create(['type' => 'g']);

    $this->actingAs($this->moderator)
        ->patchJson("/api/admin/manage/organizers/{$organizer->slug}", ['action' => 'update_owner', 'user_id' => $newOwner->id])
        ->assertOk();

    $organizer->refresh();
    expect($organizer->user_id)->toBe($newOwner->id)
        ->and($organizer->users()->whereKey($newOwner->id)->first()->membership->role)->toBe('owner')
        ->and($organizer->users()->whereKey($oldOwner->id)->first()->membership->role)->toBe('moderator')
        ->and($newOwner->fresh()->current_team_id)->toBe($organizer->id);

    $this->actingAs($this->moderator)
        ->patchJson("/api/admin/manage/organizers/{$organizer->slug}", ['action' => 'remove_member', 'user_id' => $oldOwner->id])
        ->assertOk();

    expect($oldOwner->fresh()->can('edit', $organizer->fresh()))->toBeFalse()
        ->and($newOwner->fresh()->can('edit', $organizer->fresh()))->toBeTrue();
});

test('update_owner works when the old owner had no member row at all', function () {
    $oldOwner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['user_id' => $oldOwner->id, 'status' => 'p']);
    // The factory adds the owner as a member; production org 1494 had none.
    $organizer->users()->detach($oldOwner->id);
    $newOwner = User::factory()->create(['type' => 'u']);
    $organizer->users()->attach($newOwner->id, ['role' => 'moderator']);

    $this->actingAs($this->moderator)
        ->patchJson("/api/admin/manage/organizers/{$organizer->slug}", ['action' => 'update_owner', 'user_id' => $newOwner->id])
        ->assertOk();

    expect($oldOwner->fresh()->can('edit', $organizer->fresh()))->toBeFalse()
        ->and($organizer->users()->whereKey($newOwner->id)->first()->membership->role)->toBe('owner');
});

test('update_owner with the current owner repairs a missing membership', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'p']);
    $organizer->users()->detach($owner->id);

    $this->actingAs($this->moderator)
        ->patchJson("/api/admin/manage/organizers/{$organizer->slug}", ['action' => 'update_owner', 'user_id' => $owner->id])
        ->assertOk();

    expect($organizer->users()->whereKey($owner->id)->first()?->membership->role)->toBe('owner');
});
