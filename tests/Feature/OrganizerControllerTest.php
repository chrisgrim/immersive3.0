<?php

use App\Models\Event;
use App\Models\Image;
use App\Models\NameChangeRequest;
use App\Models\Organizer;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    // store()/update() save images to the 'digitalocean' disk via ImageHandler.
    Storage::fake('digitalocean');
});

// ----- show() -----

test('show renders the organizers.show view for a published organizer', function () {
    $organizer = Organizer::factory()->create(['status' => 'p']);

    $this->get("/organizers/{$organizer->slug}")
        ->assertOk()
        ->assertViewIs('organizers.show')
        ->assertViewHas('organizer');
});

test('show emits valid Organization JSON-LD even when the description has newlines and quotes', function () {
    $organizer = Organizer::factory()->create([
        'status' => 'p',
        'name' => 'The "Nerve" Tank',
        'description' => "Named One to Watch.\n\nWe make \"strange\" theatre {{ here }}.",
        'website' => null,
    ]);

    $html = $this->get("/organizers/{$organizer->slug}")->assertOk()->getContent();

    preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);
    $jsonLd = json_decode($matches[1] ?? '');
    expect(json_last_error())->toBe(JSON_ERROR_NONE)
        ->and($jsonLd->name)->toBe('The "Nerve" Tank')
        ->and($jsonLd->description)->toContain("\n\nWe make \"strange\" theatre")
        ->and($jsonLd->url)->toBe(url("/organizers/{$organizer->slug}"))
        ->and($html)->toContain('<meta name="description" content="Named One to Watch. We make')
        ->and($html)->toContain('<meta property="og:site_name" content="Everything Immersive" />');
});

test('show renders for a published organizer even for a guest', function () {
    $organizer = Organizer::factory()->create(['status' => 'p']);

    $this->get("/organizers/{$organizer->slug}")
        ->assertOk();
});

test('show is a 404 for an unauthenticated guest on a non-published organizer', function () {
    $organizer = Organizer::factory()->create(['status' => 'r']);

    $this->get("/organizers/{$organizer->slug}")
        ->assertNotFound();
});

test('show is a 404 for a logged-in non-member on a non-published organizer', function () {
    $organizer = Organizer::factory()->create(['status' => 'r']);
    $stranger = User::factory()->create(['type' => 'u']);

    $this->actingAs($stranger)
        ->get("/organizers/{$organizer->slug}")
        ->assertNotFound();
});

test('show lets the owner view their own non-published organizer', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['status' => 'r', 'user_id' => $owner->id]);

    $this->actingAs($owner)
        ->get("/organizers/{$organizer->slug}")
        ->assertOk()
        ->assertViewIs('organizers.show');
});

test('show lets a pivot member view a non-published organizer', function () {
    $member = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['status' => 'r']);
    $organizer->users()->attach($member->id, ['role' => 'editor']);

    $this->actingAs($member)
        ->get("/organizers/{$organizer->slug}")
        ->assertOk();
});

test('show lets an admin view a non-published organizer', function () {
    $admin = User::factory()->create(['type' => 'a']);
    $organizer = Organizer::factory()->create(['status' => 'r']);

    $this->actingAs($admin)
        ->get("/organizers/{$organizer->slug}")
        ->assertOk();
});

test('show 404s for an unknown organizer slug', function () {
    $this->get('/organizers/no-such-organizer')
        ->assertNotFound();
});

// ----- store() -----

test('store creates an organizer, attaches the owner pivot, and sets the current team', function () {
    $user = User::factory()->create(['type' => 'u']);

    $response = $this->actingAs($user)
        ->postJson('/organizers', [
            'name' => 'My First Org',
            'description' => 'We make immersive things.',
        ])
        ->assertOk();

    $organizer = Organizer::where('name', 'My First Org')->first();
    expect($organizer)->not->toBeNull();
    expect($organizer->user_id)->toBe($user->id);
    expect($organizer->status)->toBe('r');

    // Owner attached to pivot with the 'owner' role.
    expect($organizer->users()->where('user_id', $user->id)->wherePivot('role', 'owner')->exists())->toBeTrue();

    // current_team_id updated on the user.
    expect($user->fresh()->current_team_id)->toBe($organizer->id);
});

