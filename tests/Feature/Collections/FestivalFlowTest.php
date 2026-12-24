<?php

use App\Mail\Comments;
use App\Models\AuditLog;
use App\Models\EventCollection;
use App\Models\Messaging\Message;
use App\Models\Organizer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

// Festivals the way venues work: an admin invites an organizer (the MCP tool
// allow-festivals; nothing on the site does it), its team finds Festivals in
// the menu and adds a page on /hosting/festivals, which waits in the approval
// queue until a moderator approves it. An admin's page is published at once.

/** An organizer and a member of its team; invited to make festival pages unless told otherwise. */
function invitedTeam(bool $invited = true, string $name = 'Kick and Push'): array
{
    $organizer = Organizer::factory()->create(['status' => 'p', 'name' => $name]);
    if ($invited) {
        $organizer->forceFill(['can_create_festivals' => true])->saveQuietly();
    }
    $member = User::factory()->create(['type' => 'u']);
    $organizer->users()->attach($member->id, ['role' => 'member']);

    return [$organizer, $member];
}

/** A festival waiting in the queue, kept by this team, with a published show in it. */
function waitingFestival(Organizer $team, string $slug = 'kick-and-push'): EventCollection
{
    $festival = EventCollection::factory()->create(['name' => 'Kick and Push Festival', 'slug' => $slug, 'editor_organizer_id' => $team->id, 'status' => EventCollection::STATUS_REVIEW]);
    $edition = $festival->editions()->create(['name' => '2027']);
    $festival->update(['current_edition_id' => $edition->id]);
    $edition->events()->attach(publishedListing('A Show', 'Kingston')->id, ['position' => 1]);

    return $festival->fresh();
}

/** Back to a visitor after actingAs(): the guards forget who was signed in (nothing was written to the session). */
function asGuestAgain(): void
{
    app('auth')->forgetGuards();
}

/** The rows the Festivals page was rendered with. */
function festivalRows($response): Illuminate\Support\Collection
{
    return collect($response->viewData('festivals')->items());
}

beforeEach(function () {
    Mail::fake();
    $this->admin = User::factory()->create(['type' => 'a']);
});

// ----- the menu -----

test('the menu flag is on for the team of an invited organizer or of one that keeps a festival, and off for everyone else', function () {
    [$invited, $member] = invitedTeam();
    [, $outsider] = invitedTeam(false, 'Not Invited');
    $keeperTeam = Organizer::factory()->create(['status' => 'p']);
    $kept = EventCollection::factory()->create(['editor_organizer_id' => $keeperTeam->id]);
    $keeper = User::factory()->create(['type' => 'u']);
    $keeperTeam->users()->attach($keeper->id, ['role' => 'member']);

    expect($member->forClientSide()['festivals'])->toBeTrue()
        ->and($keeper->forClientSide()['festivals'])->toBeTrue()
        ->and($outsider->forClientSide()['festivals'])->toBeFalse()
        ->and(User::factory()->create(['type' => 'u'])->forClientSide()['festivals'])->toBeFalse();

    // The owner of an invited organizer counts even without a team row of their own (older rows).
    $owner = $invited->owner;
    DB::table('organizer_user')->where('organizer_id', $invited->id)->where('user_id', $owner->id)->delete();
    expect($owner->fresh()->forClientSide()['festivals'])->toBeTrue();

    // A deleted festival no longer keeps the link on, and the invitation taken back takes it away.
    $kept->delete();
    $invited->forceFill(['can_create_festivals' => false])->saveQuietly();
    expect($keeper->fresh()->forClientSide()['festivals'])->toBeFalse()
        ->and($member->fresh()->forClientSide()['festivals'])->toBeFalse();

    // It reaches the page as window.Laravel.user.festivals.
    $invited->forceFill(['can_create_festivals' => true])->saveQuietly();
    $this->actingAs($member)->get('/hosting/festivals')->assertOk()->assertSee('"festivals":true', false);
});

// ----- the Festivals page -----

