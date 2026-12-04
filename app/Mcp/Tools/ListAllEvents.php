<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\FormatsEvents;
use App\Models\Category;
use App\Models\Event;
use App\Models\Events\Location;
use App\Models\Organizer;
use App\Scopes\LatestPublishedFirstScope;
use App\Support\ShowHistory;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Search events across the WHOLE platform, including organizers you do not belong to — use this (not list-my-events) to find any event by name (search), by words in its description such as an artist or studio credited there (text), or to sweep for events needing attention, e.g. closing_before to find listings whose run is about to expire. Moderators and admins see every event in every status and can edit whatever they find with update-event; everyone else sees published events only. Returns a page of summaries; call get-event with a slug for the full detail.')]
class ListAllEvents extends Tool
{
    use FormatsEvents;

    protected const DEFAULT_LIMIT = 25;

    protected const MAX_LIMIT = 100;

    /**
     * Friendly status groups → the raw `status` chars they cover. Anything that
     * is not a lifecycle char is a draft: 'd', plus the wizard's step markers
     * ('0'-'9', 'A'-'D') that share the column.
     */
    protected const STATUS_GROUPS = [
        'published' => ['p'],
        'embargoed' => ['e'],
        'live' => Event::LIVE_STATUSES,
        'in_review' => ['r'],
        'needs_revision' => ['n'],
    ];

