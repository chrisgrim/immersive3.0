<?php

namespace App\Actions\Projects;

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Project;
use App\Models\ProjectLinkRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * A listing asks to join a show: an existing project, or a standalone listing
 * (approval then makes the project). A listing has one pending request at a
 * time; asking again replaces it. LinkEventToProject decides them.
 */
class RequestLink
{
    public const UNAVAILABLE = 'That show is not available.';

    public function handle(Event $event, Project|Event $target, User $actor, ?string $note = null): ProjectLinkRequest
    {
        Gate::forUser($actor)->authorize('requestLink', $event);

        if ($event->isLinked()) {
            $this->refuse('This listing is already part of a show run.');
        }

        if ($target instanceof Event && $target->is($event)) {
            $this->refuse('A listing cannot join itself.');
        }

        // One answer, so asking confirms nothing about an unannounced show.
        if (! $this->mayKnowAbout($target, $actor)) {
            $this->refuse(self::UNAVAILABLE);
        }

        // What it stands for must be one the actor may name too.
        $resolved = $this->whatItJoins($target);
        $target = $resolved === $target || $this->mayKnowAbout($resolved, $actor) ? $resolved : $target;

        if ($target instanceof Event && $target->is($event)) {
            $this->refuse('A listing cannot join itself.');
        }

        if ($target instanceof Event && $this->waitsOn($target, $event)) {
            $this->refuse('That listing is already asking to join this one. Approving either one links them.');
        }

        return $this->open($event, $target, $actor->id, $note, $actor);
    }

    /** Published, or live and the actor's own: nothing else can be named by asking to join it. */
    private function mayKnowAbout(Project|Event $target, User $actor): bool
    {
        if ($target->trashed()) {
            return false;
        }

        if ($target instanceof Project) {
            return Project::whereKey($target->id)->visibleTo($actor)->exists();
        }

        if (in_array($target->status, Event::LIVE_STATUSES, true)) {
            return $target->status === Event::STATUS_PUBLISHED || $actor->can('manage', $target);
        }

        // Not live yet: the first stop of a tour, still a draft or in review.
        // Only its own team can name it, and the link waits until it is
        // approved too (LinkEventToProject::joinWaiting).
        return $target->isUpcoming() && ! $target->isHeldFrom($actor) && $actor->can('manage', $target);
    }

    /**
     * A listing that is not live and is itself asking to join a show stands
     * for what it asks to join: every stop of a tour then waits on the same
     * first one, whichever stop it was copied from or named. Followed until a
     * show, a live listing or one that asks for nothing; a turned-down or
     * deleted listing, or a loop, stops it where it was.
     */
    private function whatItJoins(Project|Event $target): Project|Event
    {
        $seen = [];

        while ($target instanceof Event && ! $target->isLinked() && $target->isUpcoming() && ! isset($seen[$target->id]) && count($seen) < 10) {
            $seen[$target->id] = true;
            $request = $target->pendingLinkRequest();

            $next = match (true) {
                $request?->project_id !== null => Project::find($request->project_id),
                $request?->source_event_id !== null => Event::find($request->source_event_id),
                default => null,
            };

            if ($next === null || ($next instanceof Event && ! $next->isUpcoming() && ! in_array($next->status, Event::LIVE_STATUSES, true))) {
                break;
            }

            $target = $next;
        }

        return $target;
    }

    /** Whether $from, through the listings it asks to join (live or not), reaches $event: a loop. */
    private function waitsOn(Event $from, Event $event): bool
    {
        $seen = [];
        $id = $from->id;

        while ($id !== null && ! isset($seen[$id]) && count($seen) < 100) {
            if ($id === $event->id) {
                return true;
            }

            $seen[$id] = true;
            $id = ProjectLinkRequest::pending()->where('event_id', $id)->latest('id')->value('source_event_id');
        }

        return $id !== null && ! isset($seen[$id]);
    }

