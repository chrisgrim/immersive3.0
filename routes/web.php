<?php

use App\Http\Controllers\AccountSettingsController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\CollectionController;
use App\Http\Controllers\Creation\EventCreditController;
use App\Http\Controllers\Creation\EventLinkRequestController;
use App\Http\Controllers\Creation\HostCollectionController;
use App\Http\Controllers\Creation\HostController;
use App\Http\Controllers\Creation\HostEventController;
use App\Http\Controllers\Creation\HostProjectController;
use App\Http\Controllers\Creation\HostVenueController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\IndexController;
use App\Http\Controllers\NotificationsController;
use App\Http\Controllers\OrganizerController;
use App\Http\Controllers\SavedSearchController;
use App\Http\Controllers\Search\ListingsController;
use App\Http\Controllers\User\ConversationsController;
use App\Http\Controllers\User\ProfilesController;
use App\Http\Controllers\VenueController;
use App\Models\EventCollection;
use App\Models\SlugRedirect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public Routes
|--------------------------------------------------------------------------
*/

Route::GET('/', [IndexController::class, 'index'])->name('home');
// Throttled since 2026-09-04: this page can render up to ten pages of
// results in one request (ListingsController::MAX_INITIAL_PAGES) and the
// API route already has a per-IP limit; a crawler must not get an
// unmetered way to the same work.
Route::GET('/index/search', [ListingsController::class, 'index'])->middleware('throttle:120,1,web35:')->name('search');
// What's New: every current event, the ones an admin featured first. Takes
// only ?page; searching or filtering from it goes to /index/search.
Route::GET('/whatsnew', [ListingsController::class, 'whatsNew'])->middleware('throttle:120,1,web39:')->name('whatsnew');
// A guest's recent search from the nav dropdown (kept in their browser, see
// SavedSearchController::replay), turned into the results URL.
Route::GET('/index/search/replay', [SavedSearchController::class, 'replay'])->middleware('throttle:60,1,web38:')->name('search.replay');

// Primary canonical routes
Route::GET('/events/{event}', [EventController::class, 'show'])->name('events.show');
Route::GET('/events/{project}/{instance}', [EventController::class, 'instance'])->name('events.instance');
Route::GET('/organizers/{organizer}', [OrganizerController::class, 'show'])
    ->missing(function (Request $request) {
        // A renamed organizer's old address follows it.
        $destination = SlugRedirect::where('path', ltrim($request->path(), '/'))->first()?->destination();

        abort_unless($destination !== null, 404);

        return redirect(...$destination);
    })
    ->name('organizers.show');

Route::GET('/venues/{venue}', [VenueController::class, 'show'])->name('venues.show');
// A festival's page, and a collection's (Everything Immersive's own lists).
// One controller, told which kind by the route; the addresses are spelled
// once, in EventCollection::PATHS (/festival/..., /series/...).
Route::GET('/'.EventCollection::PATHS[EventCollection::KIND_FESTIVAL].'/{slug}', [CollectionController::class, 'show'])->defaults('kind', EventCollection::KIND_FESTIVAL)->name('festival.show');
Route::GET('/'.EventCollection::PATHS[EventCollection::KIND_COLLECTION].'/{slug}', [CollectionController::class, 'show'])->defaults('kind', EventCollection::KIND_COLLECTION)->name('series.show');

// Redirect singular versions to plural with 301 redirects
Route::GET('/event/{slug}', function ($slug) {
    return redirect('/events/'.$slug, 301);
});
Route::GET('/organizer/{slug}', function ($slug) {
    return redirect('/organizers/'.$slug, 301);
});

// Legal and Site Information Pages
Route::view('/terms', 'terms')->name('terms');
Route::view('/privacy', 'privacy')->name('privacy');
Route::view('/sitemap', 'sitemap')->name('sitemap');
Route::view('/help', 'help')->name('help');

// What's new on EI: posts are Markdown files in resources/changelog.
Route::get('/changelog', [App\Http\Controllers\ChangelogController::class, 'index'])->name('changelog');
Route::get('/changelog/{slug}', [App\Http\Controllers\ChangelogController::class, 'show'])->where('slug', '[a-z0-9-]+')->name('changelog.show');