test('the Festivals page lists the pages your organizers keep, every page for an admin, and nothing for a stranger', function () {
    [$team, $member] = invitedTeam();
    EventCollection::factory()->create(['name' => 'Our Fest', 'editor_organizer_id' => $team->id]);
    EventCollection::factory()->create(['name' => 'Their Fest']);

    $this->get('/hosting/festivals')->assertRedirect();

    $this->actingAs($member)->get('/hosting/festivals')->assertOk()->assertViewIs('collections.index')
        ->assertSee('Our Fest')->assertDontSee('Their Fest')->assertSee('data-add-festival', false);

    $this->actingAs($this->admin)->get('/hosting/festivals')->assertOk()
        ->assertSee('Our Fest')->assertSee('Their Fest')->assertSee('data-add-festival', false);

    // Not invited and keeping nothing: an empty page, no Add button, and why.
    $this->actingAs(User::factory()->create(['type' => 'u']))->get('/hosting/festivals')->assertOk()
        ->assertDontSee('Our Fest')->assertDontSee('data-add-festival', false)->assertSee('by invitation');

    // A moderator is not invited either (admins are).
    $this->actingAs(staffModerator())->get('/hosting/festivals')->assertOk()->assertDontSee('data-add-festival', false);
});

// ----- adding one -----

test('an invited team adds a festival, which waits for a moderator: its editor works, it is in the queue with a count, and its page is a preview', function () {
    [$team, $member] = invitedTeam();

    $this->actingAs($member)->get('/hosting/festivals/new')->assertOk()->assertViewIs('collections.create')->assertSee('Kick and Push');

    $this->postJson('/hosting/festivals', ['name' => ' Kick and Push Festival ', 'organizer_id' => $team->id])
        ->assertCreated()
        ->assertJsonPath('collection.name', 'Kick and Push Festival')
        ->assertJsonPath('collection.status', 'r')
        ->assertJsonPath('collection.slug', 'kick-and-push-festival')
        ->assertJsonPath('collection.editor', 'Kick and Push')
        ->assertJsonPath('collection.public', false)
        ->assertJsonPath('collection.open_url', '/hosting/festival/kick-and-push-festival/edit');

    $festival = EventCollection::where('slug', 'kick-and-push-festival')->sole();

    expect($festival->editor_organizer_id)->toBe($team->id)
        ->and($festival->created_by)->toBe($member->id)
        ->and(AuditLog::where('action', 'collection.created')->where('subject_id', $festival->id)->value('details'))->toMatchArray(['status' => 'r']);

    // The editor works while it waits, says so, and shows the keeper no admin settings.
    $editor = $this->get('/hosting/festival/kick-and-push-festival/edit')->assertOk()->viewData('pageCollection');
    expect($editor['status'])->toBe('r')
        ->and($editor['status_note'])->toContain('Waiting for a moderator')
        ->and($editor['manage'])->toBeFalse();
    $this->postJson('/hosting/festival/kick-and-push-festival', ['name' => 'Kick & Push Festival'])->assertOk()->assertJsonPath('status', 'r');
    $edition = $festival->editions()->create(['name' => '2027']);
    $edition->events()->attach(publishedListing('A Show', 'Kingston')->id, ['position' => 1]);

    // The keeper previews it; the Festivals page says it waits.
    $this->get('/festival/kick-and-push-festival')->assertOk()->assertSee('Preview')->assertSee('moderator approves');
    expect(festivalRows($this->get('/hosting/festivals')->assertOk())->firstWhere('slug', 'kick-and-push-festival'))
        ->toMatchArray(['status' => 'r', 'public' => false, 'submit_url' => null]);

    // In the queue, counted, with what a moderator needs to see.
    $this->actingAs($this->admin)->getJson('/api/admin/approval-counts')->assertOk()->assertJsonPath('collections', 1);
    $this->getJson('/api/admin/approve/collections')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', 'kick-and-push-festival')
        ->assertJsonPath('data.0.editor.id', $team->id);
    $this->getJson('/api/admin/collections/kick-and-push-festival')->assertOk()
        ->assertJsonPath('kept_by.organizer.name', 'Kick and Push')
        ->assertJsonPath('kept_by.user.email', $team->owner->email)
        ->assertJsonPath('created_by.email', $member->email)
        ->assertJsonPath('editions.0.published_shows', 1)
        ->assertJsonPath('edit_url', '/hosting/festival/kick-and-push-festival/edit');
});

