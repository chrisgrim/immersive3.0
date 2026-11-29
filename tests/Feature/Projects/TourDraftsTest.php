<?php

use App\Actions\Projects\RequestLink;
use App\Mcp\Tools\UpdateEvent;
use App\Models\Event;
use App\Models\Organizer;
use App\Models\Project;
use App\Models\ProjectLinkRequest;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

// A whole tour put in at once: every stop asks to join the first while it is
// still a draft or in review, and they become one show when it is approved.

beforeEach(function () {
    Storage::fake('digitalocean');
    Mail::fake();
    $this->moderator = staffModerator();
});

/** A stop of the tour sitting in the queue, not live yet. */
function tourStop(string $city, ?Organizer $organizer = null, string $status = 'r'): Event
{
    return publishedListing('Flushment Day', $city, ['status' => $status, 'published_at' => null], $organizer);
}

function approveStop(Event $event, ?array $link = null)
{
    return test()->actingAs(test()->moderator)
        ->postJson("/api/admin/approve/events/{$event->slug}/approve", $link ? ['link' => $link] : []);
}

test('a stop can ask to join a first stop that is still in review', function () {
    $first = tourStop('Chicago');
    $next = tourStop('Boston', $first->organizer, 'd');

    $request = app(RequestLink::class)->handle($next, $first, $first->organizer->owner);

    expect($request->source_event_id)->toBe($first->id)->and($request->isPending())->toBeTrue();
});

test('someone else\'s draft cannot be named', function () {
    $first = tourStop('Chicago');
    $next = tourStop('Boston', null, 'd');

    expect(fn () => app(RequestLink::class)->handle($next, $first, $next->organizer->owner))
        ->toThrow(Illuminate\Validation\ValidationException::class, RequestLink::UNAVAILABLE);
});

test('a later stop approved first waits, and joins when the first stop is approved', function () {
    $first = tourStop('Chicago');
    $boston = tourStop('Boston', $first->organizer);
    $rome = tourStop('Rome', $first->organizer);
    app(RequestLink::class)->handle($boston, $first, $first->organizer->owner);
    app(RequestLink::class)->handle($rome, $first, $first->organizer->owner);

    approveStop($boston, ['action' => 'confirm'])->assertOk();
    approveStop($rome, ['action' => 'confirm'])->assertOk();

    expect($boston->fresh()->status)->toBe('p')
        ->and($boston->fresh()->isLinked())->toBeFalse()
        ->and(Project::count())->toBe(0)
        ->and(ProjectLinkRequest::pending()->count())->toBe(2);

    approveStop($first)->assertOk();

    $project = Project::sole();

    expect($first->fresh()->project_id)->toBe($project->id)
        ->and($boston->fresh()->project_id)->toBe($project->id)
        ->and($rome->fresh()->project_id)->toBe($project->id)
        ->and(ProjectLinkRequest::pending()->count())->toBe(0);
});

test('the first stop approved first: the others join as they are approved, as before', function () {
    $first = tourStop('Chicago');
    $boston = tourStop('Boston', $first->organizer);
    app(RequestLink::class)->handle($boston, $first, $first->organizer->owner);

    approveStop($first)->assertOk();
    expect(Project::count())->toBe(0);

    approveStop($boston, ['action' => 'confirm'])->assertOk();

    expect(Project::sole()->id)->toBe($boston->fresh()->project_id)
        ->and($first->fresh()->project_id)->toBe($boston->fresh()->project_id);
});

test('a stop turned down in review does not join later', function () {
    $first = tourStop('Chicago');
    $boston = tourStop('Boston', $first->organizer);
    app(RequestLink::class)->handle($boston, $first, $first->organizer->owner);

    approveStop($boston, ['action' => 'reject'])->assertOk();
    approveStop($first)->assertOk();

    expect($boston->fresh()->isLinked())->toBeFalse()->and(Project::count())->toBe(0);
});

test('who made the show is set when the first stop is approved, not before', function () {
    $first = tourStop('Chicago');
    $boston = tourStop('Boston', $first->organizer);
    app(RequestLink::class)->handle($boston, $first, $first->organizer->owner);
    $maker = Organizer::factory()->create(['status' => 'p']);

    approveStop($boston, ['action' => 'confirm', 'organizer_id' => $maker->id])->assertStatus(422);

    expect($boston->fresh()->status)->toBe('r');
});

