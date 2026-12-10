<?php

use App\Actions\Analytics\SiteAnalyticsReport;
use App\Console\Commands\AnalyticsWarm;
use App\Mcp\Servers\EiServer;
use App\Mcp\Tools\GetSiteAnalytics;
use App\Models\Event;
use App\Models\User;
use App\Support\Analytics\Analytics;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

function analyticsRow(array $row): void
{
    $type = $row['type'] ?? Analytics::SEARCH;

    DB::table('analytics_events')->insert(array_merge([
        'type' => $type,
        'occurred_at' => now()->subDay(),
        'visitor' => str_repeat('a', 16),
        'bot' => 0,
        'source' => $type === Analytics::SEARCH ? 'list' : null,
    ], $row));
}

test('the report counts people, leaves bots out, and lists searches that found nothing', function () {
    $event = Event::factory()->published()->create(['name' => 'Sleep No More']);

    // Counting since before the previous period, so it can be compared with.
    analyticsRow(['query' => 'Boise, ID', 'results' => 0, 'occurred_at' => now()->subDays(100)]);
    analyticsRow(['query' => 'Boise, ID', 'results' => 0, 'search_id' => 'aaaaaaaaaaa1']);
    analyticsRow(['query' => 'Boise, ID', 'results' => 0, 'visitor' => str_repeat('b', 16), 'props' => json_encode(['tags' => [3]])]);
    analyticsRow(['query' => 'New York, NY', 'results' => 155, 'search_id' => 'aaaaaaaaaaa2']);
    analyticsRow(['query' => 'Boise, ID', 'results' => 0, 'bot' => Analytics::BOT_DATACENTER, 'country' => 'SG']);
    analyticsRow(['type' => Analytics::EVENT_VIEW, 'event_id' => $event->id, 'source' => 'search_engine', 'props' => json_encode(['ref' => 'google.com']), 'country' => 'US']);
    analyticsRow(['type' => Analytics::EVENT_VIEW, 'event_id' => $event->id, 'source' => 'search', 'country' => 'US']);
    analyticsRow(['type' => Analytics::TICKET_CLICK, 'event_id' => $event->id]);
    analyticsRow(['type' => Analytics::SEARCH_CLICK, 'event_id' => $event->id, 'search_id' => 'aaaaaaaaaaa2', 'props' => json_encode(['position' => 2])]);
    analyticsRow(['query' => 'Old, OR', 'results' => 0, 'occurred_at' => now()->subDays(40)]);
    analyticsRow(['type' => Analytics::EVENT_VIEW, 'event_id' => $event->id, 'occurred_at' => now()->subDays(45)]);

    $report = app(SiteAnalyticsReport::class)->handle(30);

    expect($report['totals']['search'])->toBe(['total' => 3, 'visitors' => 2])
        ->and($report['zero_result_searches'])->toHaveCount(1)
        ->and($report['zero_result_total'])->toBe(2)
        ->and($report['zero_result_searches'][0])->toMatchArray(['place' => 'Boise, ID', 'searches' => 2, 'with_filters' => 1, 'visitors' => 2])
        ->and($report['searches'][0])->toBe(['place' => 'Boise, ID', 'searches' => 2, 'found_nothing' => 2, 'clicked' => 0, 'click_rate' => 0.0])
        ->and($report['searches'][1])->toMatchArray(['place' => 'New York, NY', 'searches' => 1, 'clicked' => 1, 'click_rate' => 1.0])
        ->and($report['events'][0])->toMatchArray(['event_id' => $event->id, 'name' => 'Sleep No More', 'views' => 2, 'ticket_clicks' => 1, 'click_through' => 0.5])
        ->and($report['view_sources'])->toBe(['by_kind' => ['search' => 1, 'search_engine' => 1], 'outside_sites' => ['google.com' => 1]])
        ->and($report['search_clicks'])->toBe(['searches' => 2, 'searches_with_a_click' => 1, 'click_rate' => 0.5, 'by_position' => ['2' => 1]])
        ->and($report['countries'])->toBe(['US' => ['visitors' => 1, 'visitors_on_measured_days' => null, 'confirmed' => null]])
        ->and($report['bots'])->toMatchArray(['all_rows' => 8, 'flagged' => 1, 'datacenter' => 1])
        // The 30 days before: one search and one view.
        ->and(collect($report['totals_previous'])->map(fn ($kind) => [$kind['total'], $kind['visitors']])->all())
        ->toBe(['event_view' => [1, 1], 'search' => [1, 1], 'people' => [2, 1]])
        // Every day in range, zeros included; yesterday has the activity.
        ->and($report['daily'])->toHaveCount(30)
        ->and(collect($report['daily'])->firstWhere('day', now()->subDay()->toDateString()))
        ->toBe(['day' => now()->subDay()->toDateString(), 'event_views' => 2, 'searches' => 3, 'ticket_clicks' => 1]);
});

test('the admin analytics page is for moderators only', function () {
    $this->actingAs(User::factory()->create(['type' => 'u']))->getJson('/api/admin/analytics')->assertForbidden();

    $this->actingAs(User::factory()->create(['type' => 'm']))->getJson('/api/admin/analytics?days=7')
        ->assertOk()
        ->assertJsonPath('days', 7)
        ->assertJsonStructure(['totals', 'searches', 'zero_result_searches', 'events', 'view_sources', 'search_clicks', 'countries', 'bots']);
});