    /**
     * What Event::duplicate() asks for on its copy: the source's show if it
     * has one, otherwise the published source itself, or a draft or listing
     * in review (the next stop of a tour whose first is not approved yet: it
     * joins once both are). A copy of anything else asks for nothing. It
     * survives renames, and the copy's team can remove it.
     */
    public function forDuplicate(Event $copy, Event $source, ?int $requestedBy): ?ProjectLinkRequest
    {
        $target = match (true) {
            $source->project !== null => $source->project,
            $source->status === Event::STATUS_PUBLISHED => $source,
            $source->isUpcoming() && ! $source->trashed() && ! $source->held_for_staff => $this->whatItJoins($source),
            default => null,
        };

        // Another company's listing it was filed under stays the moderators' call: ask for the source itself.
        if ($target instanceof Event && ($target->organizer_id !== $source->organizer_id || $target->held_for_staff || $target->trashed())) {
            $target = $source;
        }

        // A show it was filed under that the copy's team cannot see stays unnamed.
        $asker = $requestedBy ? User::find($requestedBy) : null;
        if ($target instanceof Project && $source->project === null
            && ! ($asker && Project::whereKey($target->id)->visibleTo($asker)->exists())) {
            $target = $source;
        }

        return $target ? $this->open($copy, $target, $requestedBy) : null;
    }

    /** The listing's team takes its request back. */
    public function withdraw(Event $event, User $actor): void
    {
        Gate::forUser($actor)->authorize('requestLink', $event);

        DB::transaction(function () use ($event, $actor) {
            foreach (ProjectLinkRequest::pending()->where('event_id', $event->id)->lockForUpdate()->get() as $request) {
                $request->update(['status' => ProjectLinkRequest::WITHDRAWN]);
                AuditLog::record($request, 'link_request.withdrawn', $actor, ['event_id' => $event->id]);
            }
        });
    }

    private function open(Event $event, Project|Event $target, ?int $requestedBy, ?string $note = null, ?User $actor = null): ProjectLinkRequest
    {
        return DB::transaction(function () use ($event, $target, $requestedBy, $note, $actor) {
            // Serialises a double click: the second replaces the first.
            Event::withTrashed()->whereKey($event->id)->reorder()->lockForUpdate()->first();

            // A linked source means its show.
            $project = $target instanceof Project ? $target : $target->project;

            $previous = ProjectLinkRequest::pending()->where('event_id', $event->id);
            $leaving = (clone $previous)->whereNotNull('project_id')->where('project_id', '!=', $project?->id ?? 0)->pluck('project_id');
            $previous->update(['status' => ProjectLinkRequest::WITHDRAWN]);

            // Switched to another show: the one it leaves may be a start nothing came of.
            foreach ($leaving->unique() as $projectId) {
                DB::afterCommit(fn () => app(DissolveProject::class)->afterRequestEnded($projectId, $actor ?? auth()->user()));
            }

            $request = ProjectLinkRequest::create([
                'event_id' => $event->id,
                'project_id' => $project?->id,
                'source_event_id' => $project ? null : $target->id,
                'requested_by' => $requestedBy,
                'status' => ProjectLinkRequest::PENDING,
                // Not live yet: the clock starts when it goes live (Event's saved hook).
                'submitted_at' => $this->isLive($event) ? now() : null,
                'note' => $note,
            ]);

            AuditLog::record($request, 'link_request.created', $actor ?? ($requestedBy ? User::find($requestedBy) : null), [
                'event_id' => $event->id,
                'project_id' => $project?->id,
                'source_event_id' => $request->source_event_id,
            ]);

            // Not live yet: the keeper hears when it goes live (Event's saved hook).
            if ($request->submitted_at !== null) {
                app(TellKeeper::class)->requestWaiting($request);
            }

            return $request;
        });
    }

    private function isLive(Event $event): bool
    {
        return in_array($event->status, Event::LIVE_STATUSES, true);
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['project' => $message]);
    }
}