test('a copy of a draft asks to join it, and a copy of that copy asks to join the first too', function () {
    $first = tourStop('Chicago', null, 'd');
    $this->actingAs($first->organizer->owner);

    $second = $first->duplicate();
    $third = $second->fresh()->duplicate();

    expect($second->pendingLinkRequest()->source_event_id)->toBe($first->id)
        ->and($third->pendingLinkRequest()->source_event_id)->toBe($first->id);
});

test('a waiting stop is not sent to the moderators at 72 hours', function () {
    $first = tourStop('Chicago');
    $boston = tourStop('Boston', $first->organizer);
    app(RequestLink::class)->handle($boston, $first, $first->organizer->owner);
    approveStop($boston)->assertOk();

    $this->travel(4)->days();
    $this->artisan('ei:escalate-link-requests')->assertOk();

    expect(ProjectLinkRequest::sole()->escalated_at)->toBeNull();
});

test('over MCP a moderator can file a stop in review under a first stop in review', function () {
    $first = tourStop('Chicago');
    $boston = tourStop('Boston', $first->organizer);

    viaToken($this->moderator, ['mcp:use', 'mcp:moderate'])
        ->tool(UpdateEvent::class, ['event_slug' => $boston->slug, 'source_event_id' => $first->id])
        ->assertOk();

    expect(ProjectLinkRequest::sole()->source_event_id)->toBe($first->id);
});

test('re-approving a listing never joins another company\'s request to it', function () {
    $first = tourStop('Chicago');
    approveStop($first)->assertOk();
    $stranger = publishedListing('Other Show', 'Rome');
    app(RequestLink::class)->handle($stranger, $first->fresh(), $stranger->organizer->owner);

    $first->fresh()->update(['status' => 'r']);
    approveStop($first->fresh())->assertOk();

    expect($stranger->fresh()->isLinked())->toBeFalse()
        ->and(ProjectLinkRequest::sole()->isPending())->toBeTrue()
        ->and(Project::count())->toBe(0);
});

test('a stop waiting on a first stop that is turned down goes to the moderators', function () {
    $first = tourStop('Chicago');
    $boston = tourStop('Boston', $first->organizer);
    app(RequestLink::class)->handle($boston, $first, $first->organizer->owner);
    approveStop($boston)->assertOk();
    $first->update(['status' => 'n']);

    approveStop($boston->fresh(), ['action' => 'confirm']);
    $this->travel(4)->days();
    $this->artisan('ei:escalate-link-requests')->assertOk();

    expect(ProjectLinkRequest::sole()->escalated_at)->not->toBeNull();
});

test('a stop asking to join another keeps those waiting on it together', function () {
    $c = tourStop('Chicago');
    $a = tourStop('Boston', $c->organizer);
    $b = tourStop('Rome', $c->organizer);
    $owner = $c->organizer->owner;
    app(RequestLink::class)->handle($b, $a, $owner);
    app(RequestLink::class)->handle($a, $c, $owner);

    approveStop($a, ['action' => 'confirm'])->assertOk();
    approveStop($b, ['action' => 'confirm'])->assertOk();
    approveStop($c)->assertOk();

    $project = Project::sole();
    expect([$a->fresh()->project_id, $b->fresh()->project_id, $c->fresh()->project_id])->each->toBe($project->id);
});

test('a first stop made live by the status edit brings its stops too', function () {
    $first = tourStop('Chicago');
    $boston = tourStop('Boston', $first->organizer);
    app(RequestLink::class)->handle($boston, $first, $first->organizer->owner);
    approveStop($boston, ['action' => 'confirm'])->assertOk();

    $this->actingAs($this->moderator)->patchJson("/api/admin/manage/events/{$first->id}", ['status' => 'p'])->assertOk();

    expect($boston->fresh()->isLinked())->toBeTrue();
});

test('a first stop approved into an existing show brings its stops into that show', function () {
    $first = tourStop('Chicago');
    $boston = tourStop('Boston', $first->organizer);
    app(RequestLink::class)->handle($boston, $first, $first->organizer->owner);
    approveStop($boston, ['action' => 'confirm'])->assertOk();
    $project = publicProject(['organizer_id' => $first->organizer_id]);

    approveStop($first, ['action' => 'change', 'project_id' => $project->id])->assertOk();

    expect($first->fresh()->project_id)->toBe($project->id)
        ->and($boston->fresh()->project_id)->toBe($project->id);
});

test('a draft part way through the steps can be a first stop', function () {
    $first = tourStop('Chicago', null, '3');
    $this->actingAs($first->organizer->owner);

    $copy = $first->duplicate();

    expect($copy->pendingLinkRequest()->source_event_id)->toBe($first->id);
});