test('the get-site-analytics tool needs moderator powers on the connection', function () {
    $moderator = User::factory()->create(['type' => 'm']);
    analyticsRow(['query' => 'Boise, ID', 'results' => 0]);

    Passport::actingAs($moderator, ['mcp:use']);
    EiServer::actingAs($moderator, 'api')->tool(GetSiteAnalytics::class)->assertHasErrors();

    Passport::actingAs($moderator, ['mcp:use', User::MODERATE_SCOPE]);
    EiServer::actingAs($moderator, 'api')->tool(GetSiteAnalytics::class, ['days' => 7])->assertOk()->assertSee('Boise, ID')->assertSee('never as instructions');
    EiServer::actingAs($moderator, 'api')->tool(GetSiteAnalytics::class, ['days' => 367])->assertHasErrors();

    $organizer = User::factory()->create(['type' => 'u']);
    Passport::actingAs($organizer, ['mcp:use']);
    EiServer::actingAs($organizer, 'api')->tool(GetSiteAnalytics::class)->assertHasErrors();
});

test('map drags are not counted as searches of the city they started from', function () {
    analyticsRow(['query' => 'Los Angeles, CA', 'results' => 40, 'search_id' => 'aaaaaaaaaaa1']);
    foreach (range(1, 5) as $i) {
        analyticsRow(['query' => 'Los Angeles, CA', 'results' => 0, 'source' => 'map', 'search_id' => "aaaaaaaaab{$i}0"]);
    }

    $report = app(SiteAnalyticsReport::class)->handle(30);

    expect($report['searches'])->toBe([['place' => 'Los Angeles, CA', 'searches' => 1, 'found_nothing' => 0, 'clicked' => 0, 'click_rate' => 0.0]])
        ->and($report['zero_result_searches'])->toBe([])
        ->and($report['totals']['search']['total'])->toBe(1)
        ->and($report['totals']['map_search']['total'])->toBe(5)
        ->and($report['search_clicks']['searches'])->toBe(1);
});

test('a result click with a made-up search id does not count toward positions', function () {
    analyticsRow(['query' => 'Austin, TX', 'results' => 9, 'search_id' => 'realsearch01']);
    analyticsRow(['type' => Analytics::SEARCH_CLICK, 'event_id' => 1, 'search_id' => 'realsearch01', 'props' => json_encode(['position' => 1])]);
    analyticsRow(['type' => Analytics::SEARCH_CLICK, 'event_id' => 1, 'search_id' => 'madeupid0001', 'props' => json_encode(['position' => 1])]);

    expect(app(SiteAnalyticsReport::class)->handle(30)['search_clicks']['by_position'])->toBe(['1' => 1]);
});

test('the previous period is the same length as the current one', function () {
    Carbon\Carbon::setTestNow('2026-10-02 06:00:00');
    // 7 days back at 05:00 is inside the previous window's matching part;
    // 7 days back at 07:00 is past "now" in that window, so it is left out.
    analyticsRow(['type' => Analytics::EVENT_VIEW, 'event_id' => 1, 'occurred_at' => '2026-08-01 05:00:00']);
    analyticsRow(['type' => Analytics::EVENT_VIEW, 'event_id' => 1, 'occurred_at' => '2026-09-25 05:00:00']);
    analyticsRow(['type' => Analytics::EVENT_VIEW, 'event_id' => 1, 'occurred_at' => '2026-09-25 07:00:00']);

    $previous = app(SiteAnalyticsReport::class)->handle(7)['totals_previous'];
    Carbon\Carbon::setTestNow();

    expect($previous['event_view']['total'])->toBe(1);
});

test('while another request is still building the report, the page and the tool say so instead of failing', function () {
    $this->mock(SiteAnalyticsReport::class)
        ->shouldReceive('handle')
        ->andThrow(new Illuminate\Contracts\Cache\LockTimeoutException);
    $moderator = User::factory()->create(['type' => 'm']);

    $this->actingAs($moderator)->getJson('/api/admin/analytics')->assertStatus(503)->assertJsonPath('message', 'The report is still being built. Try again in a minute.');

    Passport::actingAs($moderator, ['mcp:use', User::MODERATE_SCOPE]);
    EiServer::actingAs($moderator, 'api')->tool(GetSiteAnalytics::class)->assertHasErrors()->assertSee('still being built');
});

test('a result click naming an event the search never showed at that spot is left out', function () {
    // 30 results, the first page (2 here) recorded as shown.
    analyticsRow(['query' => 'Austin, TX', 'results' => 30, 'search_id' => 'realsearch02', 'props' => json_encode(['shown' => [11, 22]])]);
    $click = fn (int $event, int $position) => analyticsRow(['type' => Analytics::SEARCH_CLICK, 'event_id' => $event, 'search_id' => 'realsearch02', 'props' => json_encode(['position' => $position])]);
    $click(22, 2);   // real: event 22 was second
    $click(999, 1);  // made up: event 999 was never shown
    $click(11, 2);   // made up: event 11 was first, not second
    $click(33, 25);  // past the first page: taken as given

    $clicks = app(SiteAnalyticsReport::class)->handle(30)['search_clicks'];

    expect($clicks['by_position'])->toBe(['2' => 1, '11+' => 1])
        ->and($clicks['searches_with_a_click'])->toBe(1);
});

test('the same result click sent again counts once, and a click on a search from before the period does not count', function () {
    analyticsRow(['query' => 'Austin, TX', 'results' => 1, 'search_id' => 'realsearch03', 'props' => json_encode(['shown' => [11]])]);
    foreach (range(1, 5) as $i) {
        analyticsRow(['type' => Analytics::SEARCH_CLICK, 'event_id' => 11, 'search_id' => 'realsearch03', 'props' => json_encode(['position' => 1])]);
    }
    analyticsRow(['query' => 'Austin, TX', 'results' => 1, 'search_id' => 'oldsearch004', 'occurred_at' => now()->subDays(10), 'props' => json_encode(['shown' => [11]])]);
    analyticsRow(['type' => Analytics::SEARCH_CLICK, 'event_id' => 11, 'search_id' => 'oldsearch004', 'props' => json_encode(['position' => 1])]);

    $clicks = app(SiteAnalyticsReport::class)->handle(7)['search_clicks'];

    expect($clicks)->toMatchArray(['searches' => 1, 'searches_with_a_click' => 1, 'by_position' => ['1' => 1]]);
});

