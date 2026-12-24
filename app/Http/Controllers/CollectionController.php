<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RecordPageView;
use App\Models\EventCollection;
use App\Models\SlugRedirect;
use App\Support\Collections\CollectionPage;

/**
 * A festival's public page (/festival/{slug}), or a collection's
 * (/series/{slug}; the route says which kind): public once it is approved and
 * an edition holds a published listing; before that, a preview for whoever
 * may edit it, and a 404 for everyone else, so an unannounced page confirms
 * nothing.
 */
class CollectionController extends Controller
{
    public function show(string $slug, string $kind = EventCollection::KIND_FESTIVAL)
    {
        $collection = EventCollection::where('kind', $kind)->where('slug', $slug)->first();

        if (! $collection) {
            // A renamed address leads where its page is now.
            $destination = SlugRedirect::where('path', EventCollection::PATHS[$kind].'/'.$slug)->first()?->destination();

            abort_unless($destination !== null, 404);

            return redirect(...$destination);
        }

        $page = CollectionPage::for($collection);
        $preview = $page['show_count'] === 0 || ! $collection->isApproved();

        abort_unless(! $preview || request()->user()?->can('edit', $collection), 404);

        if ($preview) {
            // Only its keeper and staff can see it, so it is not a view.
            request()->attributes->remove(RecordPageView::VIEW_ID);
        }

        return view('collections.show', [
            'collection' => $collection,
            'page' => $page,
            'preview' => $preview,
            // What the preview banner says: the half that is still missing.
            'previewNote' => match (true) {
                ! $preview => null,
                $collection->status === EventCollection::STATUS_REVIEW => 'Preview: this page opens to visitors once a moderator approves it and one of its shows is published.',
                $collection->status === EventCollection::STATUS_REJECTED => 'Preview: this page was sent back by a moderator (see your messages). It opens to visitors once it is approved and one of its shows is published.',
                default => 'Preview: this page opens to visitors once one of its shows is published.',
            },
        ]);
    }
}
