<?php

use App\Actions\Admin\SetFeaturedRank;
use App\Jobs\SyncEventSearchIndex;
use App\Mcp\Tools\UpdateEvent;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Organizer;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/**
 * An admin's featured rank on What's New (config/featured.php): set by the
 * arrow, the event page's pop-up and "Approve and Feature"; dropped one point
 * per period by ei:decay-featured; first key of the listing's sort.
 */
beforeEach(function () {
    Mail::fake();
    config(['featured.max_rank' => 5, 'featured.decay_days' => 3]);
    $this->admin = User::factory()->create(['type' => 'a']);
    $this->moderator = User::factory()->create(['type' => 'm']);
});

afterEach(fn () => $this->travelBack());

function featuredUrl(Event $event): string
{
    return "/api/admin/events/{$event->slug}/featured";
}

// ----- the endpoint -----

test('an admin features an event: rank 5, the clock set 3 days out, an audit row', function () {
    $this->travelTo('2026-12-16 10:00:00');
    $event = Event::factory()->published()->create();

    $this->actingAs($this->admin)->patchJson(featuredUrl($event), ['rank' => 5])
        ->assertOk()
        ->assertJsonPath('featured_rank', 5)
        ->assertJsonPath('max_rank', 5)
        ->assertJsonPath('decay_days', 3);

    $event->refresh();
    expect($event->featured_rank)->toBe(5)
        ->and($event->isFeatured())->toBeTrue()
        ->and($event->featured_decay_at->toDateTimeString())->toBe('2026-12-19 10:00:00');

    $log = AuditLog::where('action', SetFeaturedRank::AUDIT_SET)->where('subject_id', $event->id)->first();
    expect($log)->not->toBeNull()
        ->and($log->user_id)->toBe($this->admin->id)
        ->and($log->details['rank'])->toBe(5)
        ->and($log->details['previous'])->toBe(0);
});

test('rank 0 unfeatures and clears the clock', function () {
    $event = Event::factory()->published()->create();
    app(SetFeaturedRank::class)->handle($event, 5);

    $this->actingAs($this->admin)->patchJson(featuredUrl($event), ['rank' => 0])
        ->assertOk()
        ->assertJsonPath('featured_rank', 0)
        ->assertJsonPath('featured_decay_at', null);

    $event->refresh();
    expect($event->featured_rank)->toBe(0)
        ->and($event->featured_decay_at)->toBeNull()
        ->and($event->isFeatured())->toBeFalse();
});

test('setting a rank by hand restarts the clock from now', function () {
    $event = Event::factory()->published()->create();
    $this->travelTo('2026-12-01 09:00:00');
    app(SetFeaturedRank::class)->handle($event, 5);

    $this->travelTo('2026-12-10 09:00:00');
    $this->actingAs($this->admin)->patchJson(featuredUrl($event), ['rank' => 3])->assertOk();

    expect($event->fresh()->featured_rank)->toBe(3)
        ->and($event->fresh()->featured_decay_at->toDateTimeString())->toBe('2026-12-13 09:00:00');
});

test('featuring does not count as an edit: updated_at stays put', function () {
    $event = Event::factory()->published()->create(['updated_at' => '2026-01-01 00:00:00']);

    $this->actingAs($this->admin)->patchJson(featuredUrl($event), ['rank' => 5])->assertOk();

    expect($event->fresh()->updated_at->toDateTimeString())->toBe('2026-01-01 00:00:00');
});

test('the rank must be a whole number between 0 and the configured maximum', function ($rank) {
    $event = Event::factory()->published()->create();

    $this->actingAs($this->admin)->patchJson(featuredUrl($event), ['rank' => $rank])
        ->assertStatus(422)
        ->assertJsonValidationErrors('rank');

    expect($event->fresh()->featured_rank)->toBe(0);
})->with(['too high' => 6, 'negative' => -1, 'not a number' => 'five', 'a fraction' => 2.5]);

test('the maximum follows the config', function () {
    config(['featured.max_rank' => 3]);
    $event = Event::factory()->published()->create();

    $this->actingAs($this->admin)->patchJson(featuredUrl($event), ['rank' => 4])->assertStatus(422);
    $this->actingAs($this->admin)->patchJson(featuredUrl($event), ['rank' => 3])->assertOk()->assertJsonPath('max_rank', 3);
});