// Public profile viewing — ProfilesController::show() is already guest-aware
// ($isOwner is false for a guest/other viewer, and the Blade view guards
// every owner-only bit behind auth()->check()), and there's a dedicated
// unauthenticated API route group for a viewed-by-someone-else profile's
// public extras (routes/api.php, the "profile.*" group without auth:sanctum).
// This was the one piece still gating the page itself behind login.
//
// The optional /{tab?}/{itemKey?} segments are the Dashboard-into-Profile
// consolidation's URL scheme (Liked Events / Saved Searches move under here
// as more owner-only sidebar sections) — same tab|itemKey shape the old
// /dashboard/{tab?}/{itemKey?} route used. Constrained the same way so a
// malformed URL 404s instead of silently mis-parsing as a profile lookup.
Route::prefix('users')->name('users.')->group(function () {
    Route::get('/{user}/{tab?}/{itemKey?}', [ProfilesController::class, 'show'])
        ->where('tab', 'events|search-preferences')
        ->where('itemKey', '[a-zA-Z0-9-]+')
        ->name('show');
});

// XML Sitemap for SEO
Route::get('/sitemap.xml', [App\Http\Controllers\SitemapController::class, 'index'])->name('sitemap.xml');

/*
|--------------------------------------------------------------------------
| Protected Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth'])->group(function () {
    // Basic auth routes (no email verification needed)
    Route::view('/menu', 'nav.menu-mobile')->name('menu');

    // Dashboard is retired — Liked Events / Saved Searches now live on
    // Profile (see users.show above). Old links/bookmarks still work via a
    // permanent redirect to the equivalent /users/{id}/... URL, same
    // pattern as the /event/{slug} -> /events/{slug} redirect near the top
    // of this file.
    Route::get('/dashboard/{tab?}/{itemKey?}', function (\Illuminate\Http\Request $request, $tab = null, $itemKey = null) {
        $path = '/users/'.$request->user()->id;
        if ($tab) {
            $path .= '/'.$tab;
            if ($itemKey) {
                $path .= '/'.$itemKey;
            }
        }

        return redirect($path, 301);
    })
        ->where('tab', 'events|search-preferences')
        ->where('itemKey', '[a-zA-Z0-9-]+')
        ->name('hub.index');

    // Account Settings shell — Personal info / Login & security / Privacy / Notifications.
    // Same tab-in-path pattern as the Hub above.
    Route::get('/account-settings/{tab?}', [AccountSettingsController::class, 'index'])
        ->where('tab', 'personal-info|login-security|privacy|notifications|api-keys')
        ->name('account-settings.index');

    Route::get('/notifications', [NotificationsController::class, 'index'])
        ->name('notifications.index');

    Route::prefix('users')->name('users.')->group(function () {
        Route::get('/{user}/edit', [ProfilesController::class, 'edit'])->name('edit')->middleware('can:update,user');
        Route::post('/{user}', [ProfilesController::class, 'update'])->name('update')->middleware('can:update,user');
        // Self-account deletion is implemented (ProfilesController@destroy detaches the
        // user's conversations, then deletes them) but intentionally not exposed yet.
        // Uncomment to enable a "delete my account" action:
        // Route::delete('/{user}', [ProfilesController::class, 'destroy'])->name('destroy')->middleware('can:update,user');
    });

    // Routes requiring email verification
    Route::middleware(['verified'])->group(function () {
        // API tokens for the MCP server (moderator-only until MCP_PUBLIC)
        Route::prefix('settings')->middleware('mcp.tokens')->group(function () {
            Route::get('/api-tokens', [\App\Http\Controllers\User\ApiTokenController::class, 'index'])->name('api-tokens.index');
            Route::get('/api-tokens/list', [\App\Http\Controllers\User\ApiTokenController::class, 'list'])->name('api-tokens.list');
            Route::post('/api-tokens', [\App\Http\Controllers\User\ApiTokenController::class, 'store'])->middleware('throttle:10,1,web145:')->name('api-tokens.store');
            Route::delete('/api-tokens/{tokenId}', [\App\Http\Controllers\User\ApiTokenController::class, 'destroy'])->name('api-tokens.destroy');
        });

        // Organizer Management
        Route::prefix('organizers')->name('organizers.')->middleware('can:edit,organizer')->group(function () {
            Route::GET('/{organizer}/edit', [OrganizerController::class, 'edit'])->name('edit');
            Route::POST('/{organizer}', [OrganizerController::class, 'update'])->name('update');
            Route::POST('/{organizer}/name-change', [OrganizerController::class, 'requestNameChange'])
                ->middleware('throttle:5,60,web154:')
                ->name('name.change');
            Route::POST('/{organizer}/submit', [OrganizerController::class, 'submit'])->name('submit');
        });

        // Venue Management: the same addresses as an organizer's (/venues/{venue}/edit),
        // for the team that keeps the venue, and admins and moderators (VenuePolicy).
        Route::prefix('venues')->name('venues.')->middleware('can:update,venue')->controller(HostVenueController::class)->group(function () {
            Route::GET('/{venue}/edit', 'edit')->name('edit');
            Route::GET('/{venue}/setup', 'setup')->name('setup');
            Route::POST('/{venue}/submit', 'submit')->name('submit');
            Route::DELETE('/{venue}', 'destroy')->name('destroy');
            Route::POST('/{venue}', 'update')->name('update');
            Route::POST('/{venue}/photos', 'photos')->name('photos');
        });

        // Keep store outside since anyone can create
        Route::POST('/organizers', [OrganizerController::class, 'store'])->name('organizers.store');

        // Team Management
        Route::prefix('teams')->name('teams.')->group(function () {
            Route::GET('/', [OrganizerController::class, 'teams'])->name('index')->middleware('can:viewAny,App\Models\Organizer');
            Route::POST('/switch/{organizer}', [OrganizerController::class, 'switchTeam'])->name('switch')->middleware('can:switchTeam,organizer');
        });

        // Hosting & Event Management
        Route::prefix('hosting')->name('hosting.')->group(function () {
            // Routes that don't require hosting permissions
            Route::GET('/getting-started', [HostController::class, 'intro'])->name('intro');
            Route::GET('/events', [HostController::class, 'show'])->name('dashboard');
            Route::GET('/venues', [HostVenueController::class, 'index'])->name('venues');
            Route::GET('/venues/new', [HostVenueController::class, 'create'])->name('venues.create');
            Route::POST('/venues', [HostVenueController::class, 'store'])->name('venues.store')->middleware('throttle:20,60,web186:');
            // Festivals, as venues: the pages you keep, and Add a festival
            // (admins, and the team of an organizer invited through the MCP
            // tool allow-festivals: EventCollectionPolicy::create).
            Route::GET('/festivals', [HostCollectionController::class, 'index'])->name('festivals');
            Route::GET('/festivals/new', [HostCollectionController::class, 'create'])->name('festivals.create');
            Route::POST('/festivals', [HostCollectionController::class, 'store'])->name('festivals.store')->middleware('throttle:20,60,web199:');

            // Collections, the same screens: admins only (the policy again,
            // asked by the controller with the kind the route gives).
            Route::GET('/collections', [HostCollectionController::class, 'index'])->defaults('kind', EventCollection::KIND_COLLECTION)->name('lists');
            Route::GET('/collections/new', [HostCollectionController::class, 'create'])->defaults('kind', EventCollection::KIND_COLLECTION)->name('lists.create');
            Route::POST('/collections', [HostCollectionController::class, 'store'])->defaults('kind', EventCollection::KIND_COLLECTION)->name('lists.store')->middleware('throttle:20,60,web199:');

            // The editor, at /hosting/festival/{slug} and /hosting/series/{slug}.
            // A festival: the team of the organizer that keeps it, and staff.
            // A collection: admins (EventCollectionPolicy::edit).
            // Outside can:host, as the Festivals page is: an older owner with
            // no organizer_user row keeps the page too.
            foreach (EventCollection::PATHS as $kind => $path) {
                Route::prefix($path)->name($kind.'.')->controller(HostCollectionController::class)->middleware('can:edit,collection')->group(function () {
                    Route::GET('/{collection}/edit', 'edit')->name('edit');
                    Route::POST('/{collection}', 'update')->name('update');
                    // A page sent back goes to the moderators again.
                    Route::POST('/{collection}/submit', 'submit')->name('submit');
                    // Admins only, on the editor: the address, who keeps it, and taking it down.
                    Route::POST('/{collection}/settings', 'settings')->name('settings')->middleware('can:update,collection');
                    Route::DELETE('/{collection}', 'destroy')->name('destroy')->middleware('can:delete,collection');
                    Route::POST('/{collection}/photos', 'photos')->name('photos');
                    Route::GET('/{collection}/events', 'searchEvents')->name('events.search');
                    Route::POST('/{collection}/order', 'orderLists')->name('order');
                    Route::POST('/{collection}/editions', 'storeEdition')->name('editions.store');
                    Route::POST('/{collection}/editions/{edition}', 'updateEdition')->name('editions.update');
                    Route::DELETE('/{collection}/editions/{edition}', 'destroyEdition')->name('editions.destroy');
                    Route::POST('/{collection}/editions/{edition}/current', 'makeCurrent')->name('editions.current');
                    Route::POST('/{collection}/editions/{edition}/events', 'addEvent')->name('editions.events.store');
                    Route::POST('/{collection}/editions/{edition}/order', 'orderEvents')->name('editions.events.order');
                    Route::DELETE('/{collection}/editions/{edition}/events/{event}', 'removeEvent')->whereNumber('event')->name('editions.events.destroy');
                });
            }

            // Routes that require hosting permissions (user must have teams)
            Route::middleware('can:host,App\Models\Event')->group(function () {
                Route::prefix('event')->name('event.')->group(function () {
                    Route::POST('/create', [HostEventController::class, 'create'])->name('create');
                    Route::GET('/user/has-created-events', [HostEventController::class, 'hasCreatedEvents'])->name('user.has-created-events');

                    Route::middleware('can:manage,event')->group(function () {
                        Route::GET('/{event}/edit', [HostEventController::class, 'edit'])->name('edit');
                        Route::POST('/{event}/submit', [HostEventController::class, 'submit'])->name('submit');
                        Route::DELETE('/{event}', [HostEventController::class, 'destroy'])->name('destroy');
                        Route::POST('/{event}/name-change', [HostEventController::class, 'nameChange'])->name('name.change');
                        Route::GET('/{event}/show-runs', [EventLinkRequestController::class, 'choices'])->name('show-runs');
                        Route::POST('/{event}/link-request', [EventLinkRequestController::class, 'store'])->name('link-request.store');
                        Route::DELETE('/{event}/link-request', [EventLinkRequestController::class, 'destroy'])->name('link-request.destroy');
                        Route::POST('/{event}/link-request/confirm', [EventLinkRequestController::class, 'confirm'])->name('link-request.confirm');
                    });
                });

                // Outside can:manage,event: keeping a show's page is not
                // managing its runs (ProjectPolicy).
                // Called a show run everywhere people see it (the code says project).
                Route::prefix('show-runs')->name('projects.')->controller(HostProjectController::class)->group(function () {
                    Route::GET('/{project}/edit', 'edit')->name('edit')->middleware('can:edit,project');
                    Route::POST('/{project}', 'update')->name('update')->middleware('can:edit,project');
                    Route::POST('/{project}/photos', 'photos')->name('photos')->middleware('can:edit,project');
                    Route::GET('/{project}/link-requests', 'linkRequests')->name('link-requests')->middleware('can:decideLink,project');
                    Route::POST('/{project}/link-requests/{linkRequest}/approve', 'approveLink')->name('link-requests.approve')->middleware('can:decideLink,project');
                    Route::POST('/{project}/link-requests/{linkRequest}/reject', 'rejectLink')->name('link-requests.reject')->middleware('can:decideLink,project');
                    Route::DELETE('/{project}/instances/{event}', 'unlink')->name('instances.destroy')->middleware('can:decideLink,project');
                });
                // The old address, from emails sent before the rename.
                Route::redirect('/projects/{slug}/edit', '/hosting/show-runs/{slug}/edit', 301)->name('projects.old-edit');
            });

            // Outside can:host too: curators add cast to any run and are on
            // no team. CreditPolicy decides each of these.
            Route::prefix('event')->name('event.')->controller(EventCreditController::class)->group(function () {
                Route::GET('/{event}/credits', 'index')->name('credits.index');
                Route::POST('/{event}/credits', 'store')->name('credits.store');
                Route::POST('/{event}/credits/copy', 'copy')->name('credits.copy');
                Route::DELETE('/{event}/credits/{credit}', 'destroy')->name('credits.destroy');
            });
        });

        // Messaging System
        Route::prefix('inbox')->name('inbox.')->group(function () {
            Route::GET('/', [ConversationsController::class, 'index'])->name('index')->middleware('can:viewAny,App\Models\Messaging\Conversation');
            Route::GET('/fetch/conversation/{conversation}', [ConversationsController::class, 'show'])->name('conversation.show')->middleware('can:view,conversation');
            Route::POST('/conversation/{conversation}', [ConversationsController::class, 'update'])->name('conversation.update')->middleware('can:update,conversation');
            Route::POST('/fetch/conversations', [ConversationsController::class, 'search'])->name('conversations.search')->middleware('can:viewAny,App\Models\Messaging\Conversation');
        });
    });
});

/*
|--------------------------------------------------------------------------
| Admin Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'admin'])->group(function () {
    Route::GET('/admin/dashboard', [DashboardController::class, 'index'])->name('admin.index');
});

/*
|--------------------------------------------------------------------------
| Fallback Route
|--------------------------------------------------------------------------
*/
// A real 404 everywhere. Production used to send unknown URLs home, which
// Google reports as soft 404s.
Route::fallback(fn () => abort(404));

/*
|--------------------------------------------------------------------------
| Additional Route Files
|--------------------------------------------------------------------------
*/
require __DIR__.'/auth.php';
require __DIR__.'/curated.php';
require __DIR__.'/oauth.php';
