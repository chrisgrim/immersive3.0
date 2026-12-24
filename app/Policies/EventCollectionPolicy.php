<?php

namespace App\Policies;

use App\Models\EventCollection;
use App\Models\Organizer;
use App\Models\User;

/**
 * Festival pages are by invitation: an admin makes one (published at once),
 * or the team of an organizer an admin invited through the MCP tool
 * allow-festivals makes one, which waits for a moderator. Moderator branches
 * key on User::isModerator()/isAdmin(), never on type.
 *
 * Collections (/series/...) are admins' alone, every ability here: no
 * moderator, no team (Chris, 2026-12-23).
 */
class EventCollectionPolicy
{
    /** Adding a festival: admins, and anyone on an organizer that was invited. A collection: admins. */
    public function create(User $user, string $kind = EventCollection::KIND_FESTIVAL): bool
    {
        if ($kind !== EventCollection::KIND_FESTIVAL) {
            return $user->isAdmin();
        }

        return $user->isAdmin() || Organizer::belongingTo($user)->where('can_create_festivals', true)->exists();
    }

    /** Its address and who keeps it (the editor's admin-only settings): admins only. */
    public function update(User $user, EventCollection $collection): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, EventCollection $collection): bool
    {
        return $user->isAdmin();
    }

    /** Approving or sending back a page in the queue: moderators and admins, as for venues. */
    public function approve(User $user, EventCollection $collection): bool
    {
        return $collection->isCollection() ? $user->isAdmin() : $user->isModerator();
    }

    /** The page itself (words, photo, editions, shows): the keeper's team, or staff; a collection's, admins. */
    public function edit(User $user, EventCollection $collection): bool
    {
        if ($collection->isCollection()) {
            return $user->isAdmin();
        }

        if ($user->isModerator()) {
            return true;
        }

        return $collection->isKeptBy($user);
    }
}
