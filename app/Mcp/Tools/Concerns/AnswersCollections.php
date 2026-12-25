<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\CollectionEdition;
use App\Models\Event;
use App\Models\EventCollection;
use App\Models\User;
use App\Support\Projects\RunRow;

/** Shared by the tools for festival and collection pages: finding one, and what they answer with. */
trait AnswersCollections
{
    protected const ADMINS_MAKE_COLLECTIONS = 'Collections are for Everything Immersive admins only, and need a connection with moderator powers (the API key option, or "Include moderator powers" on the consent screen).';

    // One message whether the slug is unknown or the page is someone else's.
    protected const NO_SUCH_PAGE = 'No festival or collection with that slug that you can edit. Slugs come from list-collections. A collection needs an admin account on a connection with moderator powers.';

    protected function editable(User $user, string $slug): ?EventCollection
    {
        $collection = EventCollection::where('slug', $slug)->first();

        return $collection && $user->can('edit', $collection) ? $collection : null;
    }

    /** @return array<string, mixed> */
    protected function pageRow(EventCollection $collection): array
    {
        return [
            'slug' => $collection->slug,
            'kind' => $collection->kind,
            'name' => $collection->name,
            'url' => url($collection->publicPath()),
            'edit_url' => url($collection->editPath()),
            'organizer' => $collection->editor?->only(['id', 'name', 'slug']),
            'open_to_visitors' => $collection->rowIsPublic(),
            'status' => match ($collection->status) {
                EventCollection::STATUS_REVIEW => 'waiting for a moderator to approve it',
                EventCollection::STATUS_REJECTED => 'sent back by a moderator; change it, then send it again from the website',
                default => $collection->rowIsPublic() ? 'live' : 'opens to visitors once a published show is in it',
            },
        ];
    }

    /** The page whole: its words and every list, in order. @return array<string, mixed> */
    protected function pageDetail(EventCollection $collection, User $user): array
    {
        $editions = $collection->editions()->with(['events' => fn ($query) => $query->with(['organizer:id,name,user_id', 'location', 'remotelocations'])])->get();

        return [
            ...$this->pageRow($collection),
            'intro_html' => $collection->intro,
            'has_photo' => $collection->largeImagePath !== null,
            'lists' => $editions->map(fn (CollectionEdition $edition) => [
                'list' => $edition->name,
                ...($collection->isCollection() ? [] : [
                    'starts_on' => $edition->starts_on?->toDateString(),
                    'ends_on' => $edition->ends_on?->toDateString(),
                    'leads_the_page' => $edition->id === $collection->current_edition_id,
                ]),
                'shows' => $edition->events->map(fn (Event $event) => $this->showRow($event, $user))->values(),
            ])->values(),
        ];
    }

    /**
     * A show taken off the site since it was picked is its own team's again:
     * the page's keepers see only that it is there (as on the website's editor).
     *
     * @return array<string, mixed>
     */
    protected function showRow(Event $event, User $user): array
    {
        if ($event->status !== Event::STATUS_PUBLISHED && ! $user->can('manage', $event)) {
            return ['id' => $event->id, 'name' => null, 'note' => 'A show that is not public right now; it stays off the page until it is.'];
        }

        return [
            'id' => $event->id,
            'name' => $event->name,
            'organizer' => $event->organizer?->name,
            'place' => RunRow::place($event),
            ...($event->status === Event::STATUS_PUBLISHED ? [] : ['note' => 'Not published: it stays off the page until it is.']),
        ];
    }

    /** Plain text becomes paragraphs; HTML is left for the purifier. */
    protected function introHtml(?string $intro): ?string
    {
        if ($intro === null || $intro !== strip_tags($intro)) {
            return $intro;
        }

        return collect(preg_split('/\R{2,}/', trim($intro)))->filter()->map(fn (string $p) => '<p>'.nl2br(e($p), false).'</p>')->implode('');
    }
}
