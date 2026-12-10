<?php

namespace App\Actions\Analytics;

use App\Console\Commands\AnalyticsRollup;
use App\Models\Category;
use App\Models\Event;
use App\Models\Events\RemoteLocation;
use App\Models\Genre;
use App\Models\Organizer;
use App\Support\Analytics\Analytics;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The first-party analytics summary behind the admin Analytics page and the
 * get-site-analytics MCP tool: one shape, so both always agree. Humans only
 * (bot = 0) except the `bots` section, which says how much was filtered.
 *
 * "Searches" are the ones a person typed or picked (source = list). A map
 * pan is also recorded as a search (source = map) but keeps the city it
 * started from, so counting it would turn one Los Angeles search and twenty
 * drags out to sea into 21 Los Angeles searches, most "found nothing".
 *
 * Cached for 10 minutes per range, and built by one request at a time
 * (MAX_DAYS says why): the server has few PHP workers.
 */
class SiteAnalyticsReport
{
    /** A listing's page: at its own address, or a run's under its show. */
    private const EVENT_PAGES_SQL = "('events.show', 'events.instance')";

    /**
     * The longest range the page offers. Every count reads the raw rows, so
     * a build slows as history grows: 35 s for the 69 days prod held on
     * 2026-12-10 (430k rows of people). Move the long ranges to the daily
     * totals (analytics_daily) by early 2027, before a build someone waits
     * for outlasts nginx's 60 s.
     */
    public const MAX_DAYS = 365;

    /** How long one build may hold the lock before another may start. */
    private const BUILD_LOCK_SECONDS = 300;

    private const REMOTE = "CAST(JSON_EXTRACT(analytics_events.props, '$.remoteLocation') AS UNSIGNED)";