    public function handle(Request $request): Response
    {
        // MCP arguments arrive in the JSON-RPC body, past Laravel's TrimStrings,
        // so " moment factory " would otherwise match 4 events instead of 28.
        foreach (['search', 'text', 'country', 'region', 'city'] as $key) {
            if (is_string($request->get($key))) {
                $request->merge([$key => trim($request->get($key))]);
            }
        }

        $validated = $request->validate([
            'search' => 'nullable|string|max:100',
            'text' => 'nullable|string|max:100',
            'organizer' => 'nullable|string|max:100',
            'category' => 'nullable|string|max:100',
            'genre' => 'nullable|string|max:100',
            'status' => 'nullable|string|in:published,embargoed,live,in_review,needs_revision,draft,any',
            'showtype' => 'nullable|string|in:s,o,a,l',
            'country' => 'nullable|string|max:100',
            'region' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:100',
            'closing_before' => 'nullable|date',
            'closing_after' => 'nullable|date',
            'include_archived' => 'nullable|boolean',
            'limit' => 'nullable|integer|min:1|max:'.self::MAX_LIMIT,
            'offset' => 'nullable|integer|min:0',
            'sort' => 'nullable|string|in:closing_date,updated_at,created_at,name',
        ]);

        $user = $request->user();
        $isModerator = $user->isModerator();

        // LatestPublishedFirstScope only orders by published_at; dropping it lets our own
        // sort win (and keeps unpublished rows, whose published_at is null,
        // from sorting unpredictably).
        $query = Event::withoutGlobalScope(LatestPublishedFirstScope::class)
            ->with(['organizer:id,name,slug', 'category:id,name,slug', 'genres:id,name'])
            ->withCount('shows');

        // Draft/in-review/rejected events are not public. Everyone else sees
        // exactly what the website shows anonymously: published events.
        if ($isModerator) {
            $this->applyStatus($query, $validated['status'] ?? 'any');
        } else {
            $query->where('status', 'p');
        }

        if (filled($validated['search'] ?? null)) {
            $this->whereAnyLike($query, ['name', 'slug'], $validated['search']);
        }

        // Kept apart from `search` on purpose (Kathryn, 2026-09-30): artists are
        // often credited only in the copy ("Created by Moment Factory") of a show
        // named after the piece, but folding the copy into name search would
        // bury ordinary lookups under passing mentions.
        if (filled($validated['text'] ?? null)) {
            $this->whereAnyLike($query, ['description', 'tag_line', 'remote_description'], $validated['text']);
        }

        if (filled($validated['organizer'] ?? null)) {
            $this->applyOrganizer($query, $validated['organizer']);
        }

        // The whole point of these two: auditing "every event in category X"
        // or "everything tagged Y" used to mean scraping the site's own
        // category page, which is lazy-loaded and drops cards silently — that
        // is how a tag cleanup missed 2 of 72 events.
        if (filled($validated['category'] ?? null)) {
            $this->applyCategory($query, $validated['category']);
        }

        if (filled($validated['genre'] ?? null)) {
            $this->applyGenre($query, $validated['genre']);
        }

        if (filled($validated['showtype'] ?? null)) {
            $query->where('showtype', $validated['showtype']);
        }

        // Without these, a place sent under any name was silently ignored and
        // the whole catalog came back as if it had matched.
        // An online listing keeps its old location row when it moves online,
        // so a place only counts where the site itself would map it.
        if (filled($validated['country'] ?? null) || filled($validated['region'] ?? null) || filled($validated['city'] ?? null)) {
            $query->where(fn (Builder $q) => $q->where('hasLocation', true)->orWhere('attendance_type_id', 1));
        }

        if (filled($validated['country'] ?? null)) {
            $this->applyPlace($query, 'country', 'country_long', $validated['country']);
        }

        if (filled($validated['region'] ?? null)) {
            $this->applyPlace($query, 'region', 'region_long', $validated['region'], scopeToCountry: true);
        }

        if (filled($validated['city'] ?? null)) {
            $term = '%'.$this->escapeLike($validated['city']).'%';
            $query->whereHas('location', fn (Builder $q) => $q->where('city', 'LIKE', $term));
        }

        // closingDate is what actually takes a listing off the site, so it is
        // the field to sweep on when hunting for runs about to expire.
        if (filled($validated['closing_before'] ?? null)) {
            $query->whereNotNull('closingDate')->where('closingDate', '<=', $validated['closing_before']);
        }

        if (filled($validated['closing_after'] ?? null)) {
            $query->whereNotNull('closingDate')->where('closingDate', '>=', $validated['closing_after']);
        }

        if (empty($validated['include_archived'])) {
            $query->where(fn (Builder $q) => $q->where('archived', false)->orWhereNull('archived'));
        }

        $total = (clone $query)->toBase()->getCountForPagination();

        $limit = (int) ($validated['limit'] ?? self::DEFAULT_LIMIT);
        $offset = (int) ($validated['offset'] ?? 0);

        match ($validated['sort'] ?? 'closing_date') {
            // Nulls last either way: an event with no closing date is not
            // "expiring soonest", it is unscheduled.
            'closing_date' => $query->orderByRaw('closingDate IS NULL')->orderBy('closingDate'),
            'updated_at' => $query->orderByDesc('updated_at'),
            'created_at' => $query->orderByDesc('created_at'),
            'name' => $query->orderBy('name'),
        };

        $events = $query->orderBy('id')->offset($offset)->limit($limit)->get();

        $this->loadVenuesAndCredits($events);
        // Each organizer's unfinished drafts against the limit, so a batch can
        // see where it stands before it starts (one grouped query).
        $draftCounts = $isModerator
            ? Event::countUnpublishedEventsForOrganizers($events->pluck('organizer_id')->filter()->unique()->values()->all())
            : collect();

        return Response::json([
            'total_matching' => $total,
            'returned' => $events->count(),
            'offset' => $offset,
            'next_offset' => ($offset + $events->count()) < $total ? $offset + $events->count() : null,
            'scope' => $isModerator
                ? 'All events on the platform, every status. You can edit any of these with update-event — you are not limited to your own organizers.'
                : 'Published events only. Sign-in role limits this search to the public catalog; use list-my-events for your own drafts.',
            'events' => $events->map(fn (Event $event) => $this->eventSummary($event) + [
                'venue' => $this->publicVenue($event),
                'credits' => $this->creditRows($event, false),
                'category' => $event->category?->name,
                'category_id' => $event->category_id,
                'genres' => $event->genres->pluck('name')->all(),
                // Where it is, as the public page names it (no street), so a
                // regional sweep needs no get-event per row. Null for online shows.
                ...$this->place($event),
                'showtype' => $event->showtype,
                'showtype_label' => $this->showtypeLabel($event->showtype),
                'closing_date' => $event->closingDate,
                // Rows plus the days older than a year kept in the show history.
                'shows' => $event->shows_count + ShowHistory::count($event->show_history),
                'updated_at' => $event->updated_at?->toIso8601String(),
                'archived' => (bool) $event->archived,
            ] + ($isModerator ? [
                'organizer_unfinished_drafts' => $draftCounts->get($event->organizer_id, 0),
                'organizer_drafts_limit' => Event::MAX_UNPUBLISHED_EVENTS,
            ] : [])),
        ]);
    }

    /**
     * Restrict to a friendly status group. 'draft' is the complement of the
     * lifecycle chars rather than a list, because the wizard packs its step
     * marker into the same column and new markers must not silently fall out
     * of the filter.
     */
    protected function applyStatus(Builder $query, string $status): void
    {
        if ($status === 'any') {
            return;
        }

        if ($status === 'draft') {
            $query->whereNotIn('status', ['p', 'e', 'r', 'n']);

            return;
        }

        $query->whereIn('status', self::STATUS_GROUPS[$status]);
    }