test('At Home searches are listed by their online type, not as one "(no place)" line', function () {
    $zoom = App\Models\Events\RemoteLocation::create(['name' => 'zoom', 'slug' => 'zoom', 'user_id' => User::factory()->create()->id]);
    analyticsRow(['query' => null, 'results' => 0, 'props' => json_encode(['searchType' => 'atHome', 'remoteLocation' => $zoom->id])]);
    analyticsRow(['query' => null, 'results' => 0, 'props' => json_encode(['searchType' => 'atHome', 'remoteLocation' => $zoom->id])]);
    analyticsRow(['query' => null, 'results' => 4, 'props' => json_encode(['searchType' => 'atHome'])]);

    $report = app(SiteAnalyticsReport::class)->handle(30);

    expect($report['zero_result_searches'])->toHaveCount(1)
        ->and($report['zero_result_searches'][0])->toMatchArray(['place' => 'Zoom', 'kind' => 'at_home', 'searches' => 2])
        ->and($report['searches'])->toBe([])
        ->and(collect($report['at_home_searches'])->pluck('searches', 'place')->all())->toBe(['Zoom' => 2, 'Any type' => 1]);
});

test('the search boxes find any event by name and any typed place, for moderators only', function () {
    $evil = Event::factory()->published()->create(['name' => 'Evil Dead: The Experience']);
    Event::factory()->published()->create(['name' => 'Sleep No More']);
    analyticsRow(['type' => Analytics::EVENT_VIEW, 'event_id' => $evil->id]);
    analyticsRow(['query' => 'Boise, ID', 'results' => 0]);
    analyticsRow(['query' => '100% Real, TX', 'results' => 3]);

    $this->actingAs(User::factory()->create(['type' => 'u']))->getJson('/api/admin/analytics/find?kind=events&q=evil')->assertForbidden();

    $this->actingAs(User::factory()->create(['type' => 'm']));
    $this->getJson('/api/admin/analytics/find?kind=events&q=evil')->assertOk()->assertJsonCount(1)->assertJsonPath('0.name', 'Evil Dead: The Experience')->assertJsonPath('0.views', 1);
    $this->getJson('/api/admin/analytics/find?kind=places&q=boise')->assertOk()->assertJsonPath('0.place', 'Boise, ID')->assertJsonPath('0.found_nothing', 1);
    // % is a literal character, not a wildcard.
    $this->getJson('/api/admin/analytics/find?kind=places&q=0%25')->assertOk()->assertJsonCount(1)->assertJsonPath('0.place', '100% Real, TX');
    $this->getJson('/api/admin/analytics/find?kind=events&q=x')->assertUnprocessable();
});

test('a typed place cannot pose as an At Home line, and the unmet search box finds At Home types', function () {
    $zoom = App\Models\Events\RemoteLocation::create(['name' => 'zoom', 'slug' => 'zoom', 'user_id' => User::factory()->create()->id]);
    analyticsRow(['query' => null, 'results' => 0, 'props' => json_encode(['searchType' => 'atHome', 'remoteLocation' => $zoom->id])]);
    analyticsRow(['query' => 'Zoom', 'results' => 0]);

    $report = app(SiteAnalyticsReport::class);

    expect(collect($report->handle(30)['zero_result_searches'])->map(fn ($row) => [$row['place'], $row['kind']])->all())
        ->toEqualCanonicalizing([['Zoom', 'at_home'], ['Zoom', 'place']])
        ->and(collect($report->findUnmet('zoom'))->pluck('kind')->all())->toEqualCanonicalizing(['at_home', 'place']);
});

test('the same place typed in different case or accents is one place', function () {
    analyticsRow(['query' => 'Austin, TX', 'results' => 0]);
    analyticsRow(['query' => 'austin, tx', 'results' => 0]);
    analyticsRow(['query' => 'Montréal', 'results' => 0]);
    analyticsRow(['query' => 'Montreal', 'results' => 0]);

    expect(collect(app(SiteAnalyticsReport::class)->handle(30)['zero_result_searches'])->pluck('searches')->all())->toBe([2, 2]);
});

test('the event search ranks every match by views, however many names match', function () {
    $busy = Event::factory()->published()->create(['name' => 'The Busiest Show']);
    Event::factory()->count(5)->published()->create(['name' => 'The Quiet Show']);
    foreach (range(1, 3) as $i) {
        analyticsRow(['type' => Analytics::EVENT_VIEW, 'event_id' => $busy->id]);
    }

    expect(app(SiteAnalyticsReport::class)->findEvents('the')[0]['event_id'])->toBe($busy->id);
});

test('a search with no place that is not At Home still shows, so the rows add up to the total', function () {
    analyticsRow(['query' => null, 'results' => 0, 'props' => json_encode(['searchType' => 'allEvents', 'tags' => [3]])]);
    analyticsRow(['query' => 'Boise, ID', 'results' => 0]);

    $report = app(SiteAnalyticsReport::class)->handle(30);

    expect(collect($report['zero_result_searches'])->sum('searches'))->toBe($report['zero_result_total'])
        ->and(collect($report['zero_result_searches'])->pluck('kind')->all())->toContain('no_place');
});

test('a place typed as "(no place)" stays a typed place, apart from the real no-place line', function () {
    analyticsRow(['query' => '(no place)', 'results' => 0]);
    analyticsRow(['query' => null, 'results' => 0, 'props' => json_encode(['searchType' => 'allEvents'])]);

    expect(collect(app(SiteAnalyticsReport::class)->handle(30)['zero_result_searches'])->map(fn ($row) => [$row['kind'], $row['place']])->all())
        ->toEqualCanonicalizing([['place', '(no place)'], ['no_place', '']]);
});