test('store creates a new event and redirects to its edit page for a first-time organizer', function () {
    $user = User::factory()->create(['type' => 'u']);

    $response = $this->actingAs($user)
        ->postJson('/organizers', [
            'name' => 'Brand New Org',
            'description' => 'First org ever.',
        ])
        ->assertOk();

    $organizer = Organizer::where('name', 'Brand New Org')->first();
    $event = Event::where('organizer_id', $organizer->id)->first();

    expect($event)->not->toBeNull();
    expect($response->json('redirect'))->toContain("/hosting/event/{$event->slug}/edit");
});

test('store redirects to hosting events when the user already owns an organizer', function () {
    $user = User::factory()->create(['type' => 'u']);
    // Pre-existing organizer owned by the user.
    Organizer::factory()->create(['user_id' => $user->id, 'status' => 'p']);

    $response = $this->actingAs($user)
        ->postJson('/organizers', [
            'name' => 'Second Org',
            'description' => 'Another one.',
        ])
        ->assertOk();

    expect($response->json('redirect'))->toContain('/hosting/events');
    // No new event was created for the second organizer.
    $second = Organizer::where('name', 'Second Org')->first();
    expect(Event::where('organizer_id', $second->id)->exists())->toBeFalse();
});

test('store accepts an optional image and persists it on the digitalocean disk', function () {
    $user = User::factory()->create(['type' => 'u']);

    $this->actingAs($user)
        ->post('/organizers', [
            'name' => 'Org With Image',
            'description' => 'Has a logo.',
            'image' => UploadedFile::fake()->image('logo.jpg', 800, 800),
        ])
        ->assertOk();

    $organizer = Organizer::where('name', 'Org With Image')->first();
    expect($organizer->images()->exists())->toBeTrue();
    expect(Storage::disk('digitalocean')->allFiles())->not->toBeEmpty();
});

test('store requires authentication', function () {
    // note: web auth middleware redirects guests to the login route.
    $this->post('/organizers', [
        'name' => 'No Auth Org',
        'description' => 'should fail',
    ])->assertRedirect('/login');
});

test('store without a description returns a 422 validation error', function () {
    // StoreOrganizerRequest now requires name + description on create (there is no
    // bound {organizer}), so a missing description is a clean 422 instead of the DB
    // NOT NULL violation that the broad catch used to mask as a 500.
    $user = User::factory()->create(['type' => 'u']);

    $this->actingAs($user)
        ->postJson('/organizers', [
            'name' => 'Missing Description',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['description']);

    expect(Organizer::where('name', 'Missing Description')->exists())->toBeFalse();
});

test('store rejects a name over 80 characters', function () {
    $user = User::factory()->create(['type' => 'u']);

    $this->actingAs($user)
        ->postJson('/organizers', [
            'name' => str_repeat('a', 81),
            'description' => 'valid',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['name']);
});

// ----- update() -----

test('update changes social fields on a draft organizer', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create([
        'user_id' => $owner->id,
        'status' => 'd',
    ]);

    $this->actingAs($owner)
        ->postJson("/organizers/{$organizer->slug}", [
            'instagramHandle' => 'myinsta',
            'website' => 'https://example.com',
        ])
        ->assertOk()
        ->assertJsonPath('message', 'Organizer updated successfully');

    $organizer->refresh();
    expect($organizer->instagramHandle)->toBe('myinsta');
    expect($organizer->website)->toBe('https://example.com');
});

test('update strips a leading @ from twitter/instagram handles', function () {
    // Regression: every display site (organizer page, admin review, the
    // organizer's own settings sidebar) prepends its own "@" — a stored
    // value that already starts with "@" rendered as "@@handle" and broke
    // the profile link URLs built from the raw value.
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create([
        'user_id' => $owner->id,
        'status' => 'd',
    ]);

    $this->actingAs($owner)
        ->postJson("/organizers/{$organizer->slug}", [
            'instagramHandle' => '@myinsta',
            'twitterHandle' => '@mytwitter',
        ])
        ->assertOk();

    $organizer->refresh();
    expect($organizer->instagramHandle)->toBe('myinsta');
    expect($organizer->twitterHandle)->toBe('mytwitter');
});

test('update saves Threads, Bluesky and LinkedIn, tidied', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'd']);

    $this->actingAs($owner)
        ->postJson("/organizers/{$organizer->slug}", [
            'threadsHandle' => '@my.threads',
            'blueskyHandle' => '@me.bsky.social',
            'linkedinUrl' => 'linkedin.com/company/my-company',
        ])
        ->assertOk();

    $organizer->refresh();
    expect($organizer->threadsHandle)->toBe('my.threads')
        ->and($organizer->blueskyHandle)->toBe('me.bsky.social')
        ->and($organizer->linkedinUrl)->toBe('https://www.linkedin.com/company/my-company');
});

