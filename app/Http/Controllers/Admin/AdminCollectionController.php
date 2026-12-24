<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\Comments;
use App\Models\AuditLog;
use App\Models\CollectionEdition;
use App\Models\EventCollection;
use App\Models\Messaging\Message;
use App\Models\User;
use App\Support\PhotoGallery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Approval Queue > Festivals: the pages invited teams added, waiting for a
 * look (status r), as venues wait. Approve opens the page (once a published
 * show is in it); Reject sends it back with a reason, messaged to whoever
 * runs the team that keeps it, as a venue's team is told. Making a page and
 * its admin-only settings live on the Festivals page and the editor
 * (HostCollectionController).
 */
class AdminCollectionController extends Controller
{
    /** Newest first, 20 a page. */
    public function getPending()
    {
        return EventCollection::pending()
            ->with('editor:id,name,slug')
            ->withCount('editions')
            ->latest()
            ->paginate(20)
            ->through(fn (EventCollection $collection) => $this->present($collection));
    }

    /** One festival for the review screen: the page as its keeper has it so far, and who sent it. */
    public function show(EventCollection $collection)
    {
        // Collections are admins' alone and never wait here (EventCollectionPolicy::approve).
        $this->authorize('approve', $collection);

        $collection->load(['editor.owner', 'editions.events' => fn ($query) => $query->select('events.id', 'events.name', 'events.status')]);
        $creator = $collection->created_by ? User::find($collection->created_by) : null;

        return response()->json([
            ...$this->present($collection),
            'intro' => $collection->intro,
            'image' => $collection->largeImagePath,
            'photos' => PhotoGallery::present($collection),
            'created_at' => $collection->created_at?->toIso8601String(),
            'kept_by' => $collection->editor ? [
                'organizer' => $collection->editor->only(['name', 'slug']),
                'user' => $collection->editor->owner?->only(['name', 'email']),
            ] : null,
            'created_by' => $creator?->only(['name', 'email']),
            'editions' => $collection->editions->map(fn (CollectionEdition $edition) => [
                'id' => $edition->id,
                'name' => $edition->name,
                'dates' => $edition->datesLine(),
                'current' => $edition->id === $collection->current_edition_id,
                'shows' => $edition->events->count(),
                'published_shows' => $edition->events->where('status', 'p')->count(),
            ])->values(),
        ]);
    }

    /** Approved: the page opens once a published show is in it. A page sent back can be approved too. */
    public function approve(Request $request, EventCollection $collection)
    {
        $this->authorize('approve', $collection);

        DB::transaction(function () use ($collection) {
            // Under a lock on the row, so Approve and Reject never cross.
            $locked = EventCollection::whereKey($collection->id)->lockForUpdate()->first();
            abort_if(! $locked, 404);
            abort_if($locked->status === EventCollection::STATUS_PUBLISHED, 422, 'This festival is already approved.');
            $locked->update(['status' => EventCollection::STATUS_PUBLISHED]);
        });
        $collection->refresh();

        AuditLog::record($collection, 'collection.approved', $request->user());

        $this->tellKeeper($collection, "Your festival page {$collection->name} has been approved! It opens to visitors once a published show is in one of its editions.", 'approved');

        return response()->json(['message' => 'Festival approved', 'collection' => $this->present($collection->load('editor:id,name,slug')->loadCount('editions'))]);
    }

    /** Sent back with a reason, told to whoever runs the team that keeps it. Its keeper can send it again. */
    public function reject(Request $request, EventCollection $collection)
    {
        $this->authorize('approve', $collection);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        DB::transaction(function () use ($collection) {
            $locked = EventCollection::whereKey($collection->id)->lockForUpdate()->first();
            abort_if(! $locked, 404);
            abort_if($locked->status === EventCollection::STATUS_PUBLISHED, 422, 'This festival is already approved. Ask an admin to take it down instead.');
            $locked->update(['status' => EventCollection::STATUS_REJECTED]);
        });
        $collection->refresh();

        // The reason lives here and in the owner's message; no column holds it (see rejectionReason()).
        AuditLog::record($collection, 'collection.rejected', $request->user(), ['reason' => $validated['reason']]);

        $this->tellKeeper($collection, "We've reviewed your festival page {$collection->name} and have some feedback that needs to be addressed.\n\nReason: {$validated['reason']}\n\nOnce it is changed, send it for review again from your Festivals page.", 'rejected');

        return response()->json(['message' => 'Festival sent back', 'collection' => $this->present($collection->load('editor:id,name,slug')->loadCount('editions'))]);
    }

    /**
     * As a venue's team is told: an in-app message to whoever runs the team
     * that keeps the page (the thread is on the organizer, which has an
     * owner; a collection has none), and an email, unless the moderator
     * acting is that owner, or nobody keeps the page.
     */
    private function tellKeeper(EventCollection $collection, string $text, string $type): void
    {
        $team = $collection->editor;

        if (! $team || ! $team->user_id || (int) $team->user_id === (int) auth()->id()) {
            return;
        }

        Message::notification($team, $text, $team->slug);

        if ($owner = $team->owner) {
            // Queued: the status has already changed, so a mail-server hiccup must
            // not turn the moderator's click into an error.
            Mail::to($owner)->queue(new Comments($team, $text, $type));
        }
    }

    /** @return array<string, mixed> */
    private function present(EventCollection $collection): array
    {
        return [
            'id' => $collection->id,
            'kind' => $collection->kind,
            'status' => $collection->status,
            'name' => $collection->name,
            'slug' => $collection->slug,
            'thumbImagePath' => $collection->thumbImagePath,
            'largeImagePath' => $collection->largeImagePath,
            'public_url' => $collection->publicPath(),
            'edit_url' => $collection->editPath(),
            'editions_count' => $collection->editions_count ?? $collection->editions()->count(),
            'editor' => $collection->editor?->only(['id', 'name', 'slug']),
        ];
    }
}