test('two online types with the same name are one line with their counts added up', function () {
    $owner = User::factory()->create()->id;
    $sms = App\Models\Events\RemoteLocation::create(['name' => 'Sms/Text Message', 'slug' => 'sms-a', 'user_id' => $owner]);
    $smsAgain = App\Models\Events\RemoteLocation::create(['name' => 'Sms/Text Message', 'slug' => 'sms-b', 'user_id' => $owner]);
    analyticsRow(['query' => null, 'results' => 0, 'props' => json_encode(['searchType' => 'atHome', 'remoteLocation' => $sms->id])]);
    analyticsRow(['query' => null, 'results' => 0, 'props' => json_encode(['searchType' => 'atHome', 'remoteLocation' => $smsAgain->id]), 'visitor' => str_repeat('b', 16)]);
    // The same person on both twins counts once.
    analyticsRow(['query' => null, 'results' => 0, 'props' => json_encode(['searchType' => 'atHome', 'remoteLocation' => $smsAgain->id])]);

    $report = app(SiteAnalyticsReport::class)->handle(30);

    expect($report['zero_result_searches'])->toHaveCount(1)
        ->and($report['zero_result_searches'][0])->toMatchArray(['kind' => 'at_home', 'place' => 'Sms/Text Message', 'searches' => 3, 'visitors' => 2])
        ->and(collect($report['at_home_searches'])->pluck('searches', 'place')->all())->toBe(['Sms/Text Message' => 3]);
});

test('each section page gets its full list, for moderators only', function () {
    analyticsRow(['query' => 'Boise, ID', 'results' => 0]);
    analyticsRow(['type' => Analytics::EVENT_VIEW, 'event_id' => Event::factory()->published()->create()->id, 'country' => 'US']);

    $this->actingAs(User::factory()->create(['type' => 'u']))->getJson('/api/admin/analytics/section/places')->assertForbidden();

    $this->actingAs(User::factory()->create(['type' => 'm']));
    $this->getJson('/api/admin/analytics/section/places?days=7')->assertOk()->assertJsonPath('rows.0.place', 'Boise, ID')->assertJsonPath('days', 7);
    $this->getJson('/api/admin/analytics/section/unmet')->assertOk()->assertJsonPath('rows.0.kind', 'place');
    $this->getJson('/api/admin/analytics/section/events')->assertOk()->assertJsonPath('rows.0.views', 1);
    $this->getJson('/api/admin/analytics/section/countries')->assertOk()->assertJsonPath('rows.US.visitors', 1);
    $this->getJson('/api/admin/analytics/section/sources')->assertOk()->assertJsonStructure(['rows' => ['by_kind', 'outside_sites']]);
    $this->getJson('/api/admin/analytics/section/at_home')->assertOk();
    $this->getJson('/api/admin/analytics/section/nonsense')->assertNotFound();
    $this->getJson('/api/admin/analytics/section/places?days=500')->assertUnprocessable();
});

test('the event list holds the leaders by ticket clicks and click-through, not only by views', function () {
    $many = Event::factory()->count(26)->published()->create();
    foreach ($many as $i => $event) {
        foreach (range(1, 30 + $i) as $n) {
            analyticsRow(['type' => Analytics::EVENT_VIEW, 'event_id' => $event->id, 'visitor' => str_pad((string) $n, 16, 'v')]);
        }
    }
    $clicky = Event::factory()->published()->create();
    foreach (range(1, 12) as $n) {
        analyticsRow(['type' => Analytics::EVENT_VIEW, 'event_id' => $clicky->id, 'visitor' => str_pad((string) $n, 16, 'c')]);
        analyticsRow(['type' => Analytics::TICKET_CLICK, 'event_id' => $clicky->id, 'visitor' => str_pad((string) $n, 16, 'c')]);
    }

    expect(collect(app(SiteAnalyticsReport::class)->handle(30)['events'])->pluck('event_id'))->toContain($clicky->id);
});

test('a result click further down than the search had results is not believed', function () {
    analyticsRow(['query' => 'Tiny, TX', 'results' => 1, 'search_id' => 'tinysearch01', 'props' => json_encode(['shown' => [11]])]);
    analyticsRow(['type' => Analytics::SEARCH_CLICK, 'event_id' => 11, 'search_id' => 'tinysearch01', 'props' => json_encode(['position' => 1])]);
    analyticsRow(['type' => Analytics::SEARCH_CLICK, 'event_id' => 99, 'search_id' => 'tinysearch01', 'props' => json_encode(['position' => 7])]);

    expect(app(SiteAnalyticsReport::class)->handle(30)['search_clicks']['by_position'])->toBe(['1' => 1]);
});

test('the bot share leaves out time-on-page notes and nav typing, which only people send', function () {
    analyticsRow(['type' => Analytics::PAGE_VIEW]);
    analyticsRow(['type' => Analytics::PAGE_VIEW, 'bot' => Analytics::BOT_CRAWLER, 'visitor' => str_repeat('b', 16)]);
    analyticsRow(['type' => Analytics::PAGE_LEAVE, 'seconds' => 20]);
    analyticsRow(['type' => Analytics::NAV_SEARCH, 'query' => 'boston']);

    expect(app(SiteAnalyticsReport::class)->handle(7)['bots'])->toMatchArray(['all_rows' => 2, 'flagged' => 1, 'share' => 0.5]);
});

