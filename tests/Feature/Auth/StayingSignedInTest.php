<?php

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Signing in for real, then coming back. `actingAs()` skips the session keys
 * and the remember-me cookie that signing in writes, so these go through the
 * login code and carry the browser's cookies from one request to the next.
 */
function signInWithCode(User $user): Illuminate\Testing\TestResponse
{
    Cache::put("login_code_{$user->email}", ['code' => '123456', 'user_id' => $user->id], now()->addMinutes(15));

    return test()->postJson('/login/verify', ['email' => $user->email, 'code' => '123456'])->assertOk();
}

/** The next request arrives at a fresh PHP process: nobody is loaded yet. */
function nextRequest(): void
{
    Auth::forgetGuards();
}

test('someone who signs in stays signed in on the calls our pages make', function (?string $password) {
    $user = User::factory()->create(['password' => $password]);
    $session = signInWithCode($user)->getCookie(config('session.cookie'))->getValue();

    // Twice: the first call stores its own copy of the check for the second.
    foreach ([1, 2] as $call) {
        nextRequest();

        $this->withCredentials()
            ->withCookie(config('session.cookie'), $session)
            ->withHeader('Referer', config('app.url').'/')
            ->getJson('/api/account-settings/login-security')
            ->assertOk();
    }
})->with([
    'an old account with a password' => ['$2y$04$'.str_repeat('b', 53)],
    'an account without one' => [null],
]);

test('a remember-me cookie still signs its owner in', function (?string $password, Closure $lastPart) {
    $user = User::factory()->create(['password' => $password]);
    $user->forceFill(['remember_token' => str_repeat('a', 60)])->save();

    $cookie = $user->id.'|'.$user->remember_token.'|'.$lastPart($password);

    $this->withCookie(Auth::guard('web')->getRecallerName(), $cookie)->get('/')->assertOk();

    $this->assertAuthenticatedAs($user);
})->with([
    // Laravel wrote the stored password itself here until 12.45, so an account
    // without one got an empty last part. Those cookies last over a year.
    'no password, older cookie' => [null, fn () => ''],
    'no password, current cookie' => [null, fn () => Auth::guard('web')->hashPasswordForCookie('')],
    'password, older cookie' => ['$2y$04$'.str_repeat('b', 53), fn ($password) => $password],
    'password, current cookie' => ['$2y$04$'.str_repeat('b', 53), fn ($password) => Auth::guard('web')->hashPasswordForCookie($password)],
]);

test('a remember-me cookie whose last part is wrong signs nobody in', function (?string $password) {
    $user = User::factory()->create(['password' => $password]);
    $user->forceFill(['remember_token' => str_repeat('a', 60)])->save();

    $this->withCookie(Auth::guard('web')->getRecallerName(), $user->id.'|'.$user->remember_token.'|wrong')
        ->get('/')
        ->assertOk();

    $this->assertGuest();
})->with([
    'an account with a password' => ['$2y$04$'.str_repeat('b', 53)],
    'an account without one' => [null],
]);

test('a session from before the update stays signed in', function (?string $password, ?string $stored) {
    $user = User::factory()->create(['password' => $password]);
    $session = signInWithCode($user)->getCookie(config('session.cookie'))->getValue();

    // The older Sanctum kept the password column itself here.
    session()->put('password_hash_web', $stored);
    session()->save();
    nextRequest();

    $this->withCredentials()
        ->withCookie(config('session.cookie'), $session)
        ->withHeader('Referer', config('app.url').'/')
        ->getJson('/api/account-settings/login-security')
        ->assertOk();
})->with([
    'with a password' => ['$2y$04$'.str_repeat('b', 53), '$2y$04$'.str_repeat('b', 53)],
    'without one' => [null, null],
    'without one, saved mid-deploy' => [null, ''],
]);