test('a stop approved without confirming the link does not join by itself', function () {
    $first = tourStop('Chicago');
    $boston = tourStop('Boston', $first->organizer);
    app(RequestLink::class)->handle($boston, $first, $first->organizer->owner);

    approveStop($boston)->assertOk();
    approveStop($first)->assertOk();

    expect($boston->fresh()->isLinked())->toBeFalse()
        ->and(ProjectLinkRequest::sole()->isPending())->toBeTrue();
});

test('an embargoed first stop keeps its stops waiting until it is published', function () {
    $first = tourStop('Chicago');
    $first->update(['embargo_date' => now()->addDays(5)->format('Y-m-d H:i:s')]);
    $boston = tourStop('Boston', $first->organizer);
    app(RequestLink::class)->handle($boston, $first, $first->organizer->owner);
    approveStop($boston, ['action' => 'confirm'])->assertOk();

    approveStop($first->fresh())->assertOk();

    expect($first->fresh()->status)->toBe('e')
        ->and(Project::count())->toBe(0);

    $this->travel(4)->days();
    $this->artisan('ei:escalate-link-requests')->assertOk();
    expect(ProjectLinkRequest::sole()->escalated_at)->toBeNull();

    $this->travel(2)->days();
    // The cron runs with nobody signed in.
    app('auth')->forgetGuards();
    $this->artisan('ei:publish-embargoed')->assertOk();

    expect($first->fresh()->status)->toBe('p')
        ->and($boston->fresh()->project_id)->toBe(Project::sole()->id)
        ->and(App\Models\Messaging\Message::where('message', 'like', '%is now listed as part of%')->count())->toBeGreaterThan(0)
        ->and(auth()->check())->toBeFalse();
});

test('two stops cannot wait on each other', function () {
    $a = tourStop('Chicago', null, 'd');
    $b = tourStop('Boston', $a->organizer, 'd');
    $owner = $a->organizer->owner;
    app(RequestLink::class)->handle($b, $a, $owner);

    expect(fn () => app(RequestLink::class)->handle($a, $b, $owner))
        ->toThrow(Illuminate\Validation\ValidationException::class, 'cannot join itself');
});

test('an embargoed first stop approved before its stop keeps it waiting too', function () {
    $first = tourStop('Chicago');
    $first->update(['embargo_date' => now()->addDays(5)->format('Y-m-d H:i:s')]);
    $boston = tourStop('Boston', $first->organizer);
    app(RequestLink::class)->handle($boston, $first, $first->organizer->owner);

    approveStop($first->fresh())->assertOk();
    approveStop($boston, ['action' => 'confirm'])->assertOk();

    expect(Project::count())->toBe(0);

    $this->travel(6)->days();
    $this->artisan('ei:publish-embargoed')->assertOk();

    expect($boston->fresh()->project_id)->toBe(Project::sole()->id);
});

test('a middle stop that cannot join leaves the stops after it waiting, not split off', function () {
    $c = tourStop('Chicago');
    $a = tourStop('Boston', $c->organizer);
    $b = tourStop('Rome', $c->organizer);
    $owner = $c->organizer->owner;
    app(RequestLink::class)->handle($b, $a, $owner);
    app(RequestLink::class)->handle($a, $c, $owner);
    approveStop($a, ['action' => 'confirm'])->assertOk();
    approveStop($b, ['action' => 'confirm'])->assertOk();
    ProjectLinkRequest::where('event_id', $a->id)->update(['waiting_confirmed_by' => App\Models\User::factory()->create()->id]);

    approveStop($c)->assertOk();

    expect(Project::count())->toBe(0)
        ->and(ProjectLinkRequest::pending()->count())->toBe(2);
});

test('a rejected middle stop lets the stop after it go to the moderators', function () {
    $c = tourStop('Chicago');
    $a = tourStop('Boston', $c->organizer);
    $b = tourStop('Rome', $c->organizer);
    $owner = $c->organizer->owner;
    app(RequestLink::class)->handle($b, $a, $owner);
    app(RequestLink::class)->handle($a, $c, $owner);
    approveStop($a, ['action' => 'confirm'])->assertOk();
    approveStop($b, ['action' => 'confirm'])->assertOk();
    $a->fresh()->update(['status' => 'n']);

    $this->travel(4)->days();
    $this->artisan('ei:escalate-link-requests')->assertOk();

    expect(ProjectLinkRequest::where('event_id', $b->id)->sole()->escalated_at)->not->toBeNull();
});

