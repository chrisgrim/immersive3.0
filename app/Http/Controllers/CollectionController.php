<?php

namespace App\Http\Controllers;

use App\Models\EventCollection;
use App\Models\SlugRedirect;
use App\Support\Collections\CollectionPage;

/**
 * A festival's public page (/series/{slug}): public once an edition holds a
 * published listing; before that, a preview for whoever may edit it, and a
 * 404 for everyone else, so an unannounced page confirms nothing.
 */
class CollectionController extends Controller
{
    public function show(string $slug)
    {
        $collection = EventCollection::where('slug', $slug)->first();

        if (! $collection) {
            // A renamed address leads where its page is now.
            $destination = SlugRedirect::where('path', EventCollection::PATH_PREFIX.'/'.$slug)->first()?->destination();

            abort_unless($destination !== null, 404);

            return redirect(...$destination);
        }

        $page = CollectionPage::for($collection);
        $preview = $page['show_count'] === 0;

        abort_unless(! $preview || request()->user()?->can('edit', $collection), 404);

        return view('collections.show', ['collection' => $collection, 'page' => $page, 'preview' => $preview]);
    }
}