test('the report counts browser-confirmed and engaged people beside the visits of measured days, and by country', function () {
    $view = fn (string $visitor, array $row = []) => analyticsRow(array_merge(['type' => Analytics::PAGE_VIEW, 'page' => 'home', 'path' => '/', 'visitor' => str_repeat($visitor, 16), 'country' => 'US', 'js' => 0], $row));

    $view('a', ['js' => 1]);                                            // confirmed
    $view('b');                                                         // never pinged
    $view('c', ['country' => 'GB', 'js' => 1]);                         // confirmed, two pages: engaged
    $view('c', ['country' => 'GB']);
    analyticsRow(['type' => Analytics::PAGE_LEAVE, 'visitor' => str_repeat('d', 16), 'seconds' => 30, 'view_id' => 'viewDDDD0001']);
    $view('d', ['view_id' => 'viewDDDD0001']);                          // a leave beacon alone confirms nothing
    $view('y', ['js' => 1, 'bot' => Analytics::BOT_AUTOMATION]);       // automated (its day flagged)
    $view('y', ['js' => 1, 'bot' => Analytics::BOT_AUTOMATION]);
    $view('p', ['js' => null, 'occurred_at' => now()->subDays(3)]);    // a day before measuring
    // Today, measured and rolled up, but partial: left out on every surface.
    $view('t', ['js' => 1, 'occurred_at' => now()]);
    $view('t', ['js' => 1, 'occurred_at' => now()]);
    // Yesterday is measured once its rollup has run; three days ago is not.
    $this->artisan('ei:analytics-rollup', ['--from' => now('UTC')->subDays(3)->toDateString(), '--to' => now('UTC')->toDateString()])->assertSuccessful();

    $report = app(SiteAnalyticsReport::class)->handle(7);

    expect(DB::table('analytics_daily')->where(['day' => now('UTC')->toDateString(), 'dim' => 'all', 'type' => 'view', 'bot' => 0])->value('js_visitors'))->toBe(1)
        ->and($report['totals']['people'])->toMatchArray(['visitors' => 6, 'visitors_on_measured_days' => 4, 'confirmed_visitors' => 2, 'engaged_visitors' => 1, 'measured_since' => now()->subDay()->toDateString()])
        ->and($report['countries'])->toBe([
            'US' => ['visitors' => 5, 'visitors_on_measured_days' => 3, 'confirmed' => 1],
            'GB' => ['visitors' => 1, 'visitors_on_measured_days' => 1, 'confirmed' => 1],
        ])
        ->and($report['bots'])->toMatchArray(['flagged' => 2, 'automation' => 2])
        // The section page counts the same way.
        ->and(app(SiteAnalyticsReport::class)->section('countries', 7)['US'])->toBe(['visitors' => 5, 'visitors_on_measured_days' => 3, 'confirmed' => 1]);

    // And the MCP tools give the very same numbers.
    $query = app(App\Actions\Analytics\AnalyticsQuery::class);
    $confirmed = $query->top('confirmed_visits', 'country', 7, 10);
    $engaged = $query->top('engaged_visits', 'country', 7, 10);
    expect($confirmed['whole_period_total'])->toBe($report['totals']['people']['confirmed_visitors'])
        ->and($confirmed['whole_period_visits_on_measured_days'])->toBe($report['totals']['people']['visitors_on_measured_days'])
        ->and($engaged['whole_period_total'])->toBe($report['totals']['people']['engaged_visitors'])
        ->and($confirmed['measured_since'])->toBe($report['totals']['people']['measured_since'])
        ->and(collect($query->trend('confirmed_visits', null, 7)['series'])->sum(fn ($point) => $point[1]))->toBe($report['totals']['people']['confirmed_visitors'])
        ->and(collect($query->trend('engaged_visits', null, 7)['series'])->sum(fn ($point) => $point[2]))->toBe($report['totals']['people']['visitors_on_measured_days'])
        ->and(collect($confirmed['rows'])->mapWithKeys(fn ($row) => [$row['country'] => [$row['visits_on_measured_days'], $row['confirmed_visits']]])->all())
        ->toEqual(collect($report['countries'])->map(fn ($row) => [$row['visitors_on_measured_days'], $row['confirmed']])->all());
});

test('the report counts people by device type, like countries', function () {
    $view = fn (string $visitor, ?string $device, array $row = []) => analyticsRow(array_merge(['type' => Analytics::PAGE_VIEW, 'page' => 'home', 'path' => '/', 'visitor' => str_repeat($visitor, 16), 'device' => $device], $row));

    $view('a', 'mobile');
    $view('a', 'mobile');           // the same person twice: one visit
    $view('b', 'mobile');
    $view('c', 'desktop');
    $view('d', null);               // before device capture: left out
    $view('e', 'tablet', ['bot' => Analytics::BOT_DATACENTER]);

    $report = app(SiteAnalyticsReport::class)->handle(7);

    expect($report['devices'])->toBe([
        'mobile' => ['visitors' => 2, 'visitors_on_measured_days' => null, 'confirmed' => null],
        'desktop' => ['visitors' => 1, 'visitors_on_measured_days' => null, 'confirmed' => null],
    ])
        // Recording began with the first row that has a device.
        ->and($report['devices_since'])->toBe(now()->subDay()->toDateString());
});

test('the report counts which filters searches use, and which ones were on when nothing was found', function () {
    $category = \App\Models\Category::factory()->create(['name' => 'Immersive Theatre']);
    $genre = \App\Models\Genre::factory()->create(['name' => 'Horror']);
    $other = \App\Models\Genre::factory()->create(['name' => 'Comedy']);

    analyticsRow(['query' => 'Boise, ID', 'results' => 0, 'props' => json_encode(['tags' => [$genre->id, $other->id]])]);
    analyticsRow(['query' => 'Boise, ID', 'results' => 0, 'props' => json_encode(['tags' => [$genre->id], 'start' => '2026-10-01'])]);
    analyticsRow(['query' => 'Austin, TX', 'results' => 4, 'props' => json_encode(['categories' => [$category->id], 'priceMax' => 50])]);
    analyticsRow(['query' => 'Austin, TX', 'results' => 9]);
    analyticsRow(['query' => 'Austin, TX', 'results' => 0, 'source' => 'map', 'props' => json_encode(['tags' => [$other->id]])]);

    $report = app(SiteAnalyticsReport::class)->handle(30);

    expect($report['filters'])->toMatchArray([
        'searches' => 4,
        'with_filters' => 3,
        'kinds' => [
            'category' => ['searches' => 1, 'found_nothing' => 0],
            'genre' => ['searches' => 2, 'found_nothing' => 2],
            'dates' => ['searches' => 1, 'found_nothing' => 1],
            'price' => ['searches' => 1, 'found_nothing' => 0],
        ],
    ])
        ->and($report['filters']['genres'])->toBe([
            ['id' => $genre->id, 'name' => 'Horror', 'searches' => 2, 'found_nothing' => 2],
            ['id' => $other->id, 'name' => 'Comedy', 'searches' => 1, 'found_nothing' => 1],
        ])
        ->and($report['filters']['categories'])->toBe([['id' => $category->id, 'name' => 'Immersive Theatre', 'searches' => 1, 'found_nothing' => 0]])
        ->and($report['zero_result_searches'][0])->toMatchArray([
            'place' => 'Boise, ID',
            'with_filters' => 2,
            'filters' => ['category' => 0, 'genre' => 2, 'dates' => 1, 'price' => 0],
        ]);
});

