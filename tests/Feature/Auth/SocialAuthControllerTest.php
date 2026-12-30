<?php

use App\Models\User;
use App\Support\Passkeys\PasskeyOffer;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

// SocialAuthController authenticates via Google / GitHub / Apple. We mock the
// Socialite facade so no real OAuth happens, and Http::fake() GitHub's
// /user/emails endpoint. Each callback either creates a new user (type 'g',
// newsletter_type 'n', email_verified_at set) or updates an existing one,
// then logs in and redirect()->intended('/').

/**
 * Build a fake Socialite "Two" user with the given raw claims, so the
 * controller can read $user->user['email_verified'] etc.
 */
function fakeSocialiteUser(array $overrides = []): SocialiteUser
{
    $user = new SocialiteUser;
    $user->map([
        'id' => $overrides['id'] ?? 'provider-id-123',
        'name' => $overrides['name'] ?? 'Ada Lovelace',
        'email' => $overrides['email'] ?? 'ada@example.com',
        'avatar' => $overrides['avatar'] ?? null,
    ]);
    $user->user = $overrides['raw'] ?? ['email_verified' => true];
    $user->token = $overrides['token'] ?? 'gh-token-abc';

    return $user;
}

// ----------------------------------------------------------------------------
// Google
// ----------------------------------------------------------------------------

test('google callback redirects to login when there is no code', function () {
    // note: the controller short-circuits before touching Socialite when the
    // OAuth `code` query param is absent (user cancelled / direct hit).
    $this->get('/auth/google/callback')
        ->assertRedirect(route('login'));

    expect(auth()->check())->toBeFalse();
});

test('google callback rejects an unverified google email', function () {
    Socialite::shouldReceive('driver->stateless->user')
        ->andReturn(fakeSocialiteUser([
            'email' => 'unverified@example.com',
            'raw' => ['email_verified' => false],
        ]));

    $this->get('/auth/google/callback?code=abc')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('error');

    expect(auth()->check())->toBeFalse();
    expect(User::where('email', 'unverified@example.com')->exists())->toBeFalse();
});

test('google callback rejects when the email_verified claim is missing', function () {
    // note: missing claim defaults to false (defense-in-depth), so it's rejected.
    Socialite::shouldReceive('driver->stateless->user')
        ->andReturn(fakeSocialiteUser([
            'email' => 'noclaim@example.com',
            'raw' => [],
        ]));

    $this->get('/auth/google/callback?code=abc')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('error');

    expect(auth()->check())->toBeFalse();
    expect(User::where('email', 'noclaim@example.com')->exists())->toBeFalse();
});

test('google callback creates a new user with general defaults and logs them in', function () {
    Socialite::shouldReceive('driver->stateless->user')
        ->andReturn(fakeSocialiteUser([
            'id' => 'google-999',
            'name' => 'New Googler',
            'email' => 'newgoogler@example.com',
            'raw' => ['email_verified' => true],
        ]));

    $this->get('/auth/google/callback?code=abc')
        ->assertRedirect('/');

    $user = User::where('email', 'newgoogler@example.com')->first();
    expect($user)->not->toBeNull();
    expect($user->provider)->toBe('google');
    expect($user->provider_id)->toBe('google-999');
    expect($user->type)->toBe('g');
    expect($user->newsletter_type)->toBe('n');
    expect($user->silence)->toBe('n');
    expect($user->email_verified_at)->not->toBeNull();
    $this->assertAuthenticatedAs($user);
});

test('google callback stores the avatar on a new user when present', function () {
    Socialite::shouldReceive('driver->stateless->user')
        ->andReturn(fakeSocialiteUser([
            'email' => 'avatar@example.com',
            'avatar' => 'https://cdn.example.com/pic.png',
            'raw' => ['email_verified' => true],
        ]));

    $this->get('/auth/google/callback?code=abc')->assertRedirect('/');

    $user = User::where('email', 'avatar@example.com')->first();
    expect($user->largeImagePath)->toBe('https://cdn.example.com/pic.png');
    expect($user->thumbImagePath)->toBe('https://cdn.example.com/pic.png');
});

