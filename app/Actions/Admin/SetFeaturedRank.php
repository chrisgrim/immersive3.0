<?php

namespace App\Actions\Admin;

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\User;
use App\Scopes\LatestPublishedFirstScope;
use Carbon\CarbonInterface;

/**
 * An admin's featured rank on an event (config/featured.php), the one place
 * it is written: the arrow on a card (max or 0), the pop-up on the event page
 * (any value), "Approve and Feature" in the queue (max), and the hourly
 * decay (one point per elapsed period). The listing sorts on it first
 * (Event::featuredFirstSort), so every write here also reaches the search
 * index: a save through Scout's observer, the decay's bare update through an
 * explicit syncSearchIndex().
 *
 * The clock (featured_decay_at) only runs while the event is public. A rank
 * set on a listing that is not published yet (embargoed, in review) is kept
 * with no clock, and Event's saved hook starts it the moment the listing is
 * published by whichever path (the embargo publisher, an edit lifting the
 * embargo, an admin status edit), so featuring never burns its two weeks in
 * the dark.
 *
 * The event's timestamps are left alone: featuring is curation, not an edit,
 * and an updated_at bump would move the event in the lists sorted by it
 * (its organizer's other events, the sitemap's lastmod).
 */
class SetFeaturedRank
{
    public const AUDIT_SET = 'event.featured';

    public const AUDIT_DECAY = 'event.feature_decayed';

    public const AUDIT_CLOCK = 'event.feature_clock_started';

    /** The most the column (an unsigned tinyint) can hold. */
    public const COLUMN_MAX = 255;

    /** The rank featuring gives, and the most the API accepts. Never below 1, never above the column's 255. */
    public static function maxRank(): int
    {
        return min(self::COLUMN_MAX, max(1, (int) config('featured.max_rank', 5)));
    }

    /** Days between one point and the next. Never below 1. */
    public static function decayDays(): int
    {
        return max(1, (int) config('featured.decay_days', 3));
    }

    /**
     * Set the rank by hand. On a published event any rank above 0 restarts
     * the clock: the next point drops decayDays() from now. On one not yet
     * public the rank is kept and the clock waits for publication. 0
     * unfeatures and clears the clock.
     *
     * @throws \InvalidArgumentException outside 0..maxRank() (the controller
     *                                   validates first; this is the last guard)
     */
    public function handle(Event $event, int $rank, ?User $by = null): Event
    {
        if ($rank < 0 || $rank > static::maxRank()) {
            throw new \InvalidArgumentException('The featured rank must be between 0 and '.static::maxRank().'.');
        }

        $previous = (int) $event->featured_rank;
        $decayAt = $rank > 0 && $event->status === Event::STATUS_PUBLISHED
            ? now()->addDays(static::decayDays())
            : null;

        $this->write($event, $rank, $decayAt);

        // Published while this copy still read as waiting: its hook ran before
        // the rank was there, so the clock starts here.
        if ($rank > 0 && $decayAt === null && $this->startClock($event)) {
            $decayAt = $event->featured_decay_at;
        }

        AuditLog::record($event, self::AUDIT_SET, $by, [
            'rank' => $rank,
            'previous' => $previous,
            'decay_at' => $decayAt?->toIso8601String(),
        ]);

        return $event;
    }

    /** Feature at the top rank (the arrow, Approve and Feature). */
    public function feature(Event $event, ?User $by = null): Event
    {
        return $this->handle($event, static::maxRank(), $by);
    }

