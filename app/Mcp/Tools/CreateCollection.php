<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\AnswersCollections;
use App\Models\EventCollection;
use App\Models\Organizer;
use App\Support\Collections\CollectionWriter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\UniqueConstraintViolationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Make a page that gathers live listings from any organizer. First decide by what it is, not by the word the user used: one event, or one show wherever and whenever it plays (several cities, dates or rounds), is a listing with runs, not a page: use create-event-draft or duplicate-event. Several separate events put on together by one organizer are a festival. Everything Immersive\'s own pick of shows by unrelated organizers is a collection. If the user\'s words leave more than one of these open, ask before making anything. kind "collection" (admins only): Everything Immersive\'s own lists, such as TERPECA 2026 with Winners and Finalists, at /series/{slug}; no organizer, no approval. kind "festival": a festival\'s page with its editions by year, at /festival/{slug}; it belongs to an organizer; an admin\'s is approved at once, an invited team\'s waits for a moderator. Then fill it with set-collection-shows: visitors see the page once a live show is in it. Check list-collections first so the same page is not made twice.')]
class CreateCollection extends Tool
{
    use AnswersCollections;

    public function handle(Request $request): Response
    {
        $user = $request->user();
        $validated = $request->validate([
            'kind' => 'required|in:'.implode(',', EventCollection::KINDS),
            'name' => ['required', 'string', 'max:255', 'regex:/[\p{L}\p{N}]/u'],
            'intro' => 'sometimes|nullable|string|max:20000',
            'organizer' => 'sometimes|nullable|string|max:255',
        ]);

        $organizer = null;

        if ($validated['kind'] === EventCollection::KIND_COLLECTION) {
            if (! $user->can('create', [EventCollection::class, EventCollection::KIND_COLLECTION])) {
                return Response::error(self::ADMINS_MAKE_COLLECTIONS);
            }
            if (filled($validated['organizer'] ?? null)) {
                return Response::error('A collection is Everything Immersive\'s own and belongs to no organizer. Leave organizer out, or make a festival.');
            }
        } else {
            if (! $user->can('create', EventCollection::class)) {
                return Response::error(CollectionWriter::NOT_INVITED);
            }
            if (blank($validated['organizer'] ?? null)) {
                return Response::error('A festival belongs to an organizer: send organizer, its slug or id.');
            }

            // The slug first: "2024" may be one organizer's slug and another's id.
            $organizer = Organizer::where('slug', $validated['organizer'])->first()
                ?? (ctype_digit($validated['organizer']) ? Organizer::find((int) $validated['organizer']) : null);

            if (! CollectionWriter::mayAddUnder($user, $organizer)) {
                return Response::error($user->isAdmin() ? 'No organizer with that slug or id.' : CollectionWriter::NOT_INVITED);
            }
        }

        try {
            $collection = CollectionWriter::create($user, $validated['kind'], $validated['name'], $organizer, $this->introHtml($validated['intro'] ?? null));
        } catch (UniqueConstraintViolationException) {
            return Response::error('That name was taken just now. Please try again.');
        }

        return Response::json([
            'message' => ucfirst($collection->noun()).' made. Fill it with set-collection-shows.',
            'page' => $this->pageRow($collection),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(EventCollection::KINDS)->description('"collection" (admins only) or "festival".')->required(),
            'name' => $schema->string()->description('The page\'s name; its address is made from it ("TERPECA 2026" gives /series/terpeca-2026).')->required(),
            'intro' => $schema->string()->description('The words at the top of the page: plain text, or simple HTML (p, h3, strong, a, ul).'),
            'organizer' => $schema->string()->description('Festivals only: the slug or id of the organizer it belongs to.'),
        ];
    }
}