test('google callback links an existing user and logs them in', function () {
    $existing = User::factory()->create([
        'email' => 'existing@example.com',
        'provider' => null,
        'provider_id' => null,
    ]);

    Socialite::shouldReceive('driver->stateless->user')
        ->andReturn(fakeSocialiteUser([
            'id' => 'google-link-1',
            'email' => 'existing@example.com',
            'raw' => ['email_verified' => true],
        ]));

    $this->get('/auth/google/callback?code=abc')->assertRedirect('/');

    $existing->refresh();
    expect($existing->provider)->toBe('google');
    expect($existing->provider_id)->toBe('google-link-1');
    expect($existing->email_verified_at)->not->toBeNull();
    $this->assertAuthenticatedAs($existing);
    // No duplicate row created.
    expect(User::where('email', 'existing@example.com')->count())->toBe(1);
});

test('google sign-in offers a passkey next, unless the user already has one', function () {
    $user = User::factory()->create(['email' => 'existing@example.com']);

    Socialite::shouldReceive('driver->stateless->user')
        ->andReturn(fakeSocialiteUser([
            'email' => 'existing@example.com',
            'raw' => ['email_verified' => true],
        ]));

    $this->get('/auth/google/callback?code=abc')->assertRedirect('/');
    expect(session(PasskeyOffer::SESSION_KEY))->toBeTrue();

    auth()->logout();
    $this->flushSession();
    $user->passkeys()->create(['name' => 'Phone', 'credential_id' => 'abc', 'credential' => []]);

    $this->get('/auth/google/callback?code=abc')->assertRedirect('/');
    expect(session(PasskeyOffer::SESSION_KEY))->toBeNull();
});

test('google callback redirects to login when socialite throws', function () {
    Socialite::shouldReceive('driver->stateless->user')
        ->andThrow(new \Exception('OAuth blew up'));

    $this->get('/auth/google/callback?code=abc')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('error');

    expect(auth()->check())->toBeFalse();
});

// ----------------------------------------------------------------------------
// GitHub
// ----------------------------------------------------------------------------

test('github callback rejects when no primary+verified email exists', function () {
    Socialite::shouldReceive('driver->user')
        ->andReturn(fakeSocialiteUser([
            'id' => 'gh-1',
            'email' => 'ghdefault@example.com',
            'token' => 'gh-token-1',
        ]));

    // Primary but NOT verified -> controller refuses.
    Http::fake([
        'api.github.com/user/emails' => Http::response([
            ['email' => 'ghdefault@example.com', 'primary' => true, 'verified' => false],
        ], 200),
    ]);

    $this->get('/auth/github/callback')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('error');

    expect(auth()->check())->toBeFalse();
    expect(User::where('email', 'ghdefault@example.com')->exists())->toBeFalse();
});

test('github callback rejects when the emails endpoint returns non-2xx', function () {
    Socialite::shouldReceive('driver->user')
        ->andReturn(fakeSocialiteUser([
            'email' => 'ghfail@example.com',
            'token' => 'gh-token-2',
        ]));

    Http::fake([
        'api.github.com/user/emails' => Http::response([], 401),
    ]);

    $this->get('/auth/github/callback')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('error');

    expect(auth()->check())->toBeFalse();
});

test('github callback creates a new user bound to the verified primary email', function () {
    // note: the controller binds the account to the verified primary email from
    // /user/emails, NOT the default email Socialite returned.
    Socialite::shouldReceive('driver->user')
        ->andReturn(fakeSocialiteUser([
            'id' => 'gh-new-1',
            'name' => 'Octo Cat',
            'email' => 'public@example.com',
            'avatar' => 'https://avatars.github.com/u/1',
            'token' => 'gh-token-3',
        ]));

    Http::fake([
        'api.github.com/user/emails' => Http::response([
            ['email' => 'public@example.com', 'primary' => false, 'verified' => true],
            ['email' => 'verified-primary@example.com', 'primary' => true, 'verified' => true],
        ], 200),
    ]);

    $this->get('/auth/github/callback')->assertRedirect('/');

    expect(User::where('email', 'public@example.com')->exists())->toBeFalse();
    $user = User::where('email', 'verified-primary@example.com')->first();
    expect($user)->not->toBeNull();
    expect($user->provider)->toBe('github');
    expect($user->provider_id)->toBe('gh-new-1');
    expect($user->type)->toBe('g');
    expect($user->newsletter_type)->toBe('n');
    expect($user->largeImagePath)->toBe('https://avatars.github.com/u/1');
    $this->assertAuthenticatedAs($user);
});