test('update refuses a Bluesky handle or LinkedIn link it cannot read', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'd']);

    $this->actingAs($owner)
        ->postJson("/organizers/{$organizer->slug}", [
            'blueskyHandle' => 'just a name',
            'linkedinUrl' => 'https://example.com/me',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['blueskyHandle', 'linkedinUrl']);
});

test('update cuts a pasted profile link down to the name, and keeps Facebook page links that work', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'd']);

    $this->actingAs($owner)
        ->postJson("/organizers/{$organizer->slug}", [
            'instagramHandle' => 'https://www.instagram.com/downtownrep/?hl=en',
            'twitterHandle' => 'x.com/fever_US?lang=en',
            'facebookHandle' => 'https://www.facebook.com/groups/4071691439820233/',
            'threadsHandle' => 'https://www.threads.net/@albert.hall',
        ])
        ->assertOk();

    $organizer->refresh();
    expect($organizer->instagramHandle)->toBe('downtownrep')
        ->and($organizer->twitterHandle)->toBe('fever_US')
        ->and($organizer->facebookHandle)->toBe('groups/4071691439820233')
        ->and($organizer->threadsHandle)->toBe('albert.hall');

    $this->actingAs($owner)->postJson("/organizers/{$organizer->slug}", ['facebookHandle' => 'facebook.com/profile.php?id=100064315500191'])->assertOk();
    expect($organizer->fresh()->facebookHandle)->toBe('profile.php?id=100064315500191');
    $this->actingAs($owner)->postJson("/organizers/{$organizer->slug}", ['facebookHandle' => 'AREA15LasVegas/'])->assertOk();
    expect($organizer->fresh()->facebookHandle)->toBe('AREA15LasVegas');
});

test('a link to a post, a login page or another site is refused, not saved as a word from it', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'd']);

    foreach ([
        ['instagramHandle', 'https://www.instagram.com/p/Cabc123/'],
        ['instagramHandle', 'https://www.instagram.com/reel/Cabc123/'],
        ['instagramHandle', 'linktr.ee/name'],
        ['twitterHandle', 'https://x.com/i/flow/login'],
        ['twitterHandle', 'https://twitter.com/intent/user?screen_name=foo'],
        ['facebookHandle', 'https://www.facebook.com/pages/Some-Theatre/123456'],
        ['facebookHandle', 'https://www.facebook.com/events/123456/'],
        ['facebookHandle', 'fb.me/name'],
    ] as [$field, $pasted]) {
        $this->actingAs($owner)->postJson("/organizers/{$organizer->slug}", [$field => $pasted])
            ->assertJsonValidationErrors($field);
    }

    // Facebook's own page links that work after facebook.com/ are kept.
    foreach ([
        'https://www.facebook.com/p/Some-Theatre-100064123456789/' => 'p/Some-Theatre-100064123456789',
        'facebook.com/share/g/1AbCdEf/' => 'share/g/1AbCdEf',
        'https://en-gb.facebook.com/SomeTheatre' => 'SomeTheatre',
    ] as $pasted => $kept) {
        $this->actingAs($owner)->postJson("/organizers/{$organizer->slug}", ['facebookHandle' => $pasted])->assertOk();
        expect($organizer->fresh()->facebookHandle)->toBe($kept);
    }
    $this->actingAs($owner)->postJson("/organizers/{$organizer->slug}", ['instagramHandle' => 'https://www.instagram.com/downtownrep/reels/'])->assertOk();
    expect($organizer->fresh()->instagramHandle)->toBe('downtownrep');
});

test('update refuses a name no site allows: spaces, too long for X, a company name typed in', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'd']);

    $this->actingAs($owner)
        ->postJson("/organizers/{$organizer->slug}", [
            'instagramHandle' => 'We Players',
            'twitterHandle' => 'walkthenightwithme',
            'facebookHandle' => 'The Snollygoster Circus',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['instagramHandle', 'twitterHandle', 'facebookHandle']);
});

