<?php

namespace App\Support\Analytics;

use App\Console\Commands\AnalyticsRollup;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The counts of the admin report (SiteAnalyticsReport) that can be added up
 * a day at a time: kept per day in analytics_daily (type 'report', people
 * only, written by ei:analytics-rollup), so a long range adds up days
 * instead of every raw row. The other daily totals cannot answer these: they
 * count visits per type and per page, and one person on both an event's
 * page and a run's page is one visit here.
 *
 * Each count is defined once (counts()) and used for both the daily rows and
 * the raw rows of the days not totalled yet, so the two always agree.
 * Visitor codes change every UTC day, so visits add up across days.
 */
class ReportTotals
{
    public const TYPE = 'report';

    /** Marks a day whose counts were written after the day was over. */
    public const DONE = 'report_done';

    /**
     * Today and the days the nightly rollup still rebuilds (late flushes)
     * are always counted from the raw rows.
     */
    private const RAW_DAYS = 3;

    /** A listing's page: at its own address, or a run's under its show. */
    public const EVENT_PAGES_SQL = "('events.show', 'events.instance')";

    /**
     * A view of an event page: an event_view row (before page views were
     * recorded), or a page_view of a listing's page (since; RecordPageView).
     */
    public const EVENT_VIEW_SQL = "(e.type = '".Analytics::EVENT_VIEW."' OR (e.type = '".Analytics::PAGE_VIEW."' AND e.page IN ".self::EVENT_PAGES_SQL.'))';

    /**
     * name => [key, which people rows count], over analytics_events e.
     * Stored under dim "report_{name}", a 16-character column.
     */
    private static function counts(): array
    {
        // Visitors of rows the server saw: a late beacon is not a visit of
        // its own.
        $seen = "e.type IN ('".implode("', '", Analytics::SERVER_TYPES)."')";

        return [
            // Every row, by kind: map pans apart from typed searches, event
            // pages apart from other pages.
            'kind' => ["CASE WHEN e.type = '".Analytics::SEARCH."' AND e.source = 'map' THEN '".AnalyticsRollup::MAP_SEARCH."'
                WHEN ".self::EVENT_VIEW_SQL." THEN '".Analytics::EVENT_VIEW."' ELSE e.type END", 'TRUE'],
            'people' => ["''", $seen],
            'country' => ['e.country', $seen],
            'device' => ['e.device', $seen],
            // Where event page views came from, and the outside sites.
            'source' => ["COALESCE(e.source, '')", self::EVENT_VIEW_SQL],
            'ref' => ["JSON_UNQUOTE(JSON_EXTRACT(e.props, '$.ref'))", self::EVENT_VIEW_SQL],
            // Views of organizers' own pages.
            'organizer' => ['e.organizer_id', "e.type = '".Analytics::PAGE_VIEW."' AND e.page = 'organizers.show'"],
        ];
    }

    /** Writes one day's counts (run inside a transaction: it replaces them). */
    public static function write(CarbonInterface $day): void
    {
        $date = $day->toDateString();
        DB::table('analytics_daily')->where('day', $date)->where('type', self::TYPE)->delete();

        $written = 0;
        foreach (array_keys(self::counts()) as $name) {
            [$sql, $bindings] = self::raw($name, $day, $day->copy()->addDay());
            $written += DB::affectingStatement("INSERT INTO analytics_daily (day, type, dim, `key`, bot, hits, visitors) SELECT ?, ?, ?, `key`, 0, hits, visitors FROM ({$sql}) counted",
                [$date, self::TYPE, "report_{$name}", ...$bindings]);
        }

        // Only a day that was over when counted is ever read from here. A
        // day with no rows leaves none (untotalledDays looks for any).
        if ($written > 0 && $day->copy()->addDay()->lte(now())) {
            DB::table('analytics_daily')->insert(['day' => $date, 'type' => self::TYPE, 'dim' => self::DONE, 'key' => '', 'bot' => 0]);
        }
    }

    /**
     * Days old enough to be read from the daily totals, with people's raw
     * rows behind them, but no finished report counts. Not the newest days
     * (their nightly rebuild is still to come), nor the last two before
     * pruning, whose raw rows may already be partly gone.
     *
     * @return CarbonImmutable[]
     */
    public static function missingDays(): array
    {
        $first = DB::table('analytics_events')->where('bot', 0)->min('occurred_at');
        if ($first === null) {
            return [];
        }

        $kept = CarbonImmutable::now('UTC')->startOfDay()->subDays(max(30, (int) config('analytics.raw_days', 395)) - 2);
        $first = CarbonImmutable::parse($first, 'UTC')->startOfDay()->max($kept);
        $last = self::firstRawDay();
        $done = self::doneDays($first, $last);
        $missing = [];
        for ($day = $first; $day->lt($last); $day = $day->addDay()) {
            if (! isset($done[$day->toDateString()]) && self::hasRows($day)) {
                $missing[] = $day;
            }
        }

        return $missing;
    }

    /** The first of the newest days, always counted from the raw rows. */
    private static function firstRawDay(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfDay()->subDays(self::RAW_DAYS - 1);
    }

    /**
     * One count from $since (the start of a UTC day) until $until (null:
     * now), most rows first: key => {hits, visitors}.
     *
     * @return Collection<string, object{hits: int, visitors: int}>
     */
    public static function read(string $name, CarbonInterface $since, ?CarbonInterface $until = null): Collection
    {
        $from = self::rawFrom($since, $until);
        [$raw, $bindings] = self::raw($name, $from, $until);

        return collect(DB::select("SELECT `key`, SUM(hits) AS hits, SUM(visitors) AS visitors FROM (
                SELECT `key`, hits, visitors FROM analytics_daily WHERE dim = ? AND type = ? AND bot = 0 AND day >= ? AND day < ?
                UNION ALL {$raw}
            ) counted GROUP BY `key` ORDER BY hits DESC, `key`",
            ["report_{$name}", self::TYPE, $since->toDateString(), $from->toDateString(), ...$bindings]))
            ->mapWithKeys(fn ($row) => [(string) $row->key => (object) ['hits' => (int) $row->hits, 'visitors' => (int) $row->visitors]]);
    }