    /**
     * A featured listing has just become public: its clock starts now.
     * Called from Event's saved hook; nothing to do when the event is not
     * featured or the clock is already running.
     *
     * A bare conditional update, as decay() writes: this runs inside the
     * save that published the event, where a second save of the model would
     * write every column of the outer save again and sync its originals
     * before the other saved listeners have read them. And the row, not the
     * copy in hand, decides: an unfeature that landed in between leaves no
     * clock on an unfeatured row, and two publish paths at once (the embargo
     * publisher and an edit lifting the embargo) start it once. A rank set
     * after the publisher read its copy is found the same way.
     */
    public function startClock(Event $event, ?CarbonInterface $now = null): bool
    {
        $decayAt = ($now ?? now())->copy()->addDays(static::decayDays());

        // toBase(): no updated_at, no model events; the rank is unchanged, so
        // the index has nothing to learn. The soft-delete scope stays.
        $changed = Event::withoutGlobalScope(LatestPublishedFirstScope::class)
            ->whereKey($event->getKey())
            ->where('status', Event::STATUS_PUBLISHED)
            ->where('featured_rank', '>', 0)
            ->whereNull('featured_decay_at')
            ->toBase()
            ->update(['featured_decay_at' => $decayAt->format($event->getDateFormat())]);

        if ($changed !== 1) {
            return false;
        }

        $rank = (int) Event::withoutGlobalScopes()->whereKey($event->getKey())->value('featured_rank');
        $event->forceFill(['featured_rank' => $rank, 'featured_decay_at' => $decayAt]);
        $event->syncOriginalAttributes(['featured_rank', 'featured_decay_at']);

        AuditLog::record($event, self::AUDIT_CLOCK, null, [
            'rank' => $rank,
            'decay_at' => $decayAt->toIso8601String(),
        ]);

        return true;
    }

    /**
     * The scheduled drop (ei:decay-featured): one point per decay period
     * that has passed since the clock was due, catching up if the command
     * missed some, and the clock moved on by the same number of periods so
     * it keeps the rhythm the admin's click started. Nothing happens, and
     * false comes back, while the event is unfeatured or not yet due.
     *
     * The write is conditional on the rank and clock still being what was
     * read: an admin's click that lands in between (a re-feature, a drop to
     * 3) wins, and this run leaves the row alone for the next hour's run.
     * The index is synced only when the row did change.
     */
    public function decay(Event $event, ?CarbonInterface $now = null): bool
    {
        $now ??= now();
        $rank = (int) $event->featured_rank;
        $dueAt = $event->featured_decay_at;

        if ($rank <= 0 || $dueAt === null || $dueAt->greaterThan($now)) {
            return false;
        }

        $period = static::decayDays() * 86400;
        $periods = 1 + intdiv(max(0, $now->getTimestamp() - $dueAt->getTimestamp()), $period);
        $next = max(0, $rank - $periods);
        $nextDueAt = $next > 0 ? $dueAt->copy()->addSeconds($periods * $period) : null;

        // toBase(): no updated_at, no model events. The soft-delete scope
        // stays, so a trashed listing is never written.
        $changed = Event::withoutGlobalScope(LatestPublishedFirstScope::class)
            ->whereKey($event->getKey())
            ->where('featured_rank', $rank)
            ->where('featured_decay_at', $dueAt->format($event->getDateFormat()))
            ->toBase()
            ->update([
                'featured_rank' => $next,
                'featured_decay_at' => $nextDueAt?->format($event->getDateFormat()),
            ]);

        if ($changed !== 1) {
            return false;
        }

        $event->forceFill(['featured_rank' => $next, 'featured_decay_at' => $nextDueAt])->syncOriginal();
        $event->syncSearchIndex();

        AuditLog::record($event, self::AUDIT_DECAY, null, [
            'rank' => $next,
            'previous' => $rank,
            'decay_at' => $nextDueAt?->toIso8601String(),
        ]);

        return true;
    }

    /** The columns are not fillable on purpose: nothing but this class sets them. */
    private function write(Event $event, int $rank, ?CarbonInterface $decayAt): void
    {
        $timestamps = $event->timestamps;
        $event->timestamps = false;

        try {
            $event->forceFill([
                'featured_rank' => $rank,
                'featured_decay_at' => $decayAt,
            ])->save();
        } finally {
            $event->timestamps = $timestamps;
        }
    }
}