test('a name saved before the rules, sent back unchanged, does not stop the other boxes saving', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'd', 'instagramHandle' => 'cloudred; queerskins']);

    // The settings page sends every box back.
    $this->actingAs($owner)
        ->postJson("/organizers/{$organizer->slug}", ['instagramHandle' => 'cloudred; queerskins', 'twitterHandle' => 'cloudred'])
        ->assertOk();
    expect($organizer->fresh()->twitterHandle)->toBe('cloudred');

    // One that tidying would change ("@a / @b") still counts as unchanged.
    $organizer->update(['facebookHandle' => '@BrookeDiSpirito / @TheSparrows']);
    $this->actingAs($owner)
        ->postJson("/organizers/{$organizer->slug}", ['facebookHandle' => '@BrookeDiSpirito / @TheSparrows', 'twitterHandle' => 'sparrows'])
        ->assertOk();
    expect($organizer->fresh()->facebookHandle)->toBe('@BrookeDiSpirito / @TheSparrows');

    // Changed, it must be a real name.
    $this->actingAs($owner)
        ->postJson("/organizers/{$organizer->slug}", ['instagramHandle' => 'cloudred; other'])
        ->assertJsonValidationErrors('instagramHandle');
});

test('update on a draft organizer changes the name directly', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create([
        'user_id' => $owner->id,
        'status' => 'd',
        'name' => 'Old Draft Name',
    ]);

    $this->actingAs($owner)
        ->postJson("/organizers/{$organizer->slug}", [
            'name' => 'New Draft Name',
            'description' => 'desc',
        ])
        ->assertOk();

    expect($organizer->fresh()->name)->toBe('New Draft Name');
    expect(NameChangeRequest::count())->toBe(0);
});

test('update on a published organizer ignores a direct name change', function () {
    // note: for a published org, update() unsets the name from the payload, so the
    // name is NOT updated by update() itself (a name change must go through
    // requestNameChange). update() does not create the NameChangeRequest here.
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create([
        'user_id' => $owner->id,
        'status' => 'p',
        'name' => 'Published Name',
    ]);

    $this->actingAs($owner)
        ->postJson("/organizers/{$organizer->slug}", [
            'name' => 'Attempted New Name',
            'description' => 'desc',
        ])
        ->assertOk();

    expect($organizer->fresh()->name)->toBe('Published Name');
    expect(NameChangeRequest::count())->toBe(0);
});

test('update replaces the image when a new file is uploaded', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create([
        'user_id' => $owner->id,
        'status' => 'd',
    ]);
    // Seed an existing image with a valid deletable path structure.
    Image::factory()->create([
        'imageable_id' => $organizer->id,
        'imageable_type' => Organizer::class,
        'large_image_path' => 'organizer-images/'.$organizer->slug.'/old.webp',
        'thumb_image_path' => 'organizer-images/'.$organizer->slug.'/old-thumb.webp',
        'rank' => 0,
    ]);

    $this->actingAs($owner)
        ->post("/organizers/{$organizer->slug}", [
            'image' => UploadedFile::fake()->image('new.jpg', 800, 800),
        ])
        ->assertOk();

    // Old image record removed, a new one created.
    expect($organizer->images()->count())->toBe(1);
    expect($organizer->images()->where('large_image_path', 'like', '%new%')->exists())->toBeFalse();
    expect(Storage::disk('digitalocean')->allFiles())->not->toBeEmpty();
});

test('update is denied to a non-member', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'd']);
    $stranger = User::factory()->create(['type' => 'u']);

    $this->actingAs($stranger)
        ->postJson("/organizers/{$organizer->slug}", [
            'instagramHandle' => 'hacker',
        ])
        ->assertStatus(403);

    expect($organizer->fresh()->instagramHandle)->toBeNull();
});

test('update requires authentication', function () {
    $organizer = Organizer::factory()->create(['status' => 'd']);

    $this->post("/organizers/{$organizer->slug}", [
        'instagramHandle' => 'x',
    ])->assertRedirect('/login');
});

// ----- switchTeam() -----

test('switchTeam updates current_team_id and redirects to hosting events', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'p']);

    $this->actingAs($owner)
        ->post("/teams/switch/{$organizer->slug}")
        ->assertRedirect('/hosting/events');

    expect($owner->fresh()->current_team_id)->toBe($organizer->id);
});

test('switchTeam is denied for a user with no relationship to the organizer', function () {
    $organizer = Organizer::factory()->create(['status' => 'p']);
    $stranger = User::factory()->create(['type' => 'u']);

    $this->actingAs($stranger)
        ->post("/teams/switch/{$organizer->slug}")
        ->assertStatus(403);

    expect($stranger->fresh()->current_team_id)->toBeNull();
});

