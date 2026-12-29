<?php

namespace App\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

class ScheduleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->app->booted(function () {
            $schedule = $this->app->make(Schedule::class);

            $schedule->command('ei:check-closing-events')
                ->dailyAt('00:00')
                ->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/event-renewals.log'));

            // Link requests left unanswered for 72 hours go to the moderators.
            $schedule->command('ei:escalate-link-requests')
                ->hourlyAt(15)
                ->withoutOverlapping();

            // Every five minutes: an embargo can lift at a time of day (Sunday
            // 8:00 AM), and the query only reads embargoed events.
            $schedule->command('ei:publish-embargoed')
                ->everyFiveMinutes()
                // A run killed mid-way frees its lock in 10 minutes, not 24 hours.
                ->withoutOverlapping(10)
                ->appendOutputTo(storage_path('logs/publish-events.log'));

            // First-party analytics: the buffer to MySQL every minute (a
            // handful of rows, see AnalyticsFlush), old raw rows nightly.
            $schedule->command('ei:analytics-flush')
                ->everyMinute()
                ->withoutOverlapping(5);

            $schedule->command('ei:analytics-geo-update')
                ->dailyAt('03:50')
                ->withoutOverlapping();

            // Daily totals: the last three days nightly (late flushes), and
            // today every hour so recent ranges never need raw rows.
            $schedule->command('ei:analytics-rollup')
                ->dailyAt('03:20')
                ->withoutOverlapping();

            $schedule->command('ei:analytics-rollup', ['--day' => 'today'])
                ->hourlyAt(45)
                ->withoutOverlapping();

            // The admin Analytics pages' numbers, rebuilt ahead of time so
            // they open at once (see AnalyticsWarm).
            $schedule->command('ei:analytics-warm')
                ->hourlyAt(50)
                ->withoutOverlapping(30)
                ->when(fn () => config('analytics.enabled'));

            $schedule->command('ei:analytics-prune')
                ->dailyAt('03:40')
                ->withoutOverlapping();

            // Google Search Console totals (the last 5 settled days), only
            // while it is configured (see SearchConsoleImport).
            // Each import moves the period every Search answer is cached
            // under, so the warm runs again straight after it.
            $schedule->command('ei:search-console-import')
                ->dailyAt('04:10')
                ->withoutOverlapping()
                ->then(fn () => \Illuminate\Support\Facades\Artisan::call('ei:analytics-warm'))
                ->when(fn () => \App\Support\Google\SearchConsole::configured());

            // Featured events lose a point every few days (config/featured.php).
            // Hourly: the query reads only featured rows whose clock is due,
            // and the command writes to the log only when one changed.
            $schedule->command('ei:decay-featured')
                ->hourlyAt(25)
                ->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/featured-decay.log'));

            // A new Site Updates post arrives with a deploy; within the hour a
            // copy goes to the admins who turned that email on.
            $schedule->command('ei:email-site-updates')
                ->hourlyAt(40)
                ->withoutOverlapping();

            // Drafts made by "New event" and never filled in at all, after 3 days.
            // Every removed id goes to the log.
            $schedule->command('ei:prune-blank-drafts')
                ->dailyAt('03:35')
                ->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/prune-blank-drafts.log'));

            $schedule->command('ei:archive-clicks')
                ->dailyAt('03:30')
                ->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/archive-clicks.log'));

            // OAuth housekeeping for the MCP server (Passport). purge drops
            // revoked and expired tokens and codes; the second sweeps client
            // registrations that never went on to obtain a token.
            $schedule->command('passport:purge')
                ->dailyAt('04:00')
                ->timezone('America/Los_Angeles');

            $schedule->command('mcp:prune-oauth-clients')
                ->dailyAt('04:10')
                ->timezone('America/Los_Angeles');

            $schedule->command('model:prune', ['--model' => [\App\Models\McpToolCall::class]])
                ->dailyAt('04:20')
                ->timezone('America/Los_Angeles');

            // Show rows more than a year old move into each running event's
            // compact show history (see FoldShowHistory's docblock). Clear of
            // the ~4am Pacific apt restarts and the ~5:30am auto-reboot.
            $schedule->command('ei:fold-show-history', ['--apply'])
                ->weeklyOn(1, '03:00')
                ->timezone('America/Los_Angeles')
                ->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/fold-show-history.log'));

            // Saved-search "notify me about new events" pilot — see
            // NotifySavedSearchMatchesCommand's own docblock.
            $schedule->command('ei:notify-saved-searches')
                ->twiceDaily(8, 20)
                ->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/saved-search-notifications.log'));
        });
    }
}
