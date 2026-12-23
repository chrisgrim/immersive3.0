<?php

use App\Mcp\Tools\AllowFestivals;
use App\Models\AuditLog;
use App\Models\EventCollection;
use App\Models\Organizer;
use App\Models\User;

/**
 * allow-festivals: the one way a festival invitation is given (nothing on the
 * site does it). Admin accounts only, on a connection with moderator powers.
 */
function festivalToolUser(string $type = 'u'): User
{
    return User::factory()->create(['type' => $type, 'email_verified_at' => now()]);
}

test('an admin with moderator powers turns festival pages on and off for an organizer, by slug or id, and each change is logged once', function () {
    $admin = festivalToolUser('a');
    $organizer = Organizer::factory()->create(['status' => 'p', 'name' => 'Kick and Push']);

    viaToken($admin, ['mcp:use', User::MODERATE_SCOPE])->tool(AllowFestivals::class, ['organizer' => $organizer->slug, 'allowed' => true])
        ->assertOk()->assertSee('on for Kick and Push')->assertSee('"can_create_festivals":true');
    expect($organizer->fresh()->allowsFestivals())->toBeTrue()
        ->and(AuditLog::where('subject_type', $organizer->getMorphClass())->where('subject_id', $organizer->id)->where('action', 'organizer.festivals_allowed')->count())->toBe(1);

    // Already on: said so, not logged again.
    viaToken($admin, ['mcp:use', User::MODERATE_SCOPE])->tool(AllowFestivals::class, ['organizer' => (string) $organizer->id, 'allowed' => true])
        ->assertOk()->assertSee('already on');
    expect(AuditLog::where('subject_id', $organizer->id)->where('action', 'organizer.festivals_allowed')->count())->toBe(1);

    // Off again, by id.
    viaToken($admin, ['mcp:use', User::MODERATE_SCOPE])->tool(AllowFestivals::class, ['organizer' => (string) $organizer->id, 'allowed' => false])
        ->assertOk()->assertSee('off for Kick and Push');
    expect($organizer->fresh()->allowsFestivals())->toBeFalse()
        ->and(AuditLog::where('subject_id', $organizer->id)->where('action', 'organizer.festivals_disallowed')->count())->toBe(1);
});

test('moderators, organizers and plain users cannot, nor an admin whose token lacks the scope', function () {
    $organizer = Organizer::factory()->create(['status' => 'p']);
    $owner = $organizer->owner;

    foreach ([
        [$owner, ['mcp:use']],
        [festivalToolUser('u'), ['mcp:use']],
        [festivalToolUser('c'), ['mcp:use']],
        [festivalToolUser('m'), ['mcp:use']],
        [festivalToolUser('m'), ['mcp:use', User::MODERATE_SCOPE]],
        [festivalToolUser('a'), ['mcp:use']],
    ] as [$user, $scopes]) {
        viaToken($user, $scopes)->tool(AllowFestivals::class, ['organizer' => $organizer->slug, 'allowed' => true])
            ->assertHasErrors()->assertSee('Admins only');
    }

    expect($organizer->fresh()->allowsFestivals())->toBeFalse()
        ->and(AuditLog::where('action', 'like', 'organizer.festivals_%')->exists())->toBeFalse();
});

test('an unknown organizer is refused, and the arguments are checked', function () {
    $admin = festivalToolUser('a');

    viaToken($admin, ['mcp:use', User::MODERATE_SCOPE])->tool(AllowFestivals::class, ['organizer' => 'no-such-organizer', 'allowed' => true])
        ->assertHasErrors()->assertSee('No organizer with that slug or id');
    viaToken($admin, ['mcp:use', User::MODERATE_SCOPE])->tool(AllowFestivals::class, ['organizer' => 'x'])
        ->assertHasErrors();
});

test('the invitation reaches the website: the team sees Festivals and can add one; taken back, what they keep stays theirs', function () {
    $admin = festivalToolUser('a');
    $organizer = Organizer::factory()->create(['status' => 'p', 'name' => 'Kick and Push']);
    $member = festivalToolUser('u');
    $organizer->users()->attach($member->id, ['role' => 'member']);

    expect($member->forClientSide()['festivals'])->toBeFalse()->and($member->can('create', EventCollection::class))->toBeFalse();

    viaToken($admin, ['mcp:use', User::MODERATE_SCOPE])->tool(AllowFestivals::class, ['organizer' => $organizer->slug, 'allowed' => true])->assertOk();

    expect($member->fresh()->forClientSide()['festivals'])->toBeTrue()->and($member->fresh()->can('create', EventCollection::class))->toBeTrue();

    $festival = EventCollection::factory()->create(['editor_organizer_id' => $organizer->id, 'status' => 'r']);
    viaToken($admin, ['mcp:use', User::MODERATE_SCOPE])->tool(AllowFestivals::class, ['organizer' => $organizer->slug, 'allowed' => false])->assertOk()->assertSee('"festivals_kept":1');

    expect($member->fresh()->can('create', EventCollection::class))->toBeFalse()
        ->and($member->fresh()->can('edit', $festival))->toBeTrue()
        ->and($member->fresh()->forClientSide()['festivals'])->toBeTrue();
});

test('a slug made of digits wins over another organizer\'s id', function () {
    $byId = Organizer::factory()->create(['status' => 'p']);
    $bySlug = Organizer::factory()->create(['status' => 'p']);
    Organizer::whereKey($bySlug->id)->toBase()->update(['slug' => (string) $byId->id]);

    viaToken(festivalToolUser('a'), ['mcp:use', User::MODERATE_SCOPE])->tool(AllowFestivals::class, ['organizer' => (string) $byId->id, 'allowed' => true])->assertOk();

    expect($bySlug->fresh()->allowsFestivals())->toBeTrue()->and($byId->fresh()->allowsFestivals())->toBeFalse();
});