// ----- teams() -----

test('teams renders the teams view for a user who belongs to an organizer', function () {
    $owner = User::factory()->create(['type' => 'u']);
    Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'p']);

    $this->actingAs($owner)
        ->get('/teams')
        ->assertOk()
        ->assertViewIs('organizers.teams');
});

test('teams renders for a member an admin added who owns no organizer', function () {
    // Regression: the gate checked ownership only, so a person added to a
    // team (organizer_user row, no organizers.user_id) got a 403 here.
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'p']);
    $member = User::factory()->create(['type' => 'g']);
    $organizer->users()->attach($member->id, ['role' => 'moderator']);

    $this->actingAs($member)
        ->get('/teams')
        ->assertOk()
        ->assertViewIs('organizers.teams');
});

test('teams is denied to a user who belongs to no organizer', function () {
    // note: the /teams route is gated by can:viewAny — a regular user with no
    // organizers cannot view it.
    $user = User::factory()->create(['type' => 'u']);

    $this->actingAs($user)
        ->get('/teams')
        ->assertStatus(403);
});

test('teams renders for a moderator regardless of membership', function () {
    $moderator = User::factory()->create(['type' => 'm']);

    $this->actingAs($moderator)
        ->get('/teams')
        ->assertOk()
        ->assertViewIs('organizers.teams');
});

// ----- requestNameChange() -----

test('requestNameChange creates a pending name change request', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create([
        'user_id' => $owner->id,
        'status' => 'p',
        'name' => 'Current Org Name',
    ]);

    $this->actingAs($owner)
        ->postJson("/organizers/{$organizer->slug}/name-change", [
            'requested_name' => 'Fancy New Name',
            'current_name' => 'Current Org Name',
        ])
        ->assertOk();

    $request = NameChangeRequest::first();
    expect($request)->not->toBeNull();
    expect($request->requested_name)->toBe('Fancy New Name');
    expect($request->status)->toBe('pending');
    expect($request->requestable_id)->toBe($organizer->id);
    expect($request->requestable_type)->toBe(Organizer::class);
});

test('requestNameChange missing requested_name returns a 422 with field errors', function () {
    // Validation now runs outside the try/catch, so a missing requested_name surfaces as
    // a clean 422 instead of a swallowed 500.
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'p']);

    $this->actingAs($owner)
        ->postJson("/organizers/{$organizer->slug}/name-change", [
            'current_name' => $organizer->name,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['requested_name']);

    expect(NameChangeRequest::count())->toBe(0);
});

test('requestNameChange with a requested_name over 80 characters returns a 422', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'p']);

    $this->actingAs($owner)
        ->postJson("/organizers/{$organizer->slug}/name-change", [
            'requested_name' => str_repeat('z', 81),
            'current_name' => $organizer->name,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['requested_name']);

    expect(NameChangeRequest::count())->toBe(0);
});

test('requestNameChange is denied to a non-member', function () {
    $owner = User::factory()->create(['type' => 'u']);
    $organizer = Organizer::factory()->create(['user_id' => $owner->id, 'status' => 'p']);
    $stranger = User::factory()->create(['type' => 'u']);

    $this->actingAs($stranger)
        ->postJson("/organizers/{$organizer->slug}/name-change", [
            'requested_name' => 'Hijacked',
            'current_name' => $organizer->name,
        ])
        ->assertStatus(403);

    expect(NameChangeRequest::count())->toBe(0);
});

test('store leaves no organizer behind and says so when its picture fails to upload', function () {
    $user = User::factory()->create(['type' => 'u']);

    // The s3 disk answers a failed write with false, not an exception
    $disk = Mockery::mock(Storage::disk('digitalocean'))->makePartial();
    $disk->shouldReceive('put')->andReturn(false);
    Storage::set('digitalocean', $disk);

    $this->actingAs($user)
        ->postJson('/organizers', [
            'name' => 'Spotty Upload Org',
            'description' => 'We make immersive things.',
            'image' => UploadedFile::fake()->image('logo.jpg', 800, 800),
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['image' => "couldn't be saved"]);

    expect(Organizer::where('name', 'Spotty Upload Org')->exists())->toBeFalse();
    expect($user->fresh()->current_team_id)->toBeNull();
});