test('a festival waiting for a moderator is a 404 to visitors even with a published show, and a preview to its keeper and staff', function () {
    [$team, $member] = invitedTeam();
    $festival = waitingFestival($team);

    $this->get('/festival/kick-and-push')->assertNotFound();
    expect($festival->isPublic())->toBeFalse()->and($festival->hasPublishedShow())->toBeTrue();
    expect($this->get('/sitemap.xml')->getContent())->not->toContain('/festival/kick-and-push');

    $this->actingAs(User::factory()->create(['type' => 'u']))->get('/festival/kick-and-push')->assertNotFound();
    $this->actingAs($member)->get('/festival/kick-and-push')->assertOk()->assertSee('Preview')->assertSee('noindex', false)->assertSee('A Show');
    $this->actingAs(staffModerator())->get('/festival/kick-and-push')->assertOk()->assertSee('Preview');
});

test('a team that was not invited gets 403 on Add a festival, as does an invited team naming an organizer that is not theirs or not invited, and a moderator', function () {
    [$team, $member] = invitedTeam();
    [$plain, $outsider] = invitedTeam(false, 'Not Invited');
    $alsoMine = Organizer::factory()->create(['status' => 'p', 'name' => 'Mine But Not Invited']);
    $alsoMine->users()->attach($member->id, ['role' => 'member']);

    $this->actingAs($outsider)->get('/hosting/festivals/new')->assertForbidden();
    $this->postJson('/hosting/festivals', ['name' => 'Sneaky Fest', 'organizer_id' => $plain->id])->assertForbidden();
    $this->postJson('/hosting/festivals', ['name' => 'Sneaky Fest', 'organizer_id' => $team->id])->assertForbidden();

    // Invited through one organizer: a page can only go under an invited organizer of theirs.
    $this->actingAs($member)->postJson('/hosting/festivals', ['name' => 'Sneaky Fest', 'organizer_id' => $plain->id])->assertForbidden();
    $this->postJson('/hosting/festivals', ['name' => 'Sneaky Fest', 'organizer_id' => $alsoMine->id])->assertForbidden();
    $this->postJson('/hosting/festivals', ['name' => 'Sneaky Fest', 'organizer_id' => 999999])->assertForbidden();
    $this->postJson('/hosting/festivals', ['name' => 'Sneaky Fest'])->assertStatus(422)->assertJsonValidationErrors('organizer_id');

    $this->actingAs(staffModerator())->get('/hosting/festivals/new')->assertForbidden();
    $this->postJson('/hosting/festivals', ['name' => 'Sneaky Fest', 'organizer_id' => $team->id])->assertForbidden();

    $this->actingAs(User::factory()->create(['type' => 'u']))->postJson('/hosting/festivals', ['name' => 'Sneaky Fest'])->assertForbidden();

    expect(EventCollection::count())->toBe(0);
});

test('an admin\'s festival is published at once, under any organizer but never none, and skips the queue', function () {
    $team = Organizer::factory()->create(['status' => 'p', 'name' => 'Any Company']);

    expect($this->actingAs($this->admin)->get('/hosting/festivals/new')->assertOk()->viewData('pageFestival'))->toMatchArray(['admin' => true, 'organizers' => []]);

    $this->postJson('/hosting/festivals', ['name' => 'Admin Fest', 'organizer_id' => $team->id])
        ->assertCreated()->assertJsonPath('collection.status', 'p')->assertJsonPath('collection.editor', 'Any Company');
    $this->postJson('/hosting/festivals', ['name' => 'Staff Fest'])->assertStatus(422)->assertJsonValidationErrors('organizer_id');
    $this->postJson('/hosting/festivals', ['name' => 'Lost Fest', 'organizer_id' => 999999])->assertStatus(422)->assertJsonValidationErrors('organizer_id');

    $festival = EventCollection::where('slug', 'admin-fest')->sole();
    expect($festival->isApproved())->toBeTrue()->and(EventCollection::pending()->count())->toBe(0);
    $this->getJson('/api/admin/approval-counts')->assertOk()->assertJsonPath('collections', 0);

    // Public as soon as a published show is in it (the old rule holds).
    $festival->editions()->create(['name' => '2027'])->events()->attach(publishedListing('A Show', 'Kingston')->id, ['position' => 1]);
    asGuestAgain();
    $this->get('/festival/admin-fest')->assertOk()->assertDontSee('Preview');
});

