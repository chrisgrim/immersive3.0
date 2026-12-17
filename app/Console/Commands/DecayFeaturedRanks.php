<?php

namespace App\Console\Commands;

use App\Actions\Admin\SetFeaturedRank;
use App\Models\Event;
use App\Scopes\LatestPublishedFirstScope;
use Illuminate\Console\Command;

/**
 * Featured events (config/featured.php) lose one point per decay period.
 * Hourly: reads only the featured rows whose clock is due (a handful, by
 * index), drops each by however many periods have passed with a write
 * conditional on what was read (SetFeaturedRank::decay), and re-syncs the
 * ones that changed into the search index. Writes to the log only when
 * something changed, since it runs into a log file.
 */
class DecayFeaturedRanks extends Command
{
    protected $signature = 'ei:decay-featured
                            {--dry-run : Say what would change without saving anything}';

    protected $description = 'Drop every featured event one rank per elapsed decay period';

    public function handle(SetFeaturedRank $featured): int
    {
        $now = now();

        // Only the ordering scope is dropped: it is noise here, and an
        // unpublished featured event with a running clock still decays. The
        // soft-delete scope stays, so a trashed listing is left as it was.
        $due = Event::withoutGlobalScope(LatestPublishedFirstScope::class)
            ->where('featured_rank', '>', 0)
            ->whereNotNull('featured_decay_at')
            ->where('featured_decay_at', '<=', $now)
            ->orderBy('id')
            ->get();

        if ($due->isEmpty()) {
            return self::SUCCESS;
        }

        $changed = 0;

        foreach ($due as $event) {
            $before = (int) $event->featured_rank;

            if ($this->option('dry-run')) {
                $this->line("Would drop event #{$event->id} ({$event->name}) from rank {$before}");

                continue;
            }

            if ($featured->decay($event, $now)) {
                $changed++;
                $this->line(sprintf('%s event #%d (%s): rank %d -> %d%s',
                    $now->toDateTimeString(), $event->id, $event->name, $before, (int) $event->featured_rank,
                    $event->featured_decay_at ? ', next drop '.$event->featured_decay_at->toDateTimeString() : ', unfeatured'));
            }
        }

        if ($changed > 0) {
            $this->info("Dropped {$changed} featured ".($changed === 1 ? 'event' : 'events').'.');
        }

        return self::SUCCESS;
    }
}
