<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\AnswersCollections;
use App\Models\AuditLog;
use App\Models\Event;
use App\Support\Collections\CollectionWriter;
use App\Support\Collections\ListingMatcher;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Fill one list of a festival or collection page you can edit: a festival\'s edition ("2027") or a collection\'s list ("Winners"). A list that is not there yet is made. Send the shows in the order they should appear, up to 300 at once, by name, listing address or "id:812". Only live listings can go in: every show that could not be placed comes back under not_placed with why (not found, not live yet, or several by that name with choices), so tell the user which, ask when there is a choice, and send those again. mode "add" (the default) puts them at the end, "replace" makes the list exactly these in this order, "remove" takes them out. Changes show on a live page at once.')]
class SetCollectionShows extends Tool
{
    use AnswersCollections;

    public const MAX_SHOWS = 300;

    public function handle(Request $request): Response
    {
        $user = $request->user();
        $validated = $request->validate([
            'slug' => 'required|string|max:255',
            'list' => ['required', 'string', 'max:60', 'regex:/[\p{L}\p{N}]/u'],
            'shows' => 'sometimes|array|max:'.self::MAX_SHOWS,
            'shows.*' => 'required|string|max:500',
            'mode' => 'sometimes|in:add,replace,remove',
            'confirm_removals' => 'sometimes|array',
            'confirm_removals.*' => 'integer',
            'rename_to' => ['sometimes', 'required', 'string', 'max:60', 'regex:/[\p{L}\p{N}]/u'],
            'position' => 'sometimes|integer|min:1',
            'starts_on' => 'sometimes|nullable|date_format:Y-m-d',
            'ends_on' => 'sometimes|nullable|date_format:Y-m-d',
            'lead_the_page' => 'sometimes|boolean',
        ]);

        $collection = $this->editable($user, $validated['slug']);

        if (! $collection) {
            return Response::error(self::NO_SUCH_PAGE);
        }

        $festivalOnly = array_intersect(['starts_on', 'ends_on', 'lead_the_page'], array_keys($validated));
        if ($collection->isCollection() && $festivalOnly !== []) {
            return Response::error('A collection\'s lists have no dates and none leads: '.implode(', ', $festivalOnly).' is for festivals.');
        }
        if (! $collection->isCollection() && isset($validated['position'])) {
            return Response::error('A festival\'s editions go by date: position is for collections.');
        }

        $mode = $validated['mode'] ?? 'add';
        $name = trim($validated['list']);
        $named = CollectionWriter::partNamed($collection, $name);

        if ($named->count() > 1) {
            return Response::error("Two lists here are called {$name}. Rename one on the website first: ".url($collection->editPath()));
        }

        $edition = $named->first();

        if (! $edition && ($mode === 'remove' || isset($validated['rename_to']))) {
            return Response::error("There is no list called {$name} here.");
        }

        $dates = array_intersect_key($validated, ['starts_on' => 1, 'ends_on' => 1]);
        $starts = array_key_exists('starts_on', $dates) ? $dates['starts_on'] : $edition?->starts_on?->toDateString();
        $ends = array_key_exists('ends_on', $dates) ? $dates['ends_on'] : $edition?->ends_on?->toDateString();
        if ($starts && $ends && $ends < $starts) {
            return Response::error('The end date is before the start date.');
        }

        // Matched before anything is written, so a refusal leaves the page as it was.
        $held = $edition ? $edition->events()->pluck('events.id')->map(fn ($id) => (int) $id)->all() : [];
        $matched = isset($validated['shows'])
            ? (new ListingMatcher($user, $held))->match($validated['shows'])
            : ['ids' => [], 'problems' => []];

        if ($mode === 'replace' && ! isset($validated['shows'])) {
            return Response::error('replace needs shows: the whole list, in order.');
        }

        $leaving = $mode === 'replace' ? array_values(array_diff($held, $matched['ids'])) : [];
        // Agreed show by show: one added since the user looked is asked about too.
        if (array_diff($leaving, array_map('intval', $validated['confirm_removals'] ?? [])) !== []) {
            return Response::json([
                'saved' => false,
                'message' => 'Nothing was changed. Replacing the list would take these shows out of it. Show them to the user; if they agree, send the same call with their ids in confirm_removals.',
                'would_remove' => $this->rows($leaving, $user),
                'not_placed' => $matched['problems'],
            ]);
        }

        $edition ??= CollectionWriter::addPart($collection, ['name' => $name, ...$dates], $user, reuse: true);
        // Not when another call made it a moment ago: this call's dates still go on it.
        $made = $edition->wasRecentlyCreated;

        $changes = array_filter(['name' => isset($validated['rename_to']) ? trim($validated['rename_to']) : null]) + ($made ? [] : $dates);
        if ($changes !== []) {
            $edition->update($changes);
            AuditLog::record($collection, 'collection.edition_updated', $user, ['edition' => $edition->only(['id', 'name'])]);
        }

        if ($validated['lead_the_page'] ?? false) {
            $collection->update(['current_edition_id' => $edition->id]);
            AuditLog::record($collection, 'collection.edition_made_current', $user, ['edition' => $edition->only(['id', 'name'])]);
        }

        $moved = true;
        if (isset($validated['position'])) {
            $order = $collection->editions()->pluck('id')->reject(fn ($id) => $id === $edition->id)->values()->all();
            array_splice($order, $validated['position'] - 1, 0, [$edition->id]);
            $moved = CollectionWriter::orderParts($collection, $order, $user);
        }

        $result = CollectionWriter::setShows($collection, $edition, fn ($now) => match ($mode) {
            'add' => [...$now, ...$matched['ids']],
            'remove' => $now->diff($matched['ids'])->all(),
            // A show someone else added since the check above was never agreed to: it stays, last.
            'replace' => [...$matched['ids'], ...$now->diff($matched['ids'])->diff($leaving)],
        }, $user);

        $collection->refresh();

        return Response::json([
            'saved' => true,
            'list' => $edition->name,
            'new_list' => $made,
            'added' => count($result['added']),
            'removed' => $this->rows($result['removed'], $user),
            'shows_in_list' => $result['total'],
            'not_placed' => [...$matched['problems'], ...array_map(fn (int $id) => ['show' => "id:{$id}", 'problem' => 'not_found', 'message' => 'It went off the site just now.'], $result['gone'])],
            ...($moved ? [] : ['not_moved' => 'Someone changed the lists at the same moment, so this one was not moved. Send position again.']),
            'page' => $this->pageRow($collection),
        ]);
    }