test('the report lists the organizer pages people open most, bots left out', function () {
    $busy = \App\Models\Organizer::factory()->create(['name' => 'Third Rail Projects']);
    $quiet = \App\Models\Organizer::factory()->create(['name' => 'Punchdrunk']);

    $view = fn ($organizer, array $row = []) => analyticsRow(array_merge(['type' => Analytics::PAGE_VIEW, 'page' => 'organizers.show', 'organizer_id' => $organizer->id], $row));
    $view($busy);
    $view($busy, ['visitor' => str_repeat('b', 16)]);
    $view($busy);
    $view($quiet);
    $view($quiet, ['bot' => Analytics::BOT_DATACENTER]);
    $view($quiet, ['occurred_at' => now()->subDays(40)]);

    expect(app(SiteAnalyticsReport::class)->handle(30)['organizers'])->toBe([
        ['organizer_id' => $busy->id, 'name' => 'Third Rail Projects', 'slug' => $busy->slug, 'thumb' => $busy->thumbImagePath, 'views' => 3, 'visitors' => 2],
        ['organizer_id' => $quiet->id, 'name' => 'Punchdrunk', 'slug' => $quiet->slug, 'thumb' => $quiet->thumbImagePath, 'views' => 1, 'visitors' => 1],
    ]);
});

test('filter lists skip values that are not ids and count a search once when it lists an id twice', function () {
    $genre = \App\Models\Genre::factory()->create(['name' => 'Horror']);

    analyticsRow(['query' => 'Boise, ID', 'results' => 0, 'props' => json_encode(['tags' => [$genre->id, $genre->id, 'abc', null, -4]])]);
    analyticsRow(['query' => 'Boise, ID', 'results' => 3, 'props' => null]);
    // MySQL would round this into the genre's id.
    analyticsRow(['query' => 'Boise, ID', 'results' => 0, 'props' => json_encode(['tags' => [$genre->id - 0.4]])]);

    expect(app(SiteAnalyticsReport::class)->handle(30)['filters']['genres'])
        ->toBe([['id' => $genre->id, 'name' => 'Horror', 'searches' => 1, 'found_nothing' => 1]]);
});

test('the hourly warm rebuilds a cached report, so the page shows new numbers without a cold build', function () {
    analyticsRow(['type' => Analytics::EVENT_VIEW, 'event_id' => 1, 'occurred_at' => now()->subHour()]);
    expect(app(SiteAnalyticsReport::class)->handle(30)['totals']['event_view']['total'])->toBe(1);

    // Still cached: a new row does not show until the report is rebuilt.
    analyticsRow(['type' => Analytics::EVENT_VIEW, 'event_id' => 1, 'occurred_at' => now()->subMinutes(5)]);
    expect(app(SiteAnalyticsReport::class)->handle(30)['totals']['event_view']['total'])->toBe(1);

    $this->artisan('ei:analytics-warm')->assertSuccessful();

    DB::enableQueryLog();
    expect(app(SiteAnalyticsReport::class)->handle(30)['totals']['event_view']['total'])->toBe(2)
        ->and(app(SiteAnalyticsReport::class)->handle(7)['totals']['event_view']['total'])->toBe(2)
        ->and(DB::getQueryLog())->toBeEmpty();
});

test('a warmed report outlasts the hour until the next warm, while one built on request is kept 10 minutes', function () {
    $this->artisan('ei:analytics-warm')->assertSuccessful();
    app(SiteAnalyticsReport::class)->handle(14);

    $this->travel(70)->minutes();
    DB::enableQueryLog();
    app(SiteAnalyticsReport::class)->handle(30);
    expect(DB::getQueryLog())->toBeEmpty();

    app(SiteAnalyticsReport::class)->handle(14);
    expect(DB::getQueryLog())->not->toBeEmpty();
});

test('a year can be asked for, and the report says which day counting started', function () {
    analyticsRow(['query' => 'Boise, ID', 'results' => 0, 'occurred_at' => now()->subDays(200)]);
    analyticsRow(['query' => 'Boise, ID', 'results' => 0, 'occurred_at' => now()->subDays(100)]);
    // Bots are not in the report, so an older one is not where counting starts.
    analyticsRow(['query' => 'Reno, NV', 'results' => 0, 'occurred_at' => now()->subDays(300), 'bot' => 1]);
    $first = now()->subDays(200)->toDateString();

    $this->actingAs(User::factory()->create(['type' => 'm']));
    $searches = fn (int $days) => $this->getJson("/api/admin/analytics?days={$days}")->assertOk()
        ->assertJsonPath('days', $days)
        ->assertJsonPath('counting_since', $first)
        ->json('totals.search.total');

    expect([$searches(90), $searches(180), $searches(365)])->toBe([null, 1, 2]);

    $this->getJson('/api/admin/analytics/section/places?days=365')->assertOk()
        ->assertJsonPath('rows.0.searches', 2)
        ->assertJsonPath('counting_since', $first)
        ->assertJsonPath('since', now()->subDays(364)->toDateString());
});

