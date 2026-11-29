<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Models\ProjectLinkRequest;
use App\Services\AdminSubmissionNotifier;
use Illuminate\Console\Command;

/**
 * A link request left unanswered for 72 hours goes to the moderators, once.
 * The clock is submitted_at, not created_at: an unsubmitted duplicate has none,
 * and one sent back to its organizer is not waiting on anyone.
 */
class EscalateLinkRequests extends Command
{
    protected $signature = 'ei:escalate-link-requests';

    protected $description = 'Send link requests unanswered for 72 hours to the moderators';

    public function handle(AdminSubmissionNotifier $notifier): int
    {
        $escalated = 0;

        ProjectLinkRequest::pending()
            ->whereNull('escalated_at')
            ->where('submitted_at', '<=', now()->subHours(ProjectLinkRequest::ESCALATE_AFTER_HOURS))
            // Live listings only: one in review is in the moderators' own queue,
            // and its clock starts again when it goes live.
            ->whereHas('event', fn ($q) => $q->whereIn('status', Event::LIVE_STATUSES))
            // Nor one waiting on a tour's first stop that is not published yet
            // (embargoed included): nothing can be decided before. A turned-down
            // one does escalate.
            ->whereDoesntHave('sourceEvent', fn ($s) => $s->whereNull('project_id')->whereNotIn('status', [Event::STATUS_PUBLISHED, Event::STATUS_REJECTED]))
            // Nor a stop a moderator already confirmed, still waiting for its
            // first stop to be published (embargoed, or itself waiting on another).
            ->whereNot(fn ($q) => $q->whereNotNull('waiting_confirmed_at')
                ->whereHas('sourceEvent', fn ($s) => $s->whereNull('project_id')->where('status', '!=', Event::STATUS_REJECTED)->where(fn ($s) => $s->where('status', Event::STATUS_EMBARGOED)
                    ->orWhereHas('linkRequests', fn ($r) => $r->pending()->whereNotNull('waiting_confirmed_at')))))
            ->with(['event.organizer', 'project', 'sourceEvent'])
            ->chunkById(100, function ($requests) use ($notifier, &$escalated) {
                foreach ($requests as $request) {
                    // Marked first, and only by the run that wins it: once.
                    $won = ProjectLinkRequest::whereKey($request->id)->whereNull('escalated_at')->update(['escalated_at' => now()]);

                    if ($won) {
                        $notifier->linkRequestEscalated($request);
                        $escalated++;
                    }
                }
            });

        $this->info("Escalated {$escalated} link request(s).");

        return self::SUCCESS;
    }
}
