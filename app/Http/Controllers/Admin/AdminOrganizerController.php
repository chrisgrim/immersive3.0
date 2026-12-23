<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Admin\ModerateSubmission;
use App\Http\Controllers\Controller;
use App\Mail\Comments;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventCollection;
use App\Models\Messaging\Message;
use App\Models\Organizer;
use App\Models\Project;
use App\Models\SlugRedirect;
use App\Models\User;
use App\Support\Validation\OrganizerRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class AdminOrganizerController extends Controller
{
    public function index(Request $request)
    {
        $query = Organizer::query()
            ->with(['owner', 'users'])
            ->withCount('events')
            ->when($request->search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('id', 'like', "%{$search}%");
                });
            })
            ->when($request->sort, function ($query, $sort) {
                switch ($sort) {
                    case 'oldest':
                        $query->oldest();
                        break;
                    case 'newest':
                    default:
                        $query->latest();
                        break;
                }
            }, function ($query) {
                $query->latest(); // Default sort
            });

        return $query->paginate(20);
    }

    public function update(Request $request, Organizer $organizer)
    {
        switch ($request->action) {
            case 'add_member':
                $organizer->users()->syncWithoutDetaching([$request->user_id => ['role' => 'moderator']]);

                // Update user's current_team_id if they don't have one set
                $user = User::find($request->user_id);
                if ($user && is_null($user->current_team_id)) {
                    $user->update(['current_team_id' => $organizer->id]);
                }
                break;

            case 'remove_member':
                $user = User::find($request->user_id);

                // The owner (organizers.user_id) keeps edit access through
                // ownsOrganization() whether or not they are in organizer_user,
                // so detaching the pivot alone looked like a removal while
                // leaving them in full control. Make the admin hand ownership
                // to someone else first.
                if ($user && $user->ownsOrganization($organizer)) {
                    return response()->json([
                        'message' => "{$user->name} is this organizer's owner. Change the owner to someone else first, then remove them.",
                    ], 422);
                }

                // Check if this organizer is the user's current team
                if ($user && $user->current_team_id == $organizer->id) {
                    // Find another organization this user owns or belongs to
                    $otherOrganizer = $user->teams()
                        ->where('organizers.id', '!=', $organizer->id)
                        ->first()
                        ?? $user->organizers()
                            ->where('id', '!=', $organizer->id)
                            ->first();

                    if ($otherOrganizer) {
                        // Set current_team_id to another organization
                        $user->update(['current_team_id' => $otherOrganizer->id]);
                    } else {
                        // No other organizations, set to NULL
                        $user->update(['current_team_id' => null]);
                    }
                }

                $organizer->users()->detach($request->user_id);
                break;

            case 'update_owner':
                $newOwner = User::findOrFail($request->user_id);
                $previousOwnerId = $organizer->user_id;

                DB::transaction(function () use ($organizer, $newOwner, $previousOwnerId) {
                    $organizer->update(['user_id' => $newOwner->id]);

                    // Explicit rather than left to the saved hook, which only
                    // runs when user_id changes: re-picking the same owner
                    // should still repair a missing membership.
                    $organizer->ensureOwnerMembership();
                    // The old owner, if still a member, stays on as a regular
                    // member (remove_member can take them off entirely).
                    if ($previousOwnerId && $previousOwnerId != $newOwner->id) {
                        $organizer->users()->updateExistingPivot($previousOwnerId, ['role' => 'moderator']);
                    }

                    if (is_null($newOwner->current_team_id)) {
                        $newOwner->update(['current_team_id' => $organizer->id]);
                    }
                });
                break;

            default:
                $validated = $request->validate([
                    'name' => ['sometimes', 'required', 'string', 'max:255'],
                    'email' => ['sometimes', 'required', 'email'],
                ]);

                $organizer->update($validated);
        }

        return $organizer->fresh(['owner', 'users']);
    }

    /**
     * A bare organizer: a name, so a project has a maker to point at when the
     * company that made the show is not on EI yet. Public straight away, with
     * no review notice. The moderator's staff ownership is what
     * Organizer::isClaimable reads, so the company can claim it later; it
     * bypasses CreateOrganizerAction, which would move their current team.
     */
    public function storeBare(Request $request)
    {
        $validated = $request->validate(['name' => OrganizerRules::name()]);

        $organizer = Organizer::create([
            'name' => $validated['name'],
            'description' => '',
            'status' => 'p',
            'user_id' => $request->user()->id,
        ]);

        AuditLog::record($organizer, 'organizer.bare_created', $request->user());

        return response()->json(['organizer' => $organizer->only(['id', 'name', 'slug', 'status'])], 201);
    }

    public function destroy(Organizer $organizer)
    {
        $organizer->deleteOrganizer($organizer);

        return response()->json(['message' => 'Organizer deleted successfully']);
    }

    /**
     * Move all events from this organizer to another. Optionally swap slugs
     * (destination takes the source's clean slug; source gets renamed with an
     * "-old" suffix). Used by admins to clean up duplicate organizer entries
     * (e.g. real venue creates their own org and we want to consolidate).
     *
     * The source organizer is NOT deleted — admin can delete manually after
     * reviewing the result.
     */
    public function moveEvents(Request $request, Organizer $organizer)
    {
        $validated = $request->validate([
            'destination_organizer_id' => 'required|integer|exists:organizers,id',
            'swap_slug' => 'sometimes|boolean',
        ]);

        if ((int) $validated['destination_organizer_id'] === $organizer->id) {
            return response()->json([
                'message' => 'Source and destination organizers must be different.',
            ], 422);
        }

        $destination = Organizer::findOrFail($validated['destination_organizer_id']);
        $sourceSlug = $organizer->slug;
        $movedCount = 0;

        DB::transaction(function () use ($organizer, $destination, $validated, $sourceSlug, &$movedCount) {
            // Move events. Includes soft-deleted in case admin wants those moved too.
            $movedCount = Event::withTrashed()
                ->where('organizer_id', $organizer->id)
                ->update(['organizer_id' => $destination->id]);

            // Its projects go with its listings: a project is never left
            // without a company.
            Project::withTrashed()->where('organizer_id', $organizer->id)->update(['organizer_id' => $destination->id]);
            Project::withTrashed()->where('editor_organizer_id', $organizer->id)->update(['editor_organizer_id' => $destination->id]);

            // And the festival pages it keeps: the merged company's team
            // goes on editing them. Deleted ones too, so a restore is whole.
            EventCollection::withTrashed()->where('editor_organizer_id', $organizer->id)->update(['editor_organizer_id' => $destination->id]);

            if (! empty($validated['swap_slug'])) {
                // Source becomes "{slug}-old" (or "-old-2", "-old-3", ... if taken).
                // Then destination takes the source's original clean slug.
                $destinationSlug = $destination->slug;
                $organizer->update(['slug' => $this->generateOldSlug($sourceSlug)]);
                $destination->update(['slug' => $sourceSlug]);

                // The destination's old address follows it. The source's old
                // one is the destination's live address now, so it has no row.
                SlugRedirect::remember('organizers/'.$destinationSlug, $destination);
                SlugRedirect::where('path', 'organizers/'.$sourceSlug)->delete();
            }
        });

        // Notify the source organizer's owner — they need to know events moved.
        if ($organizer->user && auth()->id() !== $organizer->user->id) {
            $body = Message::MESSAGES['EVENTS_MOVED'].
                " {$movedCount} event(s) were moved from \"{$organizer->name}\" to \"{$destination->name}\".";

            try {
                Message::notification($organizer->fresh(), $body, $destination->fresh()->slug);
                Mail::to($organizer->user)->queue(new Comments($organizer->fresh(), $body, 'events_moved'));
            } catch (\Exception $e) {
                \Log::warning('Events-moved notification failed: '.$e->getMessage());
            }
        }

        // Reload with eager-loads + fresh events_count so the admin table
        // can swap rows in place without a pagination refresh.
        $freshSource = Organizer::with(['owner', 'users'])->withCount('events')->find($organizer->id);
        $freshDestination = Organizer::with(['owner', 'users'])->withCount('events')->find($destination->id);

        return response()->json([
            'message' => "Moved {$movedCount} event(s).",
            'moved_count' => $movedCount,
            'source' => $freshSource,
            'destination' => $freshDestination,
        ]);
    }

    /**
     * Find the next available "{slug}-old" variant. Tries `-old`, then
     * `-old-2`, `-old-3`, etc. until one is unused.
     */
    protected function generateOldSlug(string $cleanSlug): string
    {
        $candidate = $cleanSlug.'-old';
        $i = 2;
        while (Organizer::slugExists($candidate)) {
            $candidate = $cleanSlug.'-old-'.$i;
            $i++;
            if ($i > 100) {
                // Safety valve — exceptional case, fall back to timestamped.
                return $cleanSlug.'-old-'.now()->timestamp;
            }
        }

        return $candidate;
    }

    public function getPending()
    {
        return Organizer::where('status', 'r')
            ->with(['owner', 'images'])
            ->latest()
            ->paginate(20);
    }

    public function show(Organizer $organizer)
    {
        return $organizer->load([
            'owner',
            'images',
            'users',
        ]);
    }

    /**
     * List events for an organizer — used by the admin "Events" modal.
     * Returns a slim payload (id, name, slug, status, thumbImagePath) sorted
     * most-recently-updated first.
     */
    public function events(Organizer $organizer)
    {
        return $organizer->events()
            ->select(['id', 'name', 'slug', 'status', 'thumbImagePath', 'largeImagePath', 'updated_at'])
            ->orderByDesc('updated_at')
            ->get();
    }

    public function approve(Organizer $organizer)
    {
        // Under the same lock as Remove, so a removed one is never "approved".
        DB::transaction(function () use ($organizer) {
            $locked = Organizer::whereKey($organizer->id)->lockForUpdate()->first();
            abort_if(! $locked, 404);
            $locked->update(['status' => 'p']);
        });
        $organizer->refresh();

        $message = Message::MESSAGES['ORGANIZER_APPROVED'];
        app(ModerateSubmission::class)->notifyOwner($organizer, $organizer->user, $message, $message, 'approved');

        return response()->json(['message' => 'Organizer approved successfully']);
    }

    public function reject(Request $request, Organizer $organizer)
    {
        $validated = $request->validate(ModerateSubmission::REASON_RULES);

        // A removed one is gone: no question about it (same lock as Remove).
        DB::transaction(fn () => abort_if(! Organizer::whereKey($organizer->id)->lockForUpdate()->exists(), 404));

        // Shown to moderators as "Ask a question": many organizers are sent
        // back because nobody can tell whether the company is real yet.
        app(ModerateSubmission::class)
            ->askQuestion($organizer, $organizer->user, $validated['reason'], 'organization', Message::MESSAGES['ORGANIZER_QUESTION']);

        return response()->json([
            'message' => 'Question sent to the organizer',
            'organizer' => $organizer->fresh(),
        ]);
    }

    /**
     * Remove an organizer that was sent in but should not be on EI (junk, spam,
     * not a real company): deleted for good with its own listings, and whoever
     * sent it in is told why. Only one waiting for review, and never one with a
     * live listing or a show run (those are real: Manage > Organizers instead).
     */
    public function remove(Request $request, Organizer $organizer)
    {
        $validated = $request->validate(ModerateSubmission::REASON_RULES);

        $owner = $organizer->user;
        $images = DB::transaction(function () use ($request, $organizer, $validated) {
            // Under a lock on the row, so an approval crossing this one wins.
            $locked = Organizer::whereKey($organizer->id)->lockForUpdate()->first();
            abort_unless($locked?->status === 'r', 422, 'Only an organizer waiting for review can be removed.');
            // Its events locked too, so one published while this runs waits, and is seen.
            abort_if(
                Event::withoutGlobalScopes()->where('organizer_id', $organizer->id)->whereNull('deleted_at')
                    ->lockForUpdate()->get(['id', 'status'])->contains(fn ($event) => in_array($event->status, ['p', 'e'], true)),
                422,
                'This organizer has a live event. Remove it from Manage > Organizers instead.'
            );
            abort_if($organizer->holdsProjects(), 422, 'This organizer still makes or keeps a show run. Reassign it first.');
            abort_if($organizer->holdsFestivals(), 422, Organizer::HOLDS_FESTIVAL);

            $organizer->nameChangeRequests()->where('status', 'pending')->update(['status' => 'withdrawn']);
            AuditLog::record($organizer, 'organizer.removed', $request->user(), ['reason' => $validated['reason']]);
            $images = $organizer->images()->get();
            $organizer->images()->delete();
            $organizer->deleteOrganizer($organizer);

            return $images;
        });

        // Picture files only once the rows are gone for good.
        foreach ($images as $image) {
            try {
                \App\Services\ImageHandler::deleteImage($image);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $reason = $validated['reason'];
        // It is gone already: a failed message must not look like a failed removal.
        try {
            app(ModerateSubmission::class)->notifyOwner(
                $organizer,
                $owner,
                "We've reviewed your organization {$organizer->name} and it was not added to Everything Immersive.\n\nReason: {$reason}",
                Message::MESSAGES['ORGANIZER_REMOVED']."\n\nReason: {$reason}",
                'rejected',
            );
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['message' => 'Organizer removed.']);
    }
}