test('github callback falls back to nickname when name is null', function () {
    Socialite::shouldReceive('driver->user')
        ->andReturn(tap(fakeSocialiteUser([
            'id' => 'gh-nick-1',
            'email' => 'whatever@example.com',
            'token' => 'gh-token-4',
        ]), function (SocialiteUser $u) {
            $u->name = null;
            $u->nickname = 'octocat';
        }));

    Http::fake([
        'api.github.com/user/emails' => Http::response([
            ['email' => 'nick@example.com', 'primary' => true, 'verified' => true],
        ], 200),
    ]);

    $this->get('/auth/github/callback')->assertRedirect('/');

    $user = User::where('email', 'nick@example.com')->first();
    expect($user->name)->toBe('octocat');
});

test('github callback links an existing user found by the verified email', function () {
    $existing = User::factory()->create([
        'email' => 'ghexisting@example.com',
        'provider' => null,
    ]);

    Socialite::shouldReceive('driver->user')
        ->andReturn(fakeSocialiteUser([
            'id' => 'gh-link-1',
            'email' => 'something-else@example.com',
            'token' => 'gh-token-5',
        ]));

    Http::fake([
        'api.github.com/user/emails' => Http::response([
            ['email' => 'ghexisting@example.com', 'primary' => true, 'verified' => true],
        ], 200),
    ]);

    $this->get('/auth/github/callback')->assertRedirect('/');

    $existing->refresh();
    expect($existing->provider)->toBe('github');
    expect($existing->provider_id)->toBe('gh-link-1');
    $this->assertAuthenticatedAs($existing);
    expect(User::where('email', 'ghexisting@example.com')->count())->toBe(1);
});

test('github callback redirects to login when socialite throws', function () {
    Socialite::shouldReceive('driver->user')
        ->andThrow(new \Exception('gh oauth failure'));

    $this->get('/auth/github/callback')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('error');

    expect(auth()->check())->toBeFalse();
});

// ----------------------------------------------------------------------------
// Redirect entry points (smoke: they should issue an OAuth redirect, not 500)
// ----------------------------------------------------------------------------

test('google redirect issues a redirect response', function () {
    Socialite::shouldReceive('driver->with->stateless->redirect')
        ->andReturn(redirect('https://accounts.google.com/o/oauth2/auth'));

    $this->get('/auth/google')->assertRedirect('https://accounts.google.com/o/oauth2/auth');
});

test('github redirect issues a redirect response', function () {
    Socialite::shouldReceive('driver->scopes->redirect')
        ->andReturn(redirect('https://github.com/login/oauth/authorize'));

    $this->get('/auth/github')->assertRedirect('https://github.com/login/oauth/authorize');
});

// ----------------------------------------------------------------------------
// Apple
// ----------------------------------------------------------------------------
// note: Apple's callback is a POST (form_post response mode) and is CSRF-exempt. Because that
// POST is cross-site, the SameSite=lax session cookie isn't sent, so the controller defends the
// callback two ways: (1) a single-use server-side `state` (redirectToApple() mints it into the
// cache; handleAppleCallback() consumes it with Cache::pull), and (2) a SameSite=None
// `apple_oauth_state` binding cookie that must come back and match the posted state — binding the
// flow to the browser that started it (login-CSRF defense). Tests seed the cache marker via
// seedAppleState() and present the binding cookie via withCookie(). The real OAuth handshake needs
// live Apple credentials + a deployed HTTPS environment, so only the callback logic is covered.

// Seed a single-use Apple state token and return it, mirroring redirectToApple()'s cache marker.
function seedAppleState(string $state = 'apple-test-state'): string
{
    cache()->put('apple_oauth_state:'.$state, true, now()->addMinutes(10));

    return $state;
}