    /**
     * One count's hits per day from $since: day (Y-m-d) => [key => hits].
     *
     * @return Collection<string, array<string, int>>
     */
    public static function readDays(string $name, CarbonInterface $since): Collection
    {
        $from = self::rawFrom($since);
        [$key, $where] = self::counts()[$name];
        $key = AnalyticsRollup::keyed($key);

        return collect(DB::select("SELECT day, `key`, hits FROM analytics_daily WHERE dim = ? AND type = ? AND bot = 0 AND day >= ? AND day < ?
            UNION ALL
            SELECT DATE(e.occurred_at), {$key}, COUNT(*) FROM analytics_events e WHERE e.bot = 0 AND e.occurred_at >= ? AND {$where} AND ({$key}) IS NOT NULL GROUP BY 1, 2",
            ["report_{$name}", self::TYPE, $since->toDateString(), $from->toDateString(), $from->format('Y-m-d H:i:s')]))
            ->groupBy(fn ($row) => substr((string) $row->day, 0, 10))
            ->map(fn ($rows) => $rows->mapWithKeys(fn ($row) => [$row->key => (int) $row->hits])->all());
    }

    /**
     * The first moment not read from the daily totals: the first day in the
     * range without finished counts, at the latest RAW_DAYS back or the day
     * $until falls in. A missing day is therefore slower, never wrong; one
     * with no rows at all is stepped over.
     */
    public static function rawFrom(CarbonInterface $since, ?CarbonInterface $until = null): CarbonImmutable
    {
        $since = CarbonImmutable::instance($since)->utc()->startOfDay();
        $last = self::firstRawDay();
        if ($until !== null) {
            $last = $last->min(CarbonImmutable::instance($until)->utc()->startOfDay());
        }

        // Days before the first recorded row have nothing to total.
        $first = DB::table('analytics_events')->where('bot', 0)->min('occurred_at');
        $day = $first === null ? $last : $since->max(CarbonImmutable::parse($first, 'UTC')->startOfDay());
        $done = self::doneDays($day, $last);
        while ($day->lt($last) && (isset($done[$day->toDateString()]) || ! self::hasRows($day))) {
            $day = $day->addDay();
        }

        return $since->max($day->min($last));
    }

    private static function hasRows(CarbonImmutable $day): bool
    {
        return DB::table('analytics_events')->where('bot', 0)
            ->where('occurred_at', '>=', $day->format('Y-m-d H:i:s'))->where('occurred_at', '<', $day->addDay()->format('Y-m-d H:i:s'))->exists();
    }

    /** @return array<string, int> finished days (Y-m-d) from $from up to $before, as keys */
    private static function doneDays(CarbonInterface $from, CarbonInterface $before): array
    {
        return DB::table('analytics_daily')->where('dim', self::DONE)->where('type', self::TYPE)
            ->where('day', '>=', $from->toDateString())->where('day', '<', $before->toDateString())
            ->pluck('day')->map(fn ($day) => substr((string) $day, 0, 10))->flip()->all();
    }

    /** @return array{0: string, 1: array} one count straight from the raw rows (key, hits, visitors) */
    private static function raw(string $name, CarbonInterface $from, ?CarbonInterface $until): array
    {
        [$key, $where] = self::counts()[$name];
        $key = AnalyticsRollup::keyed($key);

        return ["SELECT {$key} AS `key`, COUNT(*) AS hits, COUNT(DISTINCT e.visitor) AS visitors
            FROM analytics_events e
            WHERE e.bot = 0 AND e.occurred_at >= ?".($until === null ? '' : ' AND e.occurred_at < ?')." AND {$where} AND ({$key}) IS NOT NULL
            GROUP BY 1", [$from->format('Y-m-d H:i:s'), ...($until === null ? [] : [$until->format('Y-m-d H:i:s')])]];
    }
}