test('a guest, a user and a moderator cannot set the rank', function () {
    $event = Event::factory()->published()->create();

    // The guest first: actingAs() sticks for the rest of the test.
    $this->patchJson(featuredUrl($event), ['rank' => 5])->assertUnauthorized();
    $this->actingAs(User::factory()->create(['type' => 'u']))->patchJson(featuredUrl($event), ['rank' => 5])->assertForbidden();
    $this->actingAs($this->moderator)->patchJson(featuredUrl($event), ['rank' => 5])->assertForbidden();

    expect($event->fresh()->featured_rank)->toBe(0)
        ->and(AuditLog::where('action', SetFeaturedRank::AUDIT_SET)->exists())->toBeFalse();
});

test('the action refuses a rank outside the range as its last guard', function () {
    $event = Event::factory()->published()->create();

    expect(fn () => app(SetFeaturedRank::class)->handle($event, 6))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(SetFeaturedRank::class)->handle($event, -1))->toThrow(InvalidArgumentException::class);
});

// ----- Approve and Feature -----

function eventInQueue(): Event
{
    $owner = User::factory()->create();
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'p']);

    return Event::factory()->inReview()->create(['organizer_id' => $organizer->id, 'user_id' => $owner->id]);
}

test('approve with feature: true publishes the event and features it at the top rank', function () {
    $this->travelTo('2026-12-16 10:00:00');
    $event = eventInQueue();

    $this->actingAs($this->admin)
        ->postJson("/api/admin/approve/events/{$event->slug}/approve", ['feature' => true])
        ->assertOk();

    $event = Event::withoutGlobalScopes()->find($event->id);
    expect($event->status)->toBe('p')
        ->and($event->featured_rank)->toBe(5)
        ->and($event->featured_decay_at->toDateTimeString())->toBe('2026-12-19 10:00:00');
    expect(AuditLog::where('action', SetFeaturedRank::AUDIT_SET)->where('subject_id', $event->id)->exists())->toBeTrue();
});

test('a plain approve leaves the event unfeatured', function () {
    $event = eventInQueue();

    $this->actingAs($this->admin)
        ->postJson("/api/admin/approve/events/{$event->slug}/approve")
        ->assertOk();

    $event = Event::withoutGlobalScopes()->find($event->id);
    expect($event->status)->toBe('p')->and($event->featured_rank)->toBe(0)->and($event->featured_decay_at)->toBeNull();
});

test('a moderator sending feature: true is refused, and the event stays in the queue', function () {
    $event = eventInQueue();

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/approve/events/{$event->slug}/approve", ['feature' => true])
        ->assertForbidden();

    $event = Event::withoutGlobalScopes()->find($event->id);
    expect($event->status)->toBe('r')->and($event->featured_rank)->toBe(0);
});

test('a moderator still approves without the flag', function () {
    $event = eventInQueue();

    $this->actingAs($this->moderator)
        ->postJson("/api/admin/approve/events/{$event->slug}/approve", ['feature' => false])
        ->assertOk();

    expect(Event::withoutGlobalScopes()->find($event->id)->status)->toBe('p');
});

// ----- not public yet: the rank waits, the clock starts at publication -----

test('approve and feature on an embargoed listing keeps the rank but starts no clock', function () {
    $this->travelTo('2026-12-16 10:00:00');
    $event = eventInQueue();
    $event->update(['timezone' => 'UTC', 'embargo_date' => '2026-12-20 12:00:00']);

    $this->actingAs($this->admin)
        ->postJson("/api/admin/approve/events/{$event->slug}/approve", ['feature' => true])
        ->assertOk();

    $event = Event::withoutGlobalScopes()->find($event->id);
    expect($event->status)->toBe('e')
        ->and($event->featured_rank)->toBe(5)
        ->and($event->featured_decay_at)->toBeNull();
});

