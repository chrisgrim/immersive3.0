<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\AnswersCollections;
use App\Models\EventCollection;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('The festival pages (/festival/...) and collection pages (/series/...) you can edit. Pass a slug to get that page whole: its words, and every list (a festival\'s editions, a collection\'s lists) with its shows in order. Collections are for admins only.')]
class ListCollections extends Tool
{
    use AnswersCollections;

    public function handle(Request $request): Response
    {
        $user = $request->user();
        $validated = $request->validate([
            'slug' => 'sometimes|string|max:255',
            'kind' => 'sometimes|in:'.implode(',', EventCollection::KINDS),
        ]);

        if (isset($validated['slug'])) {
            $collection = $this->editable($user, $validated['slug']);

            return $collection ? Response::json($this->pageDetail($collection, $user)) : Response::error(self::NO_SUCH_PAGE);
        }

        // As EventCollectionPolicy::edit: admins every page, moderators every
        // festival, anyone else the festivals their team keeps.
        $pages = EventCollection::query()
            ->unless($user->isAdmin(), fn ($query) => $query->where('kind', EventCollection::KIND_FESTIVAL))
            ->unless($user->isModerator(), fn ($query) => $query->keptBy($user))
            ->when($validated['kind'] ?? null, fn ($query, $kind) => $query->where('kind', $kind))
            ->with('editor:id,name,slug')
            ->withIsPublic()
            ->orderBy('name')
            ->limit(200)
            ->get();

        return Response::json(['pages' => $pages->map(fn (EventCollection $page) => $this->pageRow($page))->values()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'slug' => $schema->string()->description('One page, whole: the last part of its address, e.g. terpeca-2026.'),
            'kind' => $schema->string()->enum(EventCollection::KINDS)->description('Only festivals, or only collections.'),
        ];
    }
}