    /**
     * Accept either a category id or a name fragment, matching the organizer
     * filter's convention. A name that matches nothing must return nothing
     * rather than everything, so an unmatched fragment yields an empty id set.
     */
    protected function applyCategory(Builder $query, string $category): void
    {
        if (ctype_digit($category)) {
            $query->where('category_id', (int) $category);

            return;
        }

        $ids = Category::where('name', 'LIKE', '%'.$this->escapeLike($category).'%')->pluck('id');
        $query->whereIn('category_id', $ids);
    }

    /**
     * Genres are a many-to-many, so this is whereHas, not a column match. Id or
     * name fragment again — with 1,600+ genre rows, most of them user-created
     * duplicates of each other, a fragment is usually what the caller has.
     */
    protected function applyGenre(Builder $query, string $genre): void
    {
        if (ctype_digit($genre)) {
            $query->whereHas('genres', fn (Builder $q) => $q->where('genres.id', (int) $genre));

            return;
        }

        $term = '%'.$this->escapeLike($genre).'%';
        $query->whereHas('genres', fn (Builder $q) => $q->where('genres.name', 'LIKE', $term));
    }

    /**
     * A place is saved however Google or the organizer wrote it: "JP" or
     * "Japan", "CA" or "California", "BC" or "British Columbia", often with
     * only one of the two columns filled. So the term is widened to every
     * form the saved listings pair it with, and a listing matches on any of
     * them. A region also keeps to the countries those pairings came from,
     * so "Washington" finds WA in the US and not Western Australia's WA.
     * The table's collation ignores case and accents (Quebec = Québec).
     */
    protected function applyPlace(Builder $query, string $codeColumn, string $longColumn, string $term, bool $scopeToCountry = false): void
    {
        $pairs = Location::query()
            ->where($codeColumn, $term)
            ->orWhere($longColumn, $term)
            ->distinct()
            ->get(array_merge([$codeColumn, $longColumn], $scopeToCountry ? ['country', 'country_long'] : []));

        $forms = $pairs->flatMap(fn ($row) => [$row->{$codeColumn}, $row->{$longColumn}])
            ->push($term)->filter()->unique()->values()->all();

        $countries = $scopeToCountry
            ? $this->placeForms('country', 'country_long', $pairs->flatMap(fn ($row) => [$row->country, $row->country_long])->filter()->unique()->values()->all())
            : [];

        $countryless = fn (Builder $c) => $c->where(fn (Builder $w) => $w->whereNull('country')->orWhere('country', ''))
            ->where(fn (Builder $w) => $w->whereNull('country_long')->orWhere('country_long', ''));

        $query->whereHas('location', function (Builder $q) use ($codeColumn, $longColumn, $term, $forms, $countries, $scopeToCountry, $countryless) {
            if (! $scopeToCountry) {
                $q->where(fn (Builder $w) => $w->whereIn($codeColumn, $forms)->orWhereIn($longColumn, $forms));

                return;
            }

            // The region exactly as typed always counts. Another form of it
            // (WA for Washington) counts only in a country it was paired
            // with, or on a row with no country to say otherwise, so a
            // pairing with no country can't let in Western Australia's WA.
            $q->where(fn (Builder $w) => $w->where($codeColumn, $term)->orWhere($longColumn, $term)
                ->orWhere(fn (Builder $alias) => $alias
                    ->where(fn (Builder $f) => $f->whereIn($codeColumn, $forms)->orWhereIn($longColumn, $forms))
                    ->where(fn (Builder $in) => $in
                        ->when($countries, fn (Builder $c) => $c->whereIn('country', $countries)->orWhereIn('country_long', $countries))
                        // With no country to go by, only its own full name can
                        // say which WA it is (one in another language, like
                        // "Kalifornia", is fine where the country agrees).
                        ->orWhere(fn (Builder $none) => $countryless($none)
                            ->where(fn (Builder $l) => $l->whereNull($longColumn)->orWhere($longColumn, '')->orWhereIn($longColumn, $forms))))));
        });
    }

    /**
     * City, region and country as the public page names them; nothing for an
     * online listing, whatever its old location row still holds.
     */
    protected function place(Event $event): array
    {
        $location = $event->hasLocation || (int) $event->attendance_type_id === 1 ? $event->location : null;

        return [
            'city' => $location?->city ?: null,
            'region' => $location?->region_long ?: ($location?->region ?: null),
            'country' => $location?->country_long ?: ($location?->country ?: null),
        ];
    }

    /**
     * Every saved form of these places: "CA" brings in "Canada" and the
     * reverse, wherever some listing has saved the two side by side.
     */
    protected function placeForms(string $codeColumn, string $longColumn, array $places): array
    {
        if (! $places) {
            return [];
        }

        return Location::query()
            ->whereIn($codeColumn, $places)
            ->orWhereIn($longColumn, $places)
            ->distinct()
            ->get([$codeColumn, $longColumn])
            ->flatMap(fn ($row) => [$row->{$codeColumn}, $row->{$longColumn}])
            ->merge($places)->filter()->unique()->values()->all();
    }

