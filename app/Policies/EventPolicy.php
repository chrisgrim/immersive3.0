<?php

namespace App\Policies;

use App\Models\Event;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Route;

class EventPolicy
{
    use HandlesAuthorization;

    /**
     * Determine if the user can access hosting features.
     */
    public function host(User $user): bool
    {
        // If user is a moderator, they can always access hosting features
        if ($user->isModerator()) {
            return true;
        }

        // If user doesn't belong to any teams, simply return false
        // to deny access without throwing an exception
        if (! $user->teams()->exists()) {
            // Log the occurrence with more detailed information
            \Log::info('User without teams attempted to access hosting features', [
                'user_id' => $user->id,
                'url' => Request::fullUrl(),
                'route' => Route::currentRouteName(),
                'method' => Request::method(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * Determine if the user can manage the event.
     */
    public function manage(User $user, Event $event): bool
    {
        if ($event->isHeldFrom($user)) {
            return false;
        }

        // An event whose organizer row is gone belongs to nobody but a moderator.
        $organizer = $event->organizer;

        return ($organizer !== null && $user->belongsToOrganization($organizer))
            || $user->isModerator();
    }

    /**
     * Whether the user may ask for this listing to join a show, or take back
     * the request a duplicate made. Open to a listing past its edit lock; a
     * held draft stays out of reach, as with manage.
     */
    public function requestLink(User $user, Event $event): bool
    {
        return ! $event->trashed() && $this->manage($user, $event);
    }

    /**
     * Determine if the user can moderate events.
     */
    public function moderate(User $user): bool
    {
        return $user->isAdmin() || $user->isModerator();
    }

    /**
     * Set an event's featured rank on What's New (the up arrow, the event page's
     * pop-up, Approve and Feature). Admins only: curation is the publisher's
     * call, not a moderator's. Credential-aware through isAdmin(), so an
     * assistant token needs moderator powers too.
     */
    public function feature(User $user, Event $event): bool
    {
        return $user->isAdmin();
    }

    /**
     * Determine if the user can duplicate the event.
     */
    public function duplicate(User $user, Event $event): bool
    {
        // A draft held for staff (the AI crawler's) is not its team's to copy yet.
        if ($event->isHeldFrom($user)) {
            return false;
        }

        return $user->belongsToOrganization($event->organizer) ||
               $user->isModerator() ||
               $user->isAdmin();
    }

    /**
     * Determine if the user can view click statistics for the event.
     */
    public function viewClickStats(User $user, Event $event): bool
    {
        return $user->belongsToOrganization($event->organizer) ||
               $user->isModerator() ||
               $user->isAdmin();
    }
}