test('apple redirect issues a redirect response and sets the binding cookie', function () {
    Socialite::shouldReceive('driver->stateless->cookieNonce->scopes->with->redirect')
        ->andReturn(redirect('https://appleid.apple.com/auth/authorize'));

    $this->get('/auth/apple')
        ->assertRedirect('https://appleid.apple.com/auth/authorize')
        ->assertCookie('apple_oauth_state'); // browser-binding cookie is set at redirect time
});

test('apple callback creates a new user with general defaults and logs them in', function () {
    $state = seedAppleState();
    Socialite::shouldReceive('driver->stateless->cookieNonce->user')
        ->andReturn(fakeSocialiteUser([
            'id' => 'apple-001',
            'name' => 'Tim Appleseed',
            'email' => 'newapple@example.com',
            'raw' => ['email_verified' => true],
        ]));

    $this->withCookie('apple_oauth_state', $state)
        ->post('/auth/apple/callback', ['state' => $state])
        ->assertRedirect('/');

    $user = User::where('email', 'newapple@example.com')->first();
    expect($user)->not->toBeNull();
    expect($user->provider)->toBe('apple');
    expect($user->provider_id)->toBe('apple-001');
    expect($user->type)->toBe('g');
    expect($user->newsletter_type)->toBe('n');
    expect($user->email_verified_at)->not->toBeNull();
    $this->assertAuthenticatedAs($user);
});

test('apple callback accepts the historical string "true" email_verified claim', function () {
    $state = seedAppleState();
    Socialite::shouldReceive('driver->stateless->cookieNonce->user')
        ->andReturn(fakeSocialiteUser([
            'email' => 'stringclaim@example.com',
            'raw' => ['email_verified' => 'true'],
        ]));

    $this->withCookie('apple_oauth_state', $state)
        ->post('/auth/apple/callback', ['state' => $state])
        ->assertRedirect('/');

    expect(User::where('email', 'stringclaim@example.com')->exists())->toBeTrue();
});

test('apple callback rejects an unverified apple email', function () {
    $state = seedAppleState();
    Socialite::shouldReceive('driver->stateless->cookieNonce->user')
        ->andReturn(fakeSocialiteUser([
            'email' => 'unverified-apple@example.com',
            'raw' => ['email_verified' => false],
        ]));

    $this->withCookie('apple_oauth_state', $state)
        ->post('/auth/apple/callback', ['state' => $state])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('error');

    expect(auth()->check())->toBeFalse();
    expect(User::where('email', 'unverified-apple@example.com')->exists())->toBeFalse();
});

test('apple callback links an existing user and logs them in', function () {
    $existing = User::factory()->create([
        'email' => 'existing-apple@example.com',
        'provider' => null,
        'provider_id' => null,
    ]);

    $state = seedAppleState();
    Socialite::shouldReceive('driver->stateless->cookieNonce->user')
        ->andReturn(fakeSocialiteUser([
            'id' => 'apple-link-1',
            'email' => 'existing-apple@example.com',
            'raw' => ['email_verified' => true],
        ]));

    $this->withCookie('apple_oauth_state', $state)
        ->post('/auth/apple/callback', ['state' => $state])
        ->assertRedirect('/');

    $existing->refresh();
    expect($existing->provider)->toBe('apple');
    expect($existing->provider_id)->toBe('apple-link-1');
    $this->assertAuthenticatedAs($existing);
});

test('apple callback rejects a missing or forged state without touching socialite', function () {
    // Never call Socialite if state validation fails — a forged callback must be turned
    // away before we trust any token. (Mockery would error if the driver were invoked.)
    Socialite::shouldReceive('driver')->never();

    // No state param at all.
    $this->post('/auth/apple/callback')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('error');

    // A state we never issued.
    $this->post('/auth/apple/callback', ['state' => 'not-a-real-state'])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('error');

    expect(auth()->check())->toBeFalse();
    expect(User::count())->toBe(0);
});

test('apple callback rejects a state not bound to this browser (login-CSRF defense)', function () {
    // The core login-CSRF attack: an attacker mints a valid state by starting their OWN flow
    // (it lands in the shared cache), then lures a victim into POSTing that state + a code.
    // The victim's browser never received the binding cookie, so the flow is rejected and the
    // attacker can't log the victim into the attacker's account.
    $state = seedAppleState('attacker-minted-state');
    Socialite::shouldReceive('driver')->never();

    // State is present and cached, but NO binding cookie comes back with this browser.
    $this->post('/auth/apple/callback', ['state' => $state])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('error');

    expect(auth()->check())->toBeFalse();
    expect(User::count())->toBe(0);
});