    /** @param  array<int, int>  $ids */
    private function rows(array $ids, $user): array
    {
        return Event::whereKey($ids)->with(['organizer:id,name', 'location', 'remotelocations'])->get()
            ->map(fn (Event $event) => $this->showRow($event, $user))->values()->all();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'slug' => $schema->string()->description('The page, from list-collections.')->required(),
            'list' => $schema->string()->description('The list\'s name: "Winners", or a festival\'s edition such as "2027". Made if it is not there.')->required(),
            'shows' => $schema->array()->items($schema->string())->description('The shows, in order. Each one a listing\'s whole name, its address on the site, or "id:812". Up to 300. Leave out to change only the list itself.'),
            'mode' => $schema->string()->enum(['add', 'replace', 'remove'])->description('add (default): at the end. replace: the list becomes exactly these, in this order; use it for a ranked list. remove: take these out.'),
            'confirm_removals' => $schema->array()->items($schema->integer())->description('The ids, from would_remove, of the shows the user agreed to take out with a replace.'),
            'rename_to' => $schema->string()->description('A new name for the list.'),
            'position' => $schema->integer()->description('Collections only: where the list goes on the page, 1 for first.'),
            'starts_on' => $schema->string()->description('Festivals only: the edition\'s first day, Y-m-d.'),
            'ends_on' => $schema->string()->description('Festivals only: the edition\'s last day, Y-m-d.'),
            'lead_the_page' => $schema->boolean()->description('Festivals only: true to lead the page with this edition. A new edition leads by itself unless it is dated earlier.'),
        ];
    }
}