// ----- the queue -----

test('approved, a waiting festival opens to visitors, and its team is told', function () {
    [$team, $member] = invitedTeam();
    $festival = waitingFestival($team);

    $this->get('/festival/kick-and-push')->assertNotFound();

    $this->actingAs($this->admin)->postJson('/api/admin/approve/collections/kick-and-push/approve')
        ->assertOk()->assertJsonPath('collection.status', 'p');

    expect($festival->fresh()->status)->toBe('p')
        ->and($festival->fresh()->isPublic())->toBeTrue()
        ->and(AuditLog::where('action', 'collection.approved')->where('subject_id', $festival->id)->exists())->toBeTrue()
        ->and(Message::latest('id')->value('message'))->toContain('has been approved');
    Mail::assertQueued(Comments::class, fn ($mail) => $mail->hasTo($team->owner->email));

    $this->getJson('/api/admin/approval-counts')->assertJsonPath('collections', 0);
    $this->getJson('/api/admin/approve/collections')->assertOk()->assertJsonCount(0, 'data');
    // Approving again changes nothing.
    $this->postJson('/api/admin/approve/collections/kick-and-push/approve')->assertStatus(422);

    asGuestAgain();
    $this->get('/festival/kick-and-push')->assertOk()->assertDontSee('Preview')->assertSee('A Show');
    expect($this->get('/sitemap.xml')->getContent())->toContain('/festival/kick-and-push');

    // A moderator can approve too; a plain user cannot reach the queue.
    $other = waitingFestival($team, 'second-fest');
    $this->actingAs(staffModerator())->postJson('/api/admin/approve/collections/second-fest/approve')->assertOk();
    expect($other->fresh()->status)->toBe('p');
    $this->actingAs($member)->postJson('/api/admin/approve/collections/second-fest/approve')->assertForbidden();
});

test('sent back with a reason, a festival stays hidden, its team is told why, the Festivals page shows the reason, and the keeper can send it again', function () {
    [$team, $member] = invitedTeam();
    $festival = waitingFestival($team);

    $this->actingAs($this->admin)->postJson('/api/admin/approve/collections/kick-and-push/reject', [])->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->postJson('/api/admin/approve/collections/kick-and-push/reject', ['reason' => 'This is one show, not a festival.'])
        ->assertOk()->assertJsonPath('collection.status', 'n');

    expect($festival->fresh()->status)->toBe('n')
        ->and($festival->fresh()->rejectionReason())->toBe('This is one show, not a festival.')
        ->and(Message::latest('id')->value('message'))->toContain('Reason: This is one show, not a festival.')
        ->and(EventCollection::pending()->count())->toBe(0);
    Mail::assertQueued(Comments::class, fn ($mail) => $mail->hasTo($team->owner->email));

    // Still hidden from visitors; the keeper sees the reason on their Festivals page and in the editor.
    asGuestAgain();
    $this->get('/festival/kick-and-push')->assertNotFound();

    $page = $this->actingAs($member)->get('/hosting/festivals')->assertOk()->assertSee('This is one show, not a festival.');
    expect(festivalRows($page)->firstWhere('slug', 'kick-and-push'))
        ->toMatchArray(['status' => 'n', 'reason' => 'This is one show, not a festival.', 'submit_url' => '/hosting/festival/kick-and-push/submit']);
    $editor = $this->get('/hosting/festival/kick-and-push/edit')->assertOk()->viewData('pageCollection');
    expect($editor['status_note'])->toContain('Sent back by a moderator')->and($editor['rejection_reason'])->toBe('This is one show, not a festival.');

    // Changed, it goes to the moderators again; only a page that was sent back can.
    $this->postJson('/hosting/festival/kick-and-push/submit')->assertOk()->assertJsonPath('status', 'r');
    $this->postJson('/hosting/festival/kick-and-push/submit')->assertStatus(422);
    expect(AuditLog::where('action', 'collection.submitted')->where('subject_id', $festival->id)->exists())->toBeTrue()
        ->and(EventCollection::pending()->count())->toBe(1);

    // A stranger cannot send it.
    $this->actingAs(User::factory()->create(['type' => 'u']))->postJson('/hosting/festival/kick-and-push/submit')->assertForbidden();

    // Sent back once more, a moderator can still approve it from there; an approved page cannot be sent back.
    $this->actingAs($this->admin)->postJson('/api/admin/approve/collections/kick-and-push/reject', ['reason' => 'Still not.'])->assertOk();
    $this->postJson('/api/admin/approve/collections/kick-and-push/approve')->assertOk();
    $this->postJson('/api/admin/approve/collections/kick-and-push/reject', ['reason' => 'Too late.'])->assertStatus(422);
    expect($festival->fresh()->status)->toBe('p');
});