    /**
     * Accept either an organizer id or a name fragment, so a client that only
     * knows what the user called the company does not have to look it up first.
     */
    protected function applyOrganizer(Builder $query, string $organizer): void
    {
        if (ctype_digit($organizer)) {
            $query->where('organizer_id', (int) $organizer);

            return;
        }

        $ids = Organizer::where('name', 'LIKE', '%'.$this->escapeLike($organizer).'%')->pluck('id');
        $query->whereIn('organizer_id', $ids);
    }

    /**
     * Substring match on any of the columns. Straight and curly apostrophes are
     * different characters to MySQL, and about half the descriptions use curly
     * ones, so "it's" and "it’s" each missed the other: a term with either is
     * matched both ways.
     */
    protected function whereAnyLike(Builder $query, array $columns, string $raw): void
    {
        $straight = str_replace(['’', '‘'], "'", $raw);
        $terms = array_unique([$straight, str_replace("'", '’', $straight)]);

        $query->where(function (Builder $q) use ($columns, $terms) {
            foreach ($columns as $column) {
                foreach ($terms as $term) {
                    $q->orWhere($column, 'LIKE', '%'.$this->escapeLike($term).'%');
                }
            }
        });
    }

    /**
     * LIKE wildcards in user input must not widen the search — "100%" should
     * match the literal string, not everything starting with "100".
     */
    protected function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->description('Match against the event name or slug (substring, case-insensitive). Names only — use text for words in the description.'),
            'text' => $schema->string()->description('Match against the description, tag line and online-show description (substring, case-insensitive). Use this to find events crediting an artist, studio or collaborator that is not in the event name, e.g. text="Moment Factory". Expect some passing mentions (a festival listing its speakers), so check each match before acting on it. Combines with every other filter, including search. To find ALL of an artist\'s work, run organizer=<artist>, search=<artist> and text=<artist> separately and merge them (plus text=<surname> for a person): many shows by a studio never name it in their copy, and some name only the artist\'s surname.'),
            'organizer' => $schema->string()->description('Restrict to one organizer: either its numeric id or a fragment of its name.'),
            'status' => $schema->string()
                ->enum(['published', 'embargoed', 'live', 'in_review', 'needs_revision', 'draft', 'any'])
                ->description('Moderators/admins only (everyone else always gets published events). "live" = published or embargoed; "draft" = anything still in the creation wizard. Defaults to "any".'),
            'category' => $schema->string()->description('Restrict to one category: either its numeric id or a fragment of its name (e.g. "Escape Rooms"). Use list-event-attributes type=categories for the list. This is the reliable way to enumerate every event in a category.'),
            'genre' => $schema->string()->description('Restrict to events carrying this genre/tag: either its numeric id or a fragment of its name. Matches if ANY of the event\'s genres match.'),
            'country' => $schema->string()->description('Only in-person events in this country, by name or two-letter code ("Japan" or "JP", "United Kingdom" or "GB"). Online-only events have no country and never match. Each result carries city, region and country.'),
            'region' => $schema->string()->description('Only in-person events in this state, province or region, by name or code ("California" or "CA", "British Columbia" or "BC", "Tokyo", "England"). Combine with country when a code could mean two places.'),
            'city' => $schema->string()->description('Only in-person events whose city contains this text (e.g. "Tokyo" misses wards saved as "Shibuya"; use region="Tokyo" for the whole prefecture).'),
            'showtype' => $schema->string()->enum(['s', 'o', 'a', 'l'])->description('s = specific dates, o = ongoing/recurring, a = always available, l = the retired "limited" type.'),
            'closing_before' => $schema->string()->description('Only events whose closingDate is on or before this date ("Y-m-d" or "Y-m-d H:i:s"). This is the expiry sweep: closing_before = a month from now finds runs about to drop off the site.'),
            'closing_after' => $schema->string()->description('Only events whose closingDate is on or after this date. Combine with closing_before for a window.'),
            'include_archived' => $schema->boolean()->description('Include archived events. Defaults to false.'),
            'limit' => $schema->integer()->description('Results per page, 1-'.self::MAX_LIMIT.'. Defaults to '.self::DEFAULT_LIMIT.'.'),
            'offset' => $schema->integer()->description('Skip this many results — pass the next_offset from the previous response to page through.'),
            'sort' => $schema->string()->enum(['closing_date', 'updated_at', 'created_at', 'name'])->description('Defaults to closing_date (soonest first, events with no closing date last).'),
        ];
    }
}