test('apple callback rejects a binding cookie that does not match the state', function () {
    // A binding cookie is present but for a different state — also rejected (no token exchange).
    $state = seedAppleState('the-real-state');
    Socialite::shouldReceive('driver')->never();

    $this->withCookie('apple_oauth_state', 'a-different-state')
        ->post('/auth/apple/callback', ['state' => $state])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('error');

    expect(auth()->check())->toBeFalse();
});

test('apple callback state is single-use and cannot be replayed', function () {
    $state = seedAppleState('replay-state');
    Socialite::shouldReceive('driver->stateless->cookieNonce->user')
        ->andReturn(fakeSocialiteUser([
            'id' => 'apple-replay',
            'email' => 'replay@example.com',
            'raw' => ['email_verified' => true],
        ]));

    // First use (state + matching binding cookie) succeeds and consumes the state.
    $this->withCookie('apple_oauth_state', $state)
        ->post('/auth/apple/callback', ['state' => $state])
        ->assertRedirect('/');
    expect(User::where('email', 'replay@example.com')->exists())->toBeTrue();

    // Replaying the same captured state + cookie is rejected (Cache::pull already consumed it).
    auth()->logout();
    $this->withCookie('apple_oauth_state', $state)
        ->post('/auth/apple/callback', ['state' => $state])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('error');
    expect(auth()->check())->toBeFalse();
});

/**
 * Run the whole Apple sign-in through the real provider package, faking only
 * Apple's two HTTP answers: its public keys and the code exchange. $nonce sees
 * the nonce the redirect sent and returns the one Apple signs into the token.
 */
function appleRoundTrip(?Closure $nonce = null): \Illuminate\Testing\TestResponse
{
    config()->set('services.apple', [
        'client_id' => 'com.example.ei',
        'client_secret' => 'secret',
        'redirect' => 'https://ei.test/auth/apple/callback',
    ]);

    $redirect = test()->get('/auth/apple');
    parse_str(parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $sent);

    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    $rsa = openssl_pkey_get_details($key)['rsa'];
    $b64 = fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    cache()->put('socialite:Apple-JWKSet', ['keys' => [[
        'kty' => 'RSA', 'kid' => 'test', 'use' => 'sig', 'alg' => 'RS256', 'n' => $b64($rsa['n']), 'e' => $b64($rsa['e']),
    ]]], 300);

    $token = \Firebase\JWT\JWT::encode([
        'iss' => 'https://appleid.apple.com',
        'aud' => 'com.example.ei',
        'iat' => time(),
        'exp' => time() + 600,
        'sub' => 'apple-real-1',
        'email' => 'real-apple@example.com',
        'email_verified' => true,
        'nonce' => $nonce ? $nonce($sent['nonce']) : $sent['nonce'],
    ], $key, 'RS256', 'test');

    // The manager keeps the driver it built, holding the first request; each real request builds its own.
    app()->rebinding('request', function () use ($token) {
        Socialite::forgetDrivers();
        Socialite::driver('apple')->setHttpClient(new \GuzzleHttp\Client(['handler' => new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, [], json_encode(['access_token' => 'a', 'expires_in' => 3600, 'id_token' => $token])),
        ])]));
    });

    // Only the two SameSite=None cookies ride Apple's cross-site POST; the session does not.
    test()->flushSession();
    foreach (['apple_oauth_state', 'socialite_apple_nonce'] as $name) {
        test()->withCookie($name, $redirect->getCookie($name)->getValue());
    }

    return test()->post('/auth/apple/callback', ['state' => $sent['state'], 'code' => 'abc']);
}

test('apple sign-in works end to end through the real provider', function () {
    appleRoundTrip()->assertRedirect('/')->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs(User::where('email', 'real-apple@example.com')->firstOrFail());
});

test('apple sign-in refuses a token signed for another login attempt', function () {
    appleRoundTrip(fn (string $nonce) => 'someone-elses-nonce')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('error');

    expect(auth()->check())->toBeFalse()->and(User::count())->toBe(0);
});