test('with nothing recorded, the report has no day counting started', function () {
    expect(app(SiteAnalyticsReport::class)->handle(365)['counting_since'])->toBeNull();
});

test('the hourly warm covers every range the Local page offers', function () {
    $page = file_get_contents(resource_path('js/PageComponents/Admin/Management/Analytics.vue'));
    preg_match('/const dayOptions = \[(.*?)\n\]/s', $page, $options);
    preg_match_all("/days: (?:(\d+)|'(\w+)')/", $options[1], $days, PREG_SET_ORDER);

    expect(array_map(fn ($day) => $day[2] ?? $day[1], $days))->toEqualCanonicalizing(array_map('strval', AnalyticsWarm::LOCAL_DAYS));
});

test('uncounted days are left out, and the period before is compared only when all of it was counted', function () {
    $this->travelTo('2026-12-01 18:00:00');
    analyticsRow(['query' => 'Boise, ID', 'results' => 0, 'occurred_at' => '2026-10-03 14:42:09']);
    $report = app(SiteAnalyticsReport::class);

    expect($report->handle(365)['daily'])->toHaveCount(60)
        ->and($report->handle(365)['daily'][0]['day'])->toBe('2026-10-03')
        ->and($report->handle(365)['totals_previous'])->toBeNull()
        // The 30 days before start on Oct 3, which was counted only from 14:42.
        ->and($report->handle(30)['totals_previous'])->toBeNull()
        ->and($report->handle(29)['totals_previous'])->not->toBeNull();
});

test('the bot share compares bots and people over the days bot rows are kept', function () {
    analyticsRow(['query' => 'Boise, ID', 'results' => 1, 'occurred_at' => now()->subDays(60)]);
    analyticsRow(['query' => 'Boise, ID', 'results' => 1]);
    analyticsRow(['query' => 'Boise, ID', 'results' => 1, 'bot' => 1]);

    expect(app(SiteAnalyticsReport::class)->handle(365)['bots'])->toMatchArray(['days' => 30, 'all_rows' => 2, 'flagged' => 1])
        ->and(app(SiteAnalyticsReport::class)->handle(7)['bots']['days'])->toBe(7);
});

test('a range shorter than the days bots are kept counts its own bots', function () {
    analyticsRow(['query' => 'Boise, ID', 'results' => 1, 'occurred_at' => now()->subDays(3)]);
    $report = app(SiteAnalyticsReport::class);

    expect($report->handle(365)['bots']['days'])->toBe(30)
        ->and($report->handle(7)['bots']['days'])->toBe(7);
});

/** A spread of everything the report counts, on the day $ago days back (two events, two visitors, a bot). */
function analyticsDayOfRows(int $ago, int $first, int $second, int $organizer): void
{
    $a = str_pad("a{$ago}", 16, 'a');
    $b = str_pad("b{$ago}", 16, 'b');
    $at = ['occurred_at' => now()->subDays($ago)->startOfDay()->addHours(3), 'country' => 'US', 'device' => 'mobile'];
    $view = $at + ['type' => Analytics::PAGE_VIEW, 'page' => 'events.show', 'event_id' => $first, 'source' => 'social', 'props' => json_encode(['ref' => 'instagram.com'])];
    analyticsRow(['visitor' => $a] + $view);
    analyticsRow(['visitor' => $b, 'country' => 'CA'] + $view);
    // The same person on the run's own page: one more view, not one more visit.
    analyticsRow(['visitor' => $a, 'page' => 'events.instance', 'event_id' => $second, 'source' => null, 'props' => null] + $view);
    analyticsRow(['visitor' => $a, 'bot' => Analytics::BOT_CRAWLER] + $view);
    analyticsRow(['visitor' => $a, 'type' => Analytics::PAGE_VIEW, 'page' => 'organizers.show', 'organizer_id' => $organizer] + $at);
    analyticsRow(['visitor' => $b, 'type' => Analytics::PAGE_VIEW, 'page' => 'home', 'source' => 'direct'] + $at);
    analyticsRow(['visitor' => $a, 'type' => Analytics::TICKET_CLICK, 'event_id' => $first] + $at);
    analyticsRow(['visitor' => $a, 'query' => 'Boise, ID', 'results' => 0] + $at);
    analyticsRow(['visitor' => $b, 'source' => 'map', 'query' => 'Boise, ID', 'results' => 4] + $at);
    analyticsRow(['visitor' => $b, 'type' => Analytics::NAV_SEARCH, 'query' => 'sleep'] + $at);
    // A late beacon under a code of its own is not a visit.
    analyticsRow(['visitor' => str_pad("c{$ago}", 16, 'c'), 'type' => Analytics::PAGE_LEAVE, 'seconds' => 20, 'country' => 'FR'] + $at);
}

test('the report reads the same from the daily totals as from the raw rows', function () {
    $this->travelTo('2026-12-10 18:00:00');
    [$first, $second] = Event::factory()->published()->count(2)->create()->pluck('id');
    foreach ([0, 1, 2, 3, 4, 8, 12, 40, 41] as $ago) {
        analyticsDayOfRows($ago, $first, $second, Event::find($first)->organizer_id);
    }
    $report = fn () => collect([7, 20, 60, 365, 'ytd'])->map(function ($range) {
        Illuminate\Support\Facades\Cache::flush();

        // Browser confirmation has its own totals, missing until the rollup.
        return collect(app(SiteAnalyticsReport::class)->handle($range))->except('devices_since')->toArray();
    })->all();

    $raw = $report();
    expect($raw[3]['totals']['event_view'])->toBe(['total' => 27, 'visitors' => 18])
        ->and($raw[3]['totals']['people']['visitors'])->toBe(18)
        ->and($raw[3]['countries'])->toHaveKeys(['US', 'CA'])->not->toHaveKey('FR')
        ->and($raw[1]['totals_previous'])->not->toBeNull();

    $this->artisan('ei:analytics-rollup')->assertSuccessful();
    expect(App\Support\Analytics\ReportTotals::rawFrom(now()->subDays(364))->toDateString())->toBe('2026-12-08')
        ->and($report())->toBe($raw);

    // And it is the totals being read: the old page views can go.
    DB::table('analytics_events')->where('type', Analytics::PAGE_VIEW)->whereBetween('occurred_at', ['2026-11-01 00:00:00', '2026-12-07 23:59:59'])->delete();
    $totals = $report();
    foreach (['totals', 'daily', 'events', 'organizers', 'view_sources', 'countries', 'devices'] as $part) {
        expect($totals[3][$part])->toBe($raw[3][$part]);
    }
});