test('a moderator sending back a page nobody keeps, or their own team\'s, tells nobody and does not fail', function () {
    $orphan = EventCollection::factory()->create(['slug' => 'orphan', 'editor_organizer_id' => null, 'status' => 'r']);
    $moderator = staffModerator();
    $own = EventCollection::factory()->create(['slug' => 'own', 'editor_organizer_id' => Organizer::factory()->create(['user_id' => $moderator->id])->id, 'status' => 'r']);

    $this->actingAs($moderator)->postJson('/api/admin/approve/collections/orphan/reject', ['reason' => 'x'])->assertOk();
    $this->postJson('/api/admin/approve/collections/own/reject', ['reason' => 'x'])->assertOk();

    expect($orphan->fresh()->status)->toBe('n')->and($own->fresh()->status)->toBe('n')->and(Message::count())->toBe(0);
    Mail::assertNothingQueued();
});

// ----- the invitation -----

test('an invitation taken back stops new pages but leaves the ones the team keeps, and their editor', function () {
    [$team, $member] = invitedTeam();
    $festival = EventCollection::factory()->create(['slug' => 'kept', 'editor_organizer_id' => $team->id]);

    $team->forceFill(['can_create_festivals' => false])->saveQuietly();

    $this->actingAs($member)->postJson('/hosting/festivals', ['name' => 'Another', 'organizer_id' => $team->id])->assertForbidden();
    $page = $this->get('/hosting/festivals')->assertOk()->assertDontSee('data-add-festival', false);
    expect(festivalRows($page)->pluck('slug')->all())->toBe(['kept']);
    $this->get('/hosting/festival/kept/edit')->assertOk();
    expect($member->fresh()->forClientSide()['festivals'])->toBeTrue();
});

test('an owner with no organizer_user row can open and resubmit the festival they made', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $team = Organizer::factory()->create(['status' => 'p', 'user_id' => $owner->id]);
    DB::table('organizer_user')->where('organizer_id', $team->id)->delete();
    EventCollection::factory()->create(['slug' => 'old-owner', 'editor_organizer_id' => $team->id, 'status' => 'n']);

    $this->actingAs($owner->fresh())->get('/hosting/'.EventCollection::PATHS['festival'].'/old-owner/edit')->assertOk();
    $this->postJson('/hosting/'.EventCollection::PATHS['festival'].'/old-owner/submit')->assertOk()->assertJsonPath('status', 'r');

    // Nobody else's editor opened up with it.
    $this->actingAs(User::factory()->create(['type' => 'u']))->get('/hosting/'.EventCollection::PATHS['festival'].'/old-owner/edit')->assertForbidden();
});

test('a resubmission never undoes an approval that landed first', function () {
    $festival = EventCollection::factory()->create(['status' => 'n']);
    $stale = $festival->fresh();
    $festival->update(['status' => 'p']);

    expect(fn () => app(App\Http\Controllers\Creation\HostCollectionController::class)->submit(request(), $stale))
        ->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect($festival->fresh()->status)->toBe('p');
});

test('the phone menu has Festivals for an invited team and admins, and for nobody else', function () {
    $owner = User::factory()->create(['type' => 'u']);
    Organizer::factory()->create(['status' => 'p', 'user_id' => $owner->id])->forceFill(['can_create_festivals' => true])->saveQuietly();

    $this->withoutVite();
    $this->actingAs($owner->fresh())->get('/menu')->assertOk()->assertSee('href="/hosting/festivals"', false);
    $this->actingAs($this->admin)->get('/menu')->assertOk()->assertSee('href="/hosting/festivals"', false);
    $this->actingAs(User::factory()->create(['type' => 'u']))->get('/menu')->assertOk()->assertDontSee('href="/hosting/festivals"', false);
});