test('the embargo publisher starts the clock when it publishes a featured listing', function () {
    $this->travelTo('2026-12-16 10:00:00');
    $event = Event::factory()->create(['status' => 'e', 'timezone' => 'UTC', 'embargo_date' => '2026-12-18 09:00:00']);
    app(SetFeaturedRank::class)->handle($event, 5);
    expect($event->fresh()->featured_decay_at)->toBeNull();

    $this->travelTo('2026-12-18 09:30:00');
    Artisan::call('ei:publish-embargoed');

    $event->refresh();
    expect($event->status)->toBe('p')
        ->and($event->featured_rank)->toBe(5)
        ->and($event->featured_decay_at->toDateTimeString())->toBe('2026-12-21 09:30:00');
    expect(AuditLog::where('action', SetFeaturedRank::AUDIT_CLOCK)->where('subject_id', $event->id)->exists())->toBeTrue();

    // And it then decays on that rhythm.
    $this->travelTo('2026-12-21 10:00:00');
    Artisan::call('ei:decay-featured');
    expect($event->fresh()->featured_rank)->toBe(4);
});

test('an admin status edit to published starts the clock too', function () {
    $this->travelTo('2026-12-16 10:00:00');
    $event = Event::factory()->inReview()->create();
    app(SetFeaturedRank::class)->handle($event, 4);
    expect($event->fresh()->featured_decay_at)->toBeNull();

    $this->actingAs($this->admin)->patchJson("/api/admin/manage/events/{$event->id}", ['status' => 'p'])->assertOk();

    expect($event->fresh()->featured_decay_at->toDateTimeString())->toBe('2026-12-19 10:00:00');
});

test('a rank set from the event page on a listing that is not public yet waits for publication', function () {
    $event = Event::factory()->inReview()->create();

    $this->actingAs($this->admin)->patchJson(featuredUrl($event), ['rank' => 3])
        ->assertOk()
        ->assertJsonPath('featured_rank', 3)
        ->assertJsonPath('featured_decay_at', null);

    expect($event->fresh()->featured_rank)->toBe(3)->and($event->fresh()->featured_decay_at)->toBeNull();
});

test('a clock already running is not restarted by a later status change', function () {
    $this->travelTo('2026-12-16 10:00:00');
    $event = Event::factory()->published()->create();
    app(SetFeaturedRank::class)->handle($event, 5);

    $this->travelTo('2026-12-17 10:00:00');
    $this->actingAs($this->admin)->patchJson("/api/admin/manage/events/{$event->id}", ['status' => 'e'])->assertOk();
    $this->actingAs($this->admin)->patchJson("/api/admin/manage/events/{$event->id}", ['status' => 'p'])->assertOk();

    expect($event->fresh()->featured_decay_at->toDateTimeString())->toBe('2026-12-19 10:00:00')
        ->and(AuditLog::where('action', SetFeaturedRank::AUDIT_CLOCK)->exists())->toBeFalse();
});

test('starting the clock writes that one column, leaves the copy in hand clean, and a second start changes nothing', function () {
    $event = Event::factory()->create(['status' => 'e', 'updated_at' => '2026-01-01 00:00:00']);
    app(SetFeaturedRank::class)->handle($event, 5);
    $this->travelTo('2026-12-16 10:00:00');

    // Still waiting: no clock. Public (written past the hook here): it starts.
    expect(app(SetFeaturedRank::class)->startClock($event))->toBeFalse();
    Event::withoutGlobalScopes()->whereKey($event->id)->toBase()->update(['status' => 'p']);
    expect(app(SetFeaturedRank::class)->startClock($event))->toBeTrue();

    expect($event->featured_decay_at->toDateTimeString())->toBe('2026-12-19 10:00:00')
        ->and($event->isDirty())->toBeFalse()
        ->and($event->fresh()->featured_decay_at->toDateTimeString())->toBe('2026-12-19 10:00:00')
        ->and($event->fresh()->updated_at->toDateTimeString())->toBe('2026-01-01 00:00:00');

    expect(app(SetFeaturedRank::class)->startClock($event->fresh()))->toBeFalse()
        ->and(AuditLog::where('action', SetFeaturedRank::AUDIT_CLOCK)->where('subject_id', $event->id)->count())->toBe(1);
});