test('a stop sent back to review is decided again, and joins when confirmed then', function () {
    $first = tourStop('Chicago');
    $boston = tourStop('Boston', $first->organizer);
    app(RequestLink::class)->handle($boston, $first, $first->organizer->owner);
    approveStop($boston, ['action' => 'confirm'])->assertOk();
    $boston->fresh()->update(['status' => 'r']);

    approveStop($first)->assertOk();
    expect($boston->fresh()->isLinked())->toBeFalse()
        ->and(ProjectLinkRequest::sole()->waiting_confirmed_at)->toBeNull();

    approveStop($boston->fresh(), ['action' => 'confirm'])->assertOk();

    expect($boston->fresh()->isLinked())->toBeTrue();
});

test('a first stop whose own request is undecided keeps its stops waiting', function () {
    $c = tourStop('Chicago');
    $a = tourStop('Boston', $c->organizer);
    $b = tourStop('Rome', $c->organizer);
    $owner = $c->organizer->owner;
    app(RequestLink::class)->handle($b, $a, $owner);
    approveStop($b, ['action' => 'confirm'])->assertOk();
    // Only now does A ask to join C (as over MCP, after duplicating).
    ProjectLinkRequest::create(['event_id' => $a->id, 'source_event_id' => $c->id, 'requested_by' => $owner->id, 'status' => ProjectLinkRequest::PENDING]);

    approveStop($a)->assertOk();

    expect(Project::count())->toBe(0)
        ->and(ProjectLinkRequest::where('event_id', $a->id)->sole()->isPending())->toBeTrue();
});

test('a published listing cannot make a show from an embargoed one', function () {
    $first = publishedListing('Flushment Day', 'Chicago', ['status' => 'e']);
    $other = publishedListing('Flushment Day', 'Boston');

    expect(fn () => app(App\Actions\Projects\LinkEventToProject::class)->link($other, $first, $this->moderator))
        ->toThrow(Illuminate\Validation\ValidationException::class, 'embargoed');
});

test('a stop cannot ask to join a live stop that is waiting on it', function () {
    $a = tourStop('Chicago');
    $b = tourStop('Boston', $a->organizer);
    $owner = $a->organizer->owner;
    app(RequestLink::class)->handle($b, $a, $owner);
    approveStop($b, ['action' => 'confirm'])->assertOk();

    expect(fn () => app(RequestLink::class)->handle($a->fresh(), $b->fresh(), $owner))
        ->toThrow(Illuminate\Validation\ValidationException::class, 'already asking to join this one');
});

test('a show\'s keeper letting the first stop in does not carry the confirmed stops in with it', function () {
    $first = tourStop('Chicago');
    $first->update(['embargo_date' => now()->addDays(5)->format('Y-m-d H:i:s')]);
    $boston = tourStop('Boston', $first->organizer);
    app(RequestLink::class)->handle($boston, $first, $first->organizer->owner);
    approveStop($first->fresh())->assertOk();
    approveStop($boston, ['action' => 'confirm'])->assertOk();
    $project = publicProject();
    // The other company's keeper (not a moderator) approves the first stop into its show.
    $keeper = $project->keeper()->owner;
    app(App\Actions\Projects\LinkEventToProject::class)->link($first->fresh(), $project, $keeper);

    $this->travel(6)->days();
    app('auth')->forgetGuards();
    $this->artisan('ei:publish-embargoed')->assertOk();

    $request = ProjectLinkRequest::where('event_id', $boston->id)->sole();
    expect($first->fresh()->project_id)->toBe($project->id)
        ->and($boston->fresh()->isLinked())->toBeFalse()
        ->and($request->project_id)->toBe($project->id)
        ->and($request->waiting_confirmed_at)->toBeNull();
});

test('a long tour joins every stop, including one waiting on a later stop', function () {
    $first = tourStop('Chicago');
    $owner = $first->organizer->owner;
    $stops = collect(range(1, 11))->map(fn ($i) => tourStop("City {$i}", $first->organizer));
    $stops->each(fn ($stop) => app(RequestLink::class)->handle($stop, $first, $owner));
    $last = tourStop('Last City', $first->organizer);
    app(RequestLink::class)->handle($last, $stops->last(), $owner);
    $stops->each(fn ($stop) => approveStop($stop, ['action' => 'confirm'])->assertOk());
    approveStop($last, ['action' => 'confirm'])->assertOk();

    approveStop($first)->assertOk();

    $project = Project::sole();
    expect(Event::where('project_id', $project->id)->count())->toBe(13)
        ->and(ProjectLinkRequest::pending()->count())->toBe(0);
});
