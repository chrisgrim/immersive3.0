<?php

namespace App\Policies;

use App\Models\EventCollection;
use App\Models\User;

/**
 * Festival pages are invite only: admins make them and hand them to an
 * organizer, whose team then keeps the page. Moderator branches key on
 * User::isModerator()/isAdmin(), never on type.
 */
class EventCollectionPolicy
{
    /** Making one, deleting one, and choosing who keeps it or its address: admins only. */
    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, EventCollection $collection): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, EventCollection $collection): bool
    {
        return $user->isAdmin();
    }

    /** The page itself (words, photo, editions, shows): the keeper's team, or staff. */
    public function edit(User $user, EventCollection $collection): bool
    {
        if ($user->isModerator()) {
            return true;
        }

        $editor = $collection->editor;

        return $editor !== null && $user->belongsToOrganization($editor);
    }
}