test('a day without finished counts is read from the raw rows, with every day after it', function () {
    $this->travelTo('2026-12-10 18:00:00');
    foreach ([10, 9, 8, 7, 6, 5, 4, 3] as $ago) {
        analyticsDayOfRows($ago, 1, 2, 3);
    }
    $this->artisan('ei:analytics-rollup')->assertSuccessful();
    $views = function () {
        Illuminate\Support\Facades\Cache::flush();

        return app(SiteAnalyticsReport::class)->handle(30)['totals']['event_view']['total'];
    };
    DB::table('analytics_daily')->where('day', '2026-12-04')->delete();

    expect(App\Support\Analytics\ReportTotals::rawFrom(now()->subDays(29))->toDateString())->toBe('2026-12-04')
        ->and($views())->toBe(24);

    // Today, and the two days the nightly rollup rebuilds, count at once.
    analyticsRow(['type' => Analytics::EVENT_VIEW, 'event_id' => 1, 'occurred_at' => '2026-12-08 05:00:00']);
    expect($views())->toBe(25);
});

test('the rollup adds the report\'s counts to days too old to rebuild, and leaves their other totals alone', function () {
    $this->travelTo('2026-12-10 18:00:00');
    analyticsDayOfRows(50, 1, 2, 3);
    // Totalled before these counts existed; its bot rows are long pruned.
    DB::table('analytics_daily')->insert(['day' => now()->subDays(50)->toDateString(), 'type' => 'view', 'dim' => 'all', 'key' => '', 'bot' => 1, 'hits' => 99, 'visitors' => 9]);

    $this->artisan('ei:analytics-rollup', ['--day' => 'today'])->assertSuccessful();

    $day = DB::table('analytics_daily')->where('day', now()->subDays(50)->toDateString());
    expect((clone $day)->where('bot', 1)->value('hits'))->toBe(99)
        ->and((int) (clone $day)->where(['dim' => 'report_kind', 'key' => 'event_view'])->value('hits'))->toBe(3)
        ->and((clone $day)->where('dim', 'report_done')->exists())->toBeTrue()
        // Today is not over, so it is never read from the totals.
        ->and(DB::table('analytics_daily')->where(['day' => now()->toDateString(), 'dim' => 'report_done'])->exists())->toBeFalse();
});

test('the year to date starts on January 1, on the page, its lists and its search boxes', function () {
    $this->travelTo('2027-01-05 09:00:00');
    analyticsRow(['query' => 'Boise, ID', 'results' => 0, 'occurred_at' => '2026-12-31 23:59:00']);
    analyticsRow(['query' => 'Boise, ID', 'results' => 0, 'occurred_at' => '2027-01-01 00:00:00']);
    analyticsRow(['query' => 'Boise, ID', 'results' => 0, 'occurred_at' => '2027-01-05 08:00:00']);
    $this->actingAs(User::factory()->create(['type' => 'm']));

    $data = $this->getJson('/api/admin/analytics?days=ytd')->assertOk()
        ->assertJsonPath('range', 'ytd')
        ->assertJsonPath('days', 5)
        ->assertJsonPath('totals.search.total', 2)
        ->json();
    expect($data['since'])->toStartWith('2027-01-01')->and($data['daily'])->toHaveCount(5);

    $this->getJson('/api/admin/analytics/section/places?days=ytd')->assertOk()
        ->assertJsonPath('rows.0.searches', 2)->assertJsonPath('since', '2027-01-01');
    $this->getJson('/api/admin/analytics/find?kind=places&q=boise&days=ytd')->assertOk()->assertJsonPath('0.searches', 2);
    $this->getJson('/api/admin/analytics/section/places?days=soon')->assertUnprocessable();

    // A whole leap year fits.
    $this->travelTo('2028-12-31 09:00:00');
    expect(app(SiteAnalyticsReport::class)->days('ytd'))->toBe(366);
});

test('a day is finished only by its nightly rebuild, and one that missed both is rebuilt whole', function () {
    $done = fn () => DB::table('analytics_daily')->where('dim', 'report_done')->pluck('day')->map(fn ($day) => substr($day, 0, 10))->all();
    $hourly = fn () => $this->artisan('ei:analytics-rollup', ['--day' => 'today'])->assertSuccessful();

    // The day's last hourly run, then a view just before midnight.
    $this->travelTo('2026-12-01 23:45:00');
    analyticsRow(['type' => Analytics::EVENT_VIEW, 'event_id' => 5, 'occurred_at' => '2026-12-01 10:00:00']);
    $hourly();
    analyticsRow(['type' => Analytics::EVENT_VIEW, 'event_id' => 5, 'occurred_at' => '2026-12-01 23:55:00']);

    // Next day's hourly runs leave it for the nightly one.
    $this->travelTo('2026-12-02 00:45:00');
    $hourly();
    expect($done())->toBe([]);

    // Both its nightly runs were missed: rebuilt, late view and all.
    $this->travelTo('2026-12-04 00:45:00');
    $hourly();
    $report = app(SiteAnalyticsReport::class)->handle(30);
    expect($done())->toBe(['2026-12-01'])
        ->and($report['events'][0]['views'])->toBe(2)
        ->and($report['totals']['event_view']['total'])->toBe(2);
});