test('an unfeature that landed between the publisher\'s read and its write wins: no clock on an unfeatured row', function () {
    $this->travelTo('2026-12-16 10:00:00');
    $event = Event::factory()->create(['status' => 'e', 'timezone' => 'UTC', 'embargo_date' => '2026-12-18 09:00:00']);
    app(SetFeaturedRank::class)->handle($event, 5);

    $stale = Event::withoutGlobalScopes()->find($event->id); // what the publisher read: rank 5, no clock
    app(SetFeaturedRank::class)->handle(Event::withoutGlobalScopes()->find($event->id), 0, $this->admin); // unfeatured meanwhile

    $this->travelTo('2026-12-18 09:30:00');
    $stale->update(['status' => 'p']); // the publisher's save, on its stale copy

    $event = Event::withoutGlobalScopes()->find($event->id);
    expect($event->status)->toBe('p')
        ->and($event->featured_rank)->toBe(0)
        ->and($event->featured_decay_at)->toBeNull()
        ->and(AuditLog::where('action', SetFeaturedRank::AUDIT_CLOCK)->exists())->toBeFalse();
});

test('a feature that lands while the event is being published still gets a clock, whichever write comes last', function () {
    $this->travelTo('2026-12-16 10:00:00');
    $make = fn () => Event::factory()->create(['status' => 'e', 'timezone' => 'UTC', 'embargo_date' => '2026-12-18 09:00:00']);
    $read = fn (Event $event) => Event::withoutGlobalScopes()->find($event->id);

    // The publisher read rank 0, then the admin featured it, then the publisher wrote.
    $first = $make();
    $publisher = $read($first);
    app(SetFeaturedRank::class)->handle($read($first), 5, $this->admin);
    $publisher->update(['status' => 'p']);

    // The admin read it waiting, then it was published, then the admin's click wrote.
    $second = $make();
    $admins = $read($second);
    $read($second)->update(['status' => 'p']);
    app(SetFeaturedRank::class)->handle($admins, 5, $this->admin);

    foreach ([$first, $second] as $event) {
        expect($read($event)->featured_rank)->toBe(5)
            ->and($read($event)->featured_decay_at?->toDateTimeString())->toBe('2026-12-19 10:00:00');
    }
});

test('two publish paths at once start the clock once', function () {
    $this->travelTo('2026-12-16 10:00:00');
    $event = Event::factory()->create(['status' => 'e', 'timezone' => 'UTC', 'embargo_date' => '2026-12-18 09:00:00']);
    app(SetFeaturedRank::class)->handle($event, 5);

    $publisher = Event::withoutGlobalScopes()->find($event->id);
    $editor = Event::withoutGlobalScopes()->find($event->id);

    $this->travelTo('2026-12-18 09:30:00');
    $publisher->update(['status' => 'p']);
    $this->travelTo('2026-12-18 09:31:00');
    $editor->update(['status' => 'p']);

    expect($event->fresh()->featured_decay_at->toDateTimeString())->toBe('2026-12-21 09:30:00')
        ->and(AuditLog::where('action', SetFeaturedRank::AUDIT_CLOCK)->where('subject_id', $event->id)->count())->toBe(1);
});

test('the maximum rank never exceeds what the column holds', function () {
    config(['featured.max_rank' => 999]);
    $event = Event::factory()->published()->create();

    expect(SetFeaturedRank::maxRank())->toBe(255);

    $this->actingAs($this->admin)->patchJson(featuredUrl($event), ['rank' => 256])->assertStatus(422)->assertJsonValidationErrors('rank');
    $this->actingAs($this->admin)->patchJson(featuredUrl($event), ['rank' => 255])->assertOk()->assertJsonPath('max_rank', 255);

    expect($event->fresh()->featured_rank)->toBe(255);
});

// ----- the decay -----

test('the decay leaves a trashed listing alone', function () {
    $event = Event::factory()->published()->create();
    $this->travelTo('2026-12-01 09:00:00');
    app(SetFeaturedRank::class)->handle($event, 5);
    $event->delete();

    $this->travelTo('2026-12-05 09:00:00');
    Artisan::call('ei:decay-featured');

    $trashed = Event::withTrashed()->find($event->id);
    expect($trashed->trashed())->toBeTrue()
        ->and($trashed->featured_rank)->toBe(5)
        ->and($trashed->featured_decay_at->toDateTimeString())->toBe('2026-12-04 09:00:00')
        ->and(Artisan::output())->toBe('');
});