    /** An At Home search's line: its online type's name (see withTypeName). */
    private const TYPE_NAME = 'CASE WHEN COALESCE('.self::REMOTE.", 0) = 0 THEN 'Any type'
        ELSE COALESCE(rl.name, CONCAT('Type ', ".self::REMOTE.')) END';

    /** Bump when the report's shape changes (see handle()). */
    private const VERSION = 18;

    /**
     * How long a report built by ei:analytics-warm is kept. It rebuilds the
     * page's ranges every hour, so the page answers from cache; this is
     * longer than that hour so a slow or missed run never leaves a gap.
     */
    public const WARM_MINUTES = 150;

    /** How long anything built on request (sections, other ranges) is kept. */
    public const CACHE_MINUTES = 10;

    private const LIMIT = 25;

    private const FILTER_PATHS = "'$.categories', '$.tags', '$.start', '$.end', '$.priceMin', '$.priceMax'";

    /**
     * Each kind of filter a search can carry, as a test on its props: for
     * the filter counts and for the filters on searches that found nothing.
     */
    private const FILTER_PATHS_TEST = "JSON_CONTAINS_PATH(COALESCE(analytics_events.props, '{}'), 'one', ".self::FILTER_PATHS.')';

    private const FILTER_KINDS = [
        'category' => "JSON_CONTAINS_PATH(COALESCE(analytics_events.props, '{}'), 'one', '$.categories')",
        'genre' => "JSON_CONTAINS_PATH(COALESCE(analytics_events.props, '{}'), 'one', '$.tags')",
        'dates' => "JSON_CONTAINS_PATH(COALESCE(analytics_events.props, '{}'), 'one', '$.start', '$.end')",
        'price' => "JSON_CONTAINS_PATH(COALESCE(analytics_events.props, '{}'), 'one', '$.priceMin', '$.priceMax')",
    ];

    public function handle(int $days = 30): array
    {
        $days = max(1, min(self::MAX_DAYS, $days));

        $key = $this->reportKey($days);

        // One build at a time: a second request waits for the first (up to
        // 20s, so the wait plus a build fits nginx's 60s) and then reads its cached result instead of starting another.
        // Throws LockTimeoutException if that is not enough; callers answer
        // "still building, try again" (AdminAnalyticsController, the MCP tool).
        // A cached report is answered at once, without waiting on the lock
        // (section pages hold it too while they build).
        return Cache::get($key) ?? Cache::lock('analytics:report:building', self::BUILD_LOCK_SECONDS)->block(20, fn () => Cache::remember($key, now()->addMinutes(self::CACHE_MINUTES), fn () => $this->fresh($days)));
    }

    /**
     * Builds the report afresh and caches it (ei:analytics-warm), so the
     * admin page never waits on a cold build. Holds the same lock as handle().
     */
    public function refresh(int $days): void
    {
        $days = max(1, min(self::MAX_DAYS, $days));

        // Nobody is waiting on a page here, so it can outwait a long build.
        Cache::lock('analytics:report:building', self::BUILD_LOCK_SECONDS)->block(90, fn () => Cache::put($this->reportKey($days), $this->fresh($days), now()->addMinutes(self::WARM_MINUTES)));
    }

    /**
     * Versioned: a report cached by older code (a different shape) must not
     * be served to newer code right after a deploy.
     */
    private function reportKey(int $days): string
    {
        return 'analytics:report:'.self::VERSION.":{$days}";
    }

    /**
     * A range that starts before counting did holds everything there is, the
     * same as the longest range: answered from that one when it was just
     * built (the warm builds it first), instead of adding up the same rows
     * again. Only today's and no older than CACHE_MINUTES, so a copy is
     * never staler than a report built on request; and not for a range
     * shorter than the days its bots cover.
     */
    private function fresh(int $days): array
    {
        $longest = $days < self::MAX_DAYS ? Cache::get($this->reportKey(self::MAX_DAYS)) : null;

        if ($longest !== null
            && $longest['counting_since'] > $this->since($days)->toDateString()
            && $longest['since'] === $this->since(self::MAX_DAYS)->toIso8601String()
            && now()->subMinutes(self::CACHE_MINUTES)->lte($longest['built_at'])
            && $days >= $longest['bots']['days']) {
            return array_merge($longest, ['days' => $days, 'since' => $this->since($days)->toIso8601String()]);
        }

        return $this->build($days);
    }

    private function build(int $days): array
    {
        // Whole UTC days: today and the $days - 1 before it.
        $since = $this->since($days);
        $previous = $since->copy()->subDays($days);
        $builtAt = now()->toIso8601String();
        $oldest = $this->oldestRow();
        // Bot rows are kept only this long, so a longer range would set a
        // month of bots against months of people.
        $botDays = min($days, max(7, (int) config('analytics.bot_raw_days', 30)));

        return [
            'days' => $days,
            'built_at' => $builtAt,
            'since' => $since->toIso8601String(),
            'counting_since' => $this->countingSince($oldest),
            'totals' => $this->totals($since, null, $this->measuredWindow($days)),
            'countries' => $this->countries($since, $days),
            'devices' => $this->devices($since, $days),
            'devices_since' => $this->devicesSince(),
            // The same span just before, for "vs prior period".
            // Same length, ending at this time of day N days ago, so a
            // part-day today is not set against a whole one (measured
            // counts are whole days from the daily totals). Null unless all
            // of it was counted: against a part, everything looks like growth.
            'totals_previous' => $oldest !== null && $oldest <= $previous->toDateTimeString()
                ? $this->totals($previous, now()->subDays($days), $this->measuredWindow($days, true))
                : null,
            'zero_result_total' => $this->typedSearches($since)->where('results', 0)->count(),
            'daily' => $oldest === null ? [] : $this->daily($since->max($this->countingSince($oldest))),
            'searches' => $this->searches($since),
            'at_home_searches' => $this->atHomeSearches($since),
            'zero_result_searches' => $this->zeroResultSearches($since),
            'filters' => $this->filterUsage($since),
            'events' => $this->events($since),
            'organizers' => $this->organizers($since),
            'view_sources' => $this->viewSources($since),
            'search_clicks' => $this->searchClicks($since),
            'bots' => ['days' => $botDays] + $this->bots($this->since($botDays)),
        ];
    }

    /**
     * The day (Y-m-d) of the oldest row the report can read, or null with
     * none: a range that starts before it is not fully counted, and days
     * before it are unknown, not zero.
     */
    public function countingSince(?string $oldest = null): ?string
    {
        $oldest ??= $this->oldestRow();

        return $oldest === null ? null : substr($oldest, 0, 10);
    }

    private function oldestRow(): ?string
    {
        return DB::table('analytics_events')->where('bot', 0)->min('occurred_at');
    }

    private function rows($since, ?string $type = null, $until = null): Builder
    {
        return DB::table('analytics_events')
            ->when($type, fn ($query) => $query->where('analytics_events.type', $type))
            ->where('analytics_events.occurred_at', '>=', $since)
            ->when($until, fn ($query) => $query->where('analytics_events.occurred_at', '<', $until))
            ->where('analytics_events.bot', 0);
    }

    /** Searches a person made (not map pans, see the class docblock). */
    private function typedSearches($since): Builder
    {
        return $this->rows($since, Analytics::SEARCH)->where('source', 'list');
    }

    /**
     * Result clicks that are believable: their search was a real typed one,
     * and the event was the one shown at that position. The beacon is a
     * plain POST anyone can send, so a click naming an event or position its
     * search never showed is left out. Past the first page the search row
     * does not list what Show more added, so those positions are taken as
     * given.
     */
    private function believableClicks($since): Builder
    {
        return $this->rows($since, Analytics::SEARCH_CLICK)
            ->join('analytics_events as s', function ($join) use ($since) {
                // The search itself inside the period, so "N of M searches"
                // never counts a click whose search is not among the M.
                $join->on('s.search_id', '=', 'analytics_events.search_id')
                    ->where('s.occurred_at', '>=', $since)
                    ->where('s.type', Analytics::SEARCH)
                    ->where('s.source', 'list')
                    ->where('s.bot', 0);
            })
            // A position no further down than the search's own result count.
            ->whereRaw('CAST(JSON_EXTRACT(analytics_events.props, \'$.position\') AS UNSIGNED) <= COALESCE(s.results, 0)')
            ->whereRaw("(CAST(JSON_EXTRACT(analytics_events.props, '$.position') AS UNSIGNED) > COALESCE(JSON_LENGTH(s.props, '$.shown'), 0)
                OR CAST(JSON_EXTRACT(s.props, CONCAT('$.shown[', CAST(JSON_EXTRACT(analytics_events.props, '$.position') AS UNSIGNED) - 1, ']')) AS UNSIGNED) = analytics_events.event_id)");
    }

    /**
     * A view of an event page: an event_view row (before page views were
     * recorded), or a page_view of a listing's page (since; RecordPageView).
     */
    private function eventViewSql(): string
    {
        return "(analytics_events.type = '".Analytics::EVENT_VIEW."' OR (analytics_events.type = '".Analytics::PAGE_VIEW."' AND analytics_events.page IN ".self::EVENT_PAGES_SQL.'))';
    }

    /**
     * Per type (map pans apart, as map_search): how many and by how many
     * different visitors, from the raw rows. 'people' is everyone the server
     * saw do anything, with beside it the browser-confirmed and engaged
     * visits (see measured()).
     */
    private function totals($since, $until, array $window): array
    {
        $totals = $this->rows($since, null, $until)
            ->selectRaw("CASE WHEN analytics_events.type = ? AND analytics_events.source = 'map' THEN 'map_search'
                    WHEN analytics_events.type = ? AND analytics_events.page IN ".self::EVENT_PAGES_SQL.' THEN ? ELSE analytics_events.type END AS kind,
                COUNT(*) AS total, COUNT(DISTINCT analytics_events.visitor) AS visitors', [Analytics::SEARCH, Analytics::PAGE_VIEW, Analytics::EVENT_VIEW])
            // People: visitors of rows the server saw (a late beacon is not
            // a visitor-day of its own).
            ->selectRaw("COUNT(DISTINCT IF(analytics_events.type IN ('".implode("', '", Analytics::SERVER_TYPES)."'), analytics_events.visitor, NULL)) AS people")
            // The rollup line (kind NULL) counts each visitor once overall.
            ->groupByRaw('kind WITH ROLLUP')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->kind ?? 'people' => [
                'total' => (int) $row->total,
                'visitors' => (int) ($row->kind === null ? $row->people : $row->visitors),
            ]])
            ->all();

        if (isset($totals['people'])) {
            $totals['people'] += $this->measured('all', $window)[''] ?? $this->unmeasured();
        }

        return $totals;
    }

    /**
     * Browser-confirmed and engaged visits, with the visits they compare to
     * (visitor-days with a page or event view, on measured days), from the
     * daily totals (type view; visitor-days add across days), keyed by the
     * dimension's key: the same numbers analytics-trend and analytics-top
     * give. Only whole days the ping was measured (js_visitors set), from
     * $first to $last (Y-m-d, see measuredWindow()). Empty when nothing was
     * measured in them.
     *
     * @return array<string, array{visitors_on_measured_days: int, confirmed_visitors: int, engaged_visitors: int, measured_since: string}>
     */
    private function measured(string $dim, array $window): array
    {
        if (! Analytics::hasConfirmationColumns()) {
            return [];
        }

        return DB::table('analytics_daily')
            ->where('dim', $dim)->where('type', AnalyticsRollup::VIEW)->where('bot', 0)->whereNotNull('js_visitors')
            ->whereBetween('day', $window)
            ->selectRaw('`key`, SUM(visitors) AS visitors, SUM(js_visitors) AS confirmed, SUM(engaged_visitors) AS engaged, MIN(day) AS since')
            ->groupBy('key')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->key => [
                'visitors_on_measured_days' => (int) $row->visitors,
                'confirmed_visitors' => (int) $row->confirmed,
                'engaged_visitors' => (int) $row->engaged,
                'measured_since' => substr((string) $row->since, 0, 10),
            ]])
            ->all();
    }

    /**
     * The whole days measured counts cover, [first, last]: the period's
     * days before today (today is partial, and complete only once it is
     * over), or for the period before, as many whole days ending the day
     * before the period starts. So "vs prior period" sets whole days
     * against the same number of whole days. Empty (first after last) for
     * a one-day period.
     *
     * @return array{0: string, 1: string}
     */
    private function measuredWindow(int $days, bool $previous = false): array
    {
        $whole = $days - 1;
        $last = now('UTC')->startOfDay()->subDay()->subDays($previous ? $whole : 0);

        return [$last->copy()->subDays($whole - 1)->toDateString(), $last->toDateString()];
    }

    /** measured()'s answer when nothing in the range was measured. */
    private function unmeasured(): array
    {
        return ['visitors_on_measured_days' => null, 'confirmed_visitors' => null, 'engaged_visitors' => null, 'measured_since' => null];
    }

    /**
     * Per UTC day from $since, every day (zeros included): event views,
     * searches and ticket clicks.
     */
    private function daily($since): array
    {
        $counts = $this->rows($since)
            ->whereIn('type', [Analytics::EVENT_VIEW, Analytics::PAGE_VIEW, Analytics::SEARCH, Analytics::TICKET_CLICK])
            ->whereRaw("(type <> ? OR source = 'list')", [Analytics::SEARCH])
            ->whereRaw('(type <> ? OR page IN '.self::EVENT_PAGES_SQL.')', [Analytics::PAGE_VIEW])
            ->selectRaw('DATE(occurred_at) AS day, IF(type = ?, ?, type) AS kind, COUNT(*) AS total', [Analytics::PAGE_VIEW, Analytics::EVENT_VIEW])
            ->groupBy('day', 'kind')
            ->get()
            ->groupBy('day');

        $series = [];
        for ($day = $since->copy()->startOfDay(); $day->lte(now()); $day->addDay()) {
            $rows = $counts->get($day->toDateString(), collect())->pluck('total', 'kind');
            $series[] = [
                'day' => $day->toDateString(),
                'event_views' => (int) ($rows[Analytics::EVENT_VIEW] ?? 0),
                'searches' => (int) ($rows[Analytics::SEARCH] ?? 0),
                'ticket_clicks' => (int) ($rows[Analytics::TICKET_CLICK] ?? 0),
            ];
        }

        return $series;
    }

    /**
     * The places people search most, how often each came back empty, and how
     * many of those searches led to a result click.
     */
    private function searches($since, ?string $contains = null, int $limit = self::LIMIT): array
    {
        $clicked = $this->believableClicks($since)->select('analytics_events.search_id')->distinct();

        return $this->typedSearches($since)
            ->leftJoinSub($clicked, 'clicked', 'clicked.search_id', '=', 'analytics_events.search_id')
            ->whereNotNull('query')
            ->where('query', '!=', '')
            ->when($contains !== null, fn ($query) => $query->where('query', 'like', '%'.self::escapeLike($contains).'%'))
            ->selectRaw('query, COUNT(*) AS searches, SUM(results = 0) AS found_nothing, COUNT(clicked.search_id) AS clicked')
            ->groupBy('query')
            ->orderByDesc('searches')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'place' => $row->query,
                'searches' => (int) $row->searches,
                'found_nothing' => (int) $row->found_nothing,
                'clicked' => (int) $row->clicked,
                'click_rate' => $row->searches > 0 ? round($row->clicked / $row->searches, 3) : null,
            ])
            ->all();
    }

    /** At Home searches by online type (none picked: "any type"). */
    private function atHomeSearches($since, int $limit = self::LIMIT): array
    {
        $clicked = $this->believableClicks($since)->select('analytics_events.search_id')->distinct();

        return $this->withTypeName($this->atHome($this->typedSearches($since)))
            ->leftJoinSub($clicked, 'clicked', 'clicked.search_id', '=', 'analytics_events.search_id')
            ->selectRaw(self::TYPE_NAME.' AS place, COUNT(*) AS searches, SUM(results = 0) AS found_nothing, COUNT(clicked.search_id) AS clicked')
            ->groupBy('place')
            ->orderByDesc('searches')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'place' => ucfirst($row->place),
                'searches' => (int) $row->searches,
                'found_nothing' => (int) $row->found_nothing,
                'clicked' => (int) $row->clicked,
                'click_rate' => $row->searches > 0 ? round($row->clicked / $row->searches, 3) : null,
            ])
            ->all();
    }

    /** At Home searches: no place typed, the At Home tab. */
    private function atHome(Builder $query): Builder
    {
        return $query
            ->where(fn ($none) => $none->whereNull('analytics_events.query')->orWhere('analytics_events.query', ''))
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(analytics_events.props, '$.searchType')) = 'atHome'");
    }

    /**
     * Joins each At Home search to its online type, so lists group on the
     * type's NAME (TYPE_NAME) while counting: remote_locations holds exact
     * duplicate names (two "Sms/Text Message"), and grouping by id would
     * split one type into two lines and count a visitor of both twice.
     */
    private function withTypeName(Builder $query): Builder
    {
        return $query->leftJoin('remote_locations as rl', fn ($join) => $join->on('rl.id', '=', DB::raw(self::REMOTE)));
    }

    /**
     * Admin search boxes: any event whose name contains $text (not only the
     * top 25), or any typed place, over the same range as the report. Not
     * cached; both read an indexed slice (event ids, or typed searches).
     */
    public function findEvents(string $text, int $days = 30): array
    {
        // Every matching event (a few thousand at most), ranked by views
        // inside events(), so a common word cannot crowd out the busiest.
        $ids = Event::withoutGlobalScopes()->withTrashed()
            ->where('name', 'like', '%'.self::escapeLike($text).'%')
            ->pluck('id')
            ->all();

        return $ids === [] ? [] : $this->events($this->since($days), $ids);
    }

    public function findPlaces(string $text, int $days = 30): array
    {
        return $this->searches($this->since($days), $text);
    }

    /** Searches that found nothing, for a typed place or an At Home type whose name matches. */
    public function findUnmet(string $text, int $days = 30): array
    {
        return $this->zeroResultSearches($this->since($days), $text);
    }

    /**
     * How many rows a section page can list (events: this many of each of
     * its three leader lists, merged, see events()).
     */
    public const SECTION_LIMIT = 500;

    /**
     * One section of the report in full (up to SECTION_LIMIT rows), for the
     * admin page's section view, which sorts and filters them itself.
     * Cached like the report.
     */
    public function section(string $name, int $days = 30): array
    {
        $days = max(1, min(self::MAX_DAYS, $days));
        $since = $this->since($days);
        $limit = self::SECTION_LIMIT;

        $key = 'analytics:section:'.self::VERSION.":{$name}:{$days}";
        $build = fn () => Cache::remember($key, now()->addMinutes(self::CACHE_MINUTES), fn () => match ($name) {
            'places' => $this->searches($since, null, $limit),
            'unmet' => $this->zeroResultSearches($since, null, $limit),
            'at_home' => $this->atHomeSearches($since, $limit),
            'events' => $this->events($since, null, $limit),
            'sources' => $this->viewSources($since, $limit),
            'countries' => $this->countries($since, $days, 250),
        });

        // A cold build waits behind any other report build (same lock as
        // handle()), so quick taps between ranges cannot stack up scans.
        return Cache::get($key) ?? Cache::lock('analytics:report:building', self::BUILD_LOCK_SECONDS)->block(20, $build);
    }

    private function since(int $days)
    {
        return now()->subDays(max(1, min(self::MAX_DAYS, $days)) - 1)->startOfDay();
    }

    private static function escapeLike(string $text): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text);
    }

    /**
     * Searches that found nothing, by place: the gaps worth filling. Split
     * into "with filters" (the filters may be why) and plain.
     */
    private function zeroResultSearches($since, ?string $contains = null, int $limit = self::LIMIT): array
    {
        $like = $contains === null ? null : '%'.self::escapeLike($contains).'%';
        $columns = "COUNT(*) AS searches,
            SUM(JSON_CONTAINS_PATH(COALESCE(props, '{}'), 'one', ".self::FILTER_PATHS.')) AS with_filters,
            COUNT(DISTINCT visitor) AS visitors, MAX(occurred_at) AS last_searched, '.self::filterSums();

        // Typed places, grouped on the text in its own collation, so
        // "Austin" and "austin" are one place.
        $places = $this->typedSearches($since)
            ->where('results', 0)
            ->whereNotNull('analytics_events.query')
            ->where('analytics_events.query', '!=', '')
            ->when($like !== null, fn ($query) => $query->where('analytics_events.query', 'like', $like))
            ->selectRaw("analytics_events.query AS place, {$columns}")
            ->groupBy('analytics_events.query')
            ->orderByDesc('searches')
            ->limit($limit)
            ->get()
            // each() stops at a callback returning false, so no arrow fn here.
            ->each(function ($row) {
                $row->kind = 'place';
            });

        // At Home searches, grouped by online type: a separate list, so no
        // typed text can be mistaken for one.
        $types = $like === null ? null : RemoteLocation::where('name', 'like', $like)->pluck('id')->all();
        $atHome = $types === [] ? collect() : $this->atHome($this->typedSearches($since))
            ->where('results', 0)
            ->when($types !== null, fn ($query) => $query->whereIn(DB::raw(self::REMOTE), $types))
            ->pipe(fn ($query) => $this->withTypeName($query))
            ->selectRaw(self::TYPE_NAME." AS place, {$columns}")
            ->groupBy('place')
            ->orderByDesc('searches')
            ->limit($limit)
            ->get()
            ->each(function ($row) {
                $row->kind = 'at_home';
                $row->place = ucfirst($row->place);
            });

        // No place and not At Home (all events, with only filters set): one
        // 'no_place' line, so the rows add up to zero_result_total. Not
        // searchable.
        $noPlace = $like !== null ? collect() : $this->typedSearches($since)
            ->where('results', 0)
            ->where(fn ($none) => $none->whereNull('analytics_events.query')->orWhere('analytics_events.query', ''))
            ->whereRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(analytics_events.props, '$.searchType')), '') <> 'atHome'")
            ->selectRaw("'' AS place, {$columns}")
            ->havingRaw('COUNT(*) > 0')
            ->get()
            ->each(function ($row) {
                $row->kind = 'no_place';
            });

        return $places->concat($atHome)->concat($noPlace)
            ->sortByDesc('searches')
            ->take($limit)
            ->map(fn ($row) => [
                // 'place' (typed), 'at_home' (place = the online type) or
                // 'no_place' (one line, place empty): what the line is,
                // never read from its text, which visitors control.
                'kind' => $row->kind,
                'place' => $row->place,
                'searches' => (int) $row->searches,
                'with_filters' => (int) $row->with_filters,
                // Which filters those were: how many had each kind on.
                'filters' => self::filterCounts($row),
                'visitors' => (int) $row->visitors,
                'last_searched' => $row->last_searched,
            ])
            ->values()
            ->all();
    }

    /** One SUM per filter kind, named filter_<kind>. */
    private static function filterSums(): string
    {
        return collect(self::FILTER_KINDS)->map(fn ($test, $kind) => "SUM({$test}) AS filter_{$kind}")->implode(', ');
    }

    private static function filterCounts(object $row): array
    {
        return collect(self::FILTER_KINDS)->map(fn ($test, $kind) => (int) $row->{"filter_{$kind}"})->all();
    }

    /**
     * Which filters people use: how many typed searches had each kind on
     * (and how many of those found nothing), and the categories and genres
     * picked most. A search with two genres counts once for each.
     */
    private function filterUsage($since, int $limit = self::LIMIT): array
    {
        $totals = $this->typedSearches($since)
            ->selectRaw('COUNT(*) AS searches, SUM('.self::FILTER_PATHS_TEST.') AS with_filters, '.self::filterSums().', '
                .collect(self::FILTER_KINDS)->map(fn ($test, $kind) => "SUM({$test} AND results = 0) AS empty_{$kind}")->implode(', '))
            ->first();

        return [
            'searches' => (int) $totals->searches,
            'with_filters' => (int) $totals->with_filters,
            'kinds' => collect(self::FILTER_KINDS)->map(fn ($test, $kind) => [
                'searches' => (int) $totals->{"filter_{$kind}"},
                'found_nothing' => (int) $totals->{"empty_{$kind}"},
            ])->all(),
            'categories' => $this->pickedMost($since, 'categories', Category::class, $limit),
            'genres' => $this->pickedMost($since, 'tags', Genre::class, $limit),
        ];
    }

    /**
     * The ids in one props list ($.categories or $.tags), most picked first,
     * with their names. The lists are ids the search page resolved, but a
     * value that is not a whole number is skipped rather than read as 0, and
     * an id listed twice in one search counts that search once.
     */
    private function pickedMost($since, string $list, string $model, int $limit): array
    {
        $rows = $this->typedSearches($since)
            ->crossJoin(DB::raw("JSON_TABLE(COALESCE(analytics_events.props, '{}'), '$.{$list}[*]' COLUMNS (id BIGINT UNSIGNED PATH '$' NULL ON EMPTY NULL ON ERROR, raw JSON PATH '$')) AS picked"))
            // Whole numbers only: MySQL would round 1.5 into id 2.
            ->whereRaw("JSON_TYPE(picked.raw) IN ('INTEGER', 'UNSIGNED INTEGER')")
            ->where('picked.id', '>', 0)
            ->selectRaw('picked.id, COUNT(DISTINCT analytics_events.id) AS searches, COUNT(DISTINCT CASE WHEN analytics_events.results = 0 THEN analytics_events.id END) AS found_nothing')
            ->groupBy('picked.id')
            ->orderByDesc('searches')
            ->limit($limit)
            ->get();

        $names = $model::query()->withoutGlobalScopes()->whereIn('id', $rows->pluck('id'))->pluck('name', 'id');

        return $rows->map(fn ($row) => [
            'id' => (int) $row->id,
            'name' => $names[$row->id] ?? null,
            'searches' => (int) $row->searches,
            'found_nothing' => (int) $row->found_nothing,
        ])->all();
    }

    /** The most viewed events, with their ticket clicks and click-through. */
    private function events($since, ?array $onlyIds = null, int $limit = self::LIMIT): array
    {
        // The top by views, by ticket clicks and by click-through (10+
        // views), merged: the page sorts by any of the three, and each must
        // see its own leaders, not a re-sort of the most viewed.
        $base = fn () => $this->rows($since)
            ->whereRaw("({$this->eventViewSql()} OR analytics_events.type = ?)", [Analytics::TICKET_CLICK])
            ->when($onlyIds !== null, fn ($query) => $query->whereIn('event_id', $onlyIds), fn ($query) => $query->whereNotNull('event_id'))
            ->selectRaw("event_id, SUM({$this->eventViewSql()}) AS views, SUM(type = ?) AS ticket_clicks", [Analytics::TICKET_CLICK])
            ->groupBy('event_id')
            ->limit($limit);

        $counts = $base()->orderByDesc('views')->get()
            ->concat($base()->orderByDesc('ticket_clicks')->having('ticket_clicks', '>', 0)->get())
            ->concat($base()->having('views', '>=', 10)->orderByRaw('ticket_clicks / views DESC')->get())
            ->unique('event_id')
            ->sortByDesc('views')
            ->values();

        $events = Event::withoutGlobalScopes()->withTrashed()
            ->with('location:id,event_id,city,region,country')
            ->whereIn('id', $counts->pluck('event_id'))
            ->get(['id', 'name', 'slug', 'project_id', 'instance_slug', 'thumbImagePath', 'hasLocation', 'deleted_at'])
            ->keyBy('id');

        return $counts->map(fn ($row) => [
            'event_id' => (int) $row->event_id,
            'name' => $events[$row->event_id]->name ?? null,
            'slug' => isset($events[$row->event_id]) && ! $events[$row->event_id]->trashed() ? $events[$row->event_id]->slug : null,
            'public_url' => isset($events[$row->event_id]) && ! $events[$row->event_id]->trashed() ? $events[$row->event_id]->publicPath() : null,
            'thumb' => $events[$row->event_id]->thumbImagePath ?? null,
            'city' => $events[$row->event_id]->location->city ?? null,
            'online' => isset($events[$row->event_id]) && ! $events[$row->event_id]->hasLocation,
            'views' => (int) $row->views,
            'ticket_clicks' => (int) $row->ticket_clicks,
            'click_through' => $row->views > 0 ? round($row->ticket_clicks / $row->views, 3) : null,
        ])->all();
    }

    /**
     * The organizer pages people open most (page views, so only while the
     * page_views capture is on), with each organizer's name and address.
     */
    private function organizers($since, int $limit = self::LIMIT): array
    {
        $counts = $this->rows($since, Analytics::PAGE_VIEW)
            ->where('page', 'organizers.show')
            ->whereNotNull('organizer_id')
            ->selectRaw('organizer_id, COUNT(*) AS views, COUNT(DISTINCT visitor) AS visitors')
            ->groupBy('organizer_id')
            ->orderByDesc('views')
            ->limit($limit)
            ->get();

        $organizers = Organizer::withoutGlobalScopes()
            ->whereIn('id', $counts->pluck('organizer_id'))
            ->get(['id', 'name', 'slug', 'thumbImagePath'])
            ->keyBy('id');

        return $counts->map(fn ($row) => [
            'organizer_id' => (int) $row->organizer_id,
            'name' => $organizers[$row->organizer_id]->name ?? null,
            'slug' => $organizers[$row->organizer_id]->slug ?? null,
            'thumb' => $organizers[$row->organizer_id]->thumbImagePath ?? null,
            'views' => (int) $row->views,
            'visitors' => (int) $row->visitors,
        ])->all();
    }

    /** Where event page views came from (Analytics::referrer), and the top outside sites. */
    private function viewSources($since, int $limit = self::LIMIT): array
    {
        $sources = $this->rows($since)->whereRaw($this->eventViewSql())
            ->selectRaw('source, COUNT(*) AS views')
            ->groupBy('source')
            ->orderByDesc('views')
            ->pluck('views', 'source')
            ->map(fn ($views) => (int) $views)
            ->all();

        $sites = $this->rows($since)->whereRaw($this->eventViewSql())
            ->whereNotNull('props')
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(props, '$.ref')) AS site, COUNT(*) AS views")
            ->groupBy('site')
            ->havingRaw('site IS NOT NULL')
            ->orderByDesc('views')
            ->limit($limit)
            ->pluck('views', 'site')
            ->map(fn ($views) => (int) $views)
            ->all();

        return ['by_kind' => $sources, 'outside_sites' => $sites];
    }

    /** How often a search leads to a result click, and where in the list the clicks land. */
    private function searchClicks($since): array
    {
        // Typed searches only, on both sides of the rate (class docblock).
        $searches = $this->typedSearches($since)->whereNotNull('search_id')->count();
        $clicked = $this->believableClicks($since)->distinct()->count('analytics_events.search_id');

        $positions = $this->believableClicks($since)
            // Each result counted once per search: the same click sent again
            // (a double click, or a script replaying it) is one click.
            ->selectRaw("LEAST(CAST(JSON_EXTRACT(analytics_events.props, '$.position') AS UNSIGNED), 11) AS position, COUNT(DISTINCT analytics_events.search_id, analytics_events.event_id) AS clicks")
            ->groupBy('position')
            ->orderBy('position')
            ->pluck('clicks', 'position')
            ->mapWithKeys(fn ($clicks, $position) => [($position >= 11 ? '11+' : (string) $position) => (int) $clicks])
            ->all();

        return [
            'searches' => $searches,
            'searches_with_a_click' => $clicked,
            'click_rate' => $searches > 0 ? round($clicked / $searches, 3) : null,
            'by_position' => $positions,
        ];
    }

    /**
     * Visitors by country (raw rows the server saw: a beacon alone is not a
     * visit from anywhere), and from the daily totals, visits on measured
     * days and how many were browser confirmed (null when nothing was
     * measured; see measured()). Once measuring has begun the dashboard
     * shows visits on measured days, so the top countries are the top by
     * that.
     */
    private function countries($since, int $days, int $limit = 15): array
    {
        return $this->visitorsBy('country', $since, $days, $limit);
    }

    /**
     * Visitors by device type (mobile, desktop, tablet, other), counted like
     * countries(). Only from the day device capture was switched on.
     */
    private function devices($since, int $days): array
    {
        return $this->visitorsBy('device', $since, $days, 10);
    }

    /**
     * The first day a device type was recorded (Y-m-d), from the daily
     * totals or, before the first rollup, the raw rows; null if never.
     * Device capture can start mid-period, so the page says from when.
     */
    private function devicesSince(): ?string
    {
        $day = DB::table('analytics_daily')->where('dim', 'device')->where('bot', 0)->min('day')
            ?? DB::table('analytics_events')->whereNotNull('device')->where('bot', 0)->min('occurred_at');

        return $day === null ? null : substr((string) $day, 0, 10);
    }

    /** countries() and devices(): visitors per value of $column (also its daily totals dim). */
    private function visitorsBy(string $column, $since, int $days, int $limit): array
    {
        $measured = $this->measured($column, $this->measuredWindow($days));
        $rows = $this->rows($since)
            ->whereNotNull("analytics_events.{$column}")
            ->selectRaw("analytics_events.{$column} AS value, COUNT(DISTINCT IF(analytics_events.type IN ('".implode("', '", Analytics::SERVER_TYPES)."'), analytics_events.visitor, NULL)) AS visitors")
            ->groupBy("analytics_events.{$column}")
            ->havingRaw('visitors > 0')
            ->get()
            ->map(fn ($row) => [
                'value' => $row->value,
                'visitors' => (int) $row->visitors,
                'visitors_on_measured_days' => $measured === [] ? null : ($measured[$row->value]['visitors_on_measured_days'] ?? 0),
                'confirmed' => $measured === [] ? null : ($measured[$row->value]['confirmed_visitors'] ?? 0),
            ]);

        return $rows
            ->sortBy([['visitors_on_measured_days', 'desc'], ['visitors', 'desc']])
            ->take($limit)
            ->mapWithKeys(fn ($row) => [$row['value'] => array_diff_key($row, ['value' => 1])])
            ->all();
    }

    /** What the bot flags caught (everything above leaves these out). */
    private function bots($since): array
    {
        // Not time-on-page notes, nav typing or load pings (never rows, but
        // just in case): people send those and bots do not, so counting them
        // would make the bot share look smaller.
        $row = DB::table('analytics_events')
            ->where('occurred_at', '>=', $since)
            ->whereNotIn('type', [Analytics::PAGE_LEAVE, Analytics::NAV_SEARCH, Analytics::PAGE_PING])
            ->selectRaw('COUNT(*) AS total, SUM(bot > 0) AS flagged,
                SUM((bot & ?) > 0) AS crawler, SUM((bot & ?) > 0) AS no_user_agent,
                SUM((bot & ?) > 0) AS over_daily_cap, SUM((bot & ?) > 0) AS datacenter, SUM((bot & ?) > 0) AS odd_headers,
                SUM((bot & ?) > 0) AS automation', [
                Analytics::BOT_CRAWLER, Analytics::BOT_NO_USER_AGENT, Analytics::BOT_OVER_DAILY_CAP, Analytics::BOT_DATACENTER, Analytics::BOT_HEADERS,
                Analytics::BOT_AUTOMATION,
            ])
            ->first();

        return [
            'all_rows' => (int) $row->total,
            'flagged' => (int) $row->flagged,
            'share' => $row->total > 0 ? round($row->flagged / $row->total, 3) : null,
            'crawler' => (int) $row->crawler,
            'no_user_agent' => (int) $row->no_user_agent,
            'over_daily_cap' => (int) $row->over_daily_cap,
            'datacenter' => (int) $row->datacenter,
            'odd_headers' => (int) $row->odd_headers,
            'automation' => (int) $row->automation,
        ];
    }
}