test("an admin's write that lands between the decay's read and its write wins", function () {
    $event = Event::factory()->published()->create();
    $this->travelTo('2026-12-01 09:00:00');
    app(SetFeaturedRank::class)->handle($event, 5); // due 12-04

    $this->travelTo('2026-12-05 09:00:00');
    $asRead = Event::find($event->id); // what the command read: rank 5, due 12-04
    app(SetFeaturedRank::class)->handle(Event::find($event->id), 5, $this->admin); // re-featured meanwhile: due 12-08

    expect(app(SetFeaturedRank::class)->decay($asRead))->toBeFalse();

    $event->refresh();
    expect($event->featured_rank)->toBe(5)
        ->and($event->featured_decay_at->toDateTimeString())->toBe('2026-12-08 09:00:00')
        ->and(AuditLog::where('action', SetFeaturedRank::AUDIT_DECAY)->exists())->toBeFalse();
});

test('a decay that changed the row re-syncs it into the search index; one that changed nothing does not', function () {
    config(['scout.queue' => true]);
    $event = Event::factory()->published()->create();
    $this->travelTo('2026-12-01 09:00:00');
    app(SetFeaturedRank::class)->handle($event, 5);
    Queue::fake();

    $this->travelTo('2026-12-05 09:00:00');
    $asRead = Event::find($event->id);
    expect(app(SetFeaturedRank::class)->decay(Event::find($event->id)))->toBeTrue();
    Queue::assertPushed(SyncEventSearchIndex::class, 1);
    Queue::assertPushed(SyncEventSearchIndex::class, fn ($job) => $job->eventId === $event->id);

    expect(app(SetFeaturedRank::class)->decay($asRead))->toBeFalse();
    Queue::assertPushed(SyncEventSearchIndex::class, 1);
    expect($event->fresh()->featured_rank)->toBe(4);
});

test('the decay command drops a due event one point and moves its clock on a period', function () {
    $event = Event::factory()->published()->create();
    $this->travelTo('2026-12-01 09:00:00');
    app(SetFeaturedRank::class)->handle($event, 5); // due 12-04 09:00

    $this->travelTo('2026-12-04 10:00:00');
    expect(Artisan::call('ei:decay-featured'))->toBe(0);

    $event->refresh();
    expect($event->featured_rank)->toBe(4)
        ->and($event->featured_decay_at->toDateTimeString())->toBe('2026-12-07 09:00:00');
    expect(Artisan::output())->toContain("event #{$event->id}")->toContain('rank 5 -> 4');

    $log = AuditLog::where('action', SetFeaturedRank::AUDIT_DECAY)->where('subject_id', $event->id)->first();
    expect($log->user_id)->toBeNull()->and($log->details)->toMatchArray(['rank' => 4, 'previous' => 5]);
});

test('an event not yet due, or unfeatured, is left alone', function () {
    $featured = Event::factory()->published()->create();
    $plain = Event::factory()->published()->create();
    $this->travelTo('2026-12-01 09:00:00');
    app(SetFeaturedRank::class)->handle($featured, 5);

    $this->travelTo('2026-12-04 08:59:59');
    Artisan::call('ei:decay-featured');

    expect($featured->fresh()->featured_rank)->toBe(5)
        ->and($featured->fresh()->featured_decay_at->toDateTimeString())->toBe('2026-12-04 09:00:00')
        ->and($plain->fresh()->featured_rank)->toBe(0)
        ->and(Artisan::output())->toBe('');
});

test('a missed run catches up: several periods past due drop several points', function () {
    $event = Event::factory()->published()->create();
    $this->travelTo('2026-12-01 09:00:00');
    app(SetFeaturedRank::class)->handle($event, 5); // due 12-04

    // 12-04, 12-07 and 12-10 have all passed: three points, clock on to 12-13.
    $this->travelTo('2026-12-11 12:00:00');
    Artisan::call('ei:decay-featured');

    $event->refresh();
    expect($event->featured_rank)->toBe(2)
        ->and($event->featured_decay_at->toDateTimeString())->toBe('2026-12-13 09:00:00');
});

test('the last point drops to 0 and clears the clock, so a featured run lasts about two weeks', function () {
    $event = Event::factory()->published()->create();
    $this->travelTo('2026-12-01 09:00:00');
    app(SetFeaturedRank::class)->handle($event, 5);

    foreach (['2026-12-04', '2026-12-07', '2026-12-10', '2026-12-13'] as $day) {
        $this->travelTo("{$day} 09:30:00");
        Artisan::call('ei:decay-featured');
    }
    expect($event->fresh()->featured_rank)->toBe(1);

    $this->travelTo('2026-12-16 09:30:00');
    Artisan::call('ei:decay-featured');

    $event->refresh();
    expect($event->featured_rank)->toBe(0)
        ->and($event->featured_decay_at)->toBeNull()
        ->and($event->isFeatured())->toBeFalse();
    expect(Artisan::output())->toContain('unfeatured');
});

test('the decay period follows the config', function () {
    config(['featured.decay_days' => 7]);
    $event = Event::factory()->published()->create();
    $this->travelTo('2026-12-01 09:00:00');
    app(SetFeaturedRank::class)->handle($event, 5);
    expect($event->fresh()->featured_decay_at->toDateTimeString())->toBe('2026-12-08 09:00:00');

    $this->travelTo('2026-12-05 09:00:00');
    Artisan::call('ei:decay-featured');
    expect($event->fresh()->featured_rank)->toBe(5);

    $this->travelTo('2026-12-08 09:00:00');
    Artisan::call('ei:decay-featured');
    expect($event->fresh()->featured_rank)->toBe(4)
        ->and($event->fresh()->featured_decay_at->toDateTimeString())->toBe('2026-12-15 09:00:00');
});

test('--dry-run reports without changing anything', function () {
    $event = Event::factory()->published()->create();
    $this->travelTo('2026-12-01 09:00:00');
    app(SetFeaturedRank::class)->handle($event, 5);

    $this->travelTo('2026-12-05 09:00:00');
    Artisan::call('ei:decay-featured', ['--dry-run' => true]);

    expect($event->fresh()->featured_rank)->toBe(5)
        ->and(Artisan::output())->toContain('Would drop');
});

test('the decay is scheduled hourly', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'ei:decay-featured'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('25 * * * *');
});

// ----- the rest of the model -----

test('a duplicate starts unfeatured', function () {
    $this->actingAs($this->admin);
    $event = Event::factory()->published()->create();
    app(SetFeaturedRank::class)->handle($event, 5);

    $copy = $event->fresh()->duplicate(asRun: false);

    expect($copy->featured_rank)->toBe(0)->and($copy->featured_decay_at)->toBeNull();
    expect($event->fresh()->featured_rank)->toBe(5);
});

test('the search document carries the rank as an integer', function () {
    $event = Event::factory()->published()->create();
    expect($event->toSearchableArray()['featured_rank'])->toBe(0);

    app(SetFeaturedRank::class)->handle($event, 4);
    expect($event->fresh()->toSearchableArray()['featured_rank'])->toBe(4);
});

test('the listing sorts on the rank first, newest approved first within it, and survives an index without the field', function () {
    $sort = Event::featuredFirstSort();

    expect($sort)->toHaveCount(2)
        ->and(array_key_first($sort[0]))->toBe('featured_rank')
        ->and($sort[0]['featured_rank'])->toMatchArray(['order' => 'desc', 'missing' => 0, 'unmapped_type' => 'long'])
        ->and($sort[1])->toBe(['published_at' => 'desc']);
});

test('the rank is not mass assignable, and the MCP update tool strips it', function () {
    $event = Event::factory()->published()->create();

    $event->update(['featured_rank' => 5, 'featured_decay_at' => now()]);
    expect($event->fresh()->featured_rank)->toBe(0);

    $stripped = (new ReflectionClassConstant(UpdateEvent::class, 'STRIPPED_KEYS'))->getValue();
    expect($stripped)->toContain('featured_rank')->toContain('featured_decay_at');
});

test('the event JSON the grid and the event page receive carries the rank', function () {
    $event = Event::factory()->published()->create();
    app(SetFeaturedRank::class)->handle($event, 5);

    expect($event->fresh()->toArray())->toHaveKey('featured_rank', 5);
});
