<?php

namespace App\Support\Collections;

use App\Models\Event;
use App\Models\User;
use App\Support\Projects\RunRow;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns a typed list ("The Dome", "id:812", a listing's address) into listing
 * ids, for the tool that fills a festival or a collection, and says plainly
 * what it could not place. Only published listings are ever placed, the
 * website's rule. A name must be the whole name (capitals, accents and
 * punctuation aside): a near miss is offered back, never guessed at, and a
 * name several listings share comes back with each of them to choose from.
 */
class ListingMatcher
{
    /** How many near misses are offered for one name. */
    private const SUGGESTIONS = 5;

    /** Every listing this person may be told about: id => {id, name, slug, status, key}. */
    private Collection $rows;

    /** @param  array<int, int>  $held  the ids already in the list, which stay nameable by id */
    public function __construct(private User $user, private array $held = [])
    {
        // An unannounced show is its own team's until it is public: only
        // moderators and admins hear that a name exists and is not live.
        $this->rows = DB::table('events')
            ->whereNull('deleted_at')
            ->unless($user->isModerator(), fn ($query) => $query->where('status', Event::STATUS_PUBLISHED))
            ->get(['id', 'name', 'slug', 'status', 'project_id', 'instance_slug'])
            ->each(fn ($row) => $row->key = self::key((string) $row->name))
            ->keyBy('id');
    }

    /**
     * @param  array<int, string>  $entries
     * @return array{ids: array<int, int>, problems: array<int, array<string, mixed>>}
     */
    public function match(array $entries): array
    {
        $ids = [];
        $problems = [];
        $byName = $this->rows->groupBy('key');

        foreach ($entries as $entry) {
            $entry = trim($entry);
            $hits = $this->direct($entry) ?? $byName->get(self::key($entry), collect());
            if ($hits->isEmpty()) {
                $hits = $this->atSlug($entry);
            }

            $live = $hits->filter(fn ($row) => $row->status === Event::STATUS_PUBLISHED || in_array((int) $row->id, $this->held, true))->values();

            if ($live->count() === 1) {
                $id = (int) $live->first()->id;
                if (in_array($id, $ids, true)) {
                    $problems[] = ['show' => $entry, 'problem' => 'repeated', 'message' => 'Named twice; it keeps its first place.', 'id' => $id];
                } else {
                    $ids[] = $id;
                }
            } elseif ($live->count() > 1) {
                $problems[] = ['show' => $entry, 'problem' => 'several', 'message' => 'Several live listings go by this name. Ask which one, then send it as id:N.', 'choices' => $live->pluck('id')->all()];
            } elseif ($hits->isNotEmpty()) {
                $problems[] = ['show' => $entry, 'problem' => 'not_live', 'message' => 'On Everything Immersive but not published yet. Add it once it is live.', 'id' => (int) $hits->first()->id];
            } else {
                $problems[] = ['show' => $entry, 'problem' => 'not_found', 'message' => 'No live listing by that name.', 'choices' => $this->near($entry)];
            }
        }

        return ['ids' => $ids, 'problems' => $this->describe($problems)];
    }

    /** "id:812" or a listing's address; null when the entry is neither (so it is a name). */
    private function direct(string $entry): ?Collection
    {
        if (preg_match('/^id:\s*(\d+)$/i', $entry, $m)) {
            $row = $this->rows->get((int) $m[1])
                // Taken off the site since it was picked: still nameable by who sees it in the list.
                ?? (in_array((int) $m[1], $this->held, true) ? (object) ['id' => (int) $m[1], 'status' => null] : null);

            return collect($row ? [$row] : []);
        }

        if (! preg_match('~^(?:https?://[^/\s]+)?/events/([^/?#\s]+)(?:/([^/?#\s]+))?~i', $entry, $m)) {
            return null;
        }

        if (! isset($m[2])) {
            return $this->atSlug($m[1]);
        }

        $project = DB::table('projects')->where('slug', $m[1])->whereNull('deleted_at')->value('id');

        return $project ? $this->rows->where('project_id', $project)->where('instance_slug', $m[2])->values() : collect();
    }

    /**
     * What opens at /events/{slug}, as EventController::show decides it: a
     * show's page first, which stands for every run it has (its first run
     * often holds the same slug), then the one listing.
     */
    private function atSlug(string $slug): Collection
    {
        $project = DB::table('projects')->where('slug', $slug)->whereNull('deleted_at')->value('id');
        $runs = $project ? $this->rows->where('project_id', $project)->values() : collect();

        return $runs->isNotEmpty() ? $runs : $this->rows->where('slug', $slug)->values();
    }

    /** Live listings whose name holds this one, or is held by it. @return array<int, int> */
    private function near(string $entry): array
    {
        $key = self::key($entry);

        if (mb_strlen($key) < 4) {
            return [];
        }

        return $this->rows
            ->filter(fn ($row) => $row->status === Event::STATUS_PUBLISHED && mb_strlen($row->key) >= 4
                && (str_contains($row->key, $key) || str_contains($key, $row->key)))
            // The closest in length first.
            ->sortBy(fn ($row) => abs(mb_strlen($row->key) - mb_strlen($key)))
            ->take(self::SUGGESTIONS)
            ->pluck('id')
            ->values()
            ->all();
    }

    /** The choices' ids become what a person can tell apart: name, organizer, place. */
    private function describe(array $problems): array
    {
        $events = Event::query()
            // Asked again: one taken off the site since the names were read is not described.
            ->where('status', Event::STATUS_PUBLISHED)
            ->whereKey(collect($problems)->flatMap(fn ($problem) => $problem['choices'] ?? [])->unique()->all())
            ->with(['organizer:id,name', 'location', 'remotelocations'])
            ->get()
            ->keyBy('id');

        return array_map(function (array $problem) use ($events) {
            if (isset($problem['choices'])) {
                $problem['choices'] = collect($problem['choices'])
                    ->map(fn ($id) => $events->get($id))
                    ->filter()
                    ->map(fn (Event $event) => ['id' => $event->id, 'name' => $event->name, 'organizer' => $event->organizer?->name, 'place' => RunRow::place($event)])
                    ->values()
                    ->all();
            }

            return $problem;
        }, $problems);
    }

    /** A name without capitals, accents, spaces or punctuation; "&" reads as "and". */
    private static function key(string $name): string
    {
        $plain = preg_replace('/\p{Mn}+/u', '', \Normalizer::normalize($name, \Normalizer::FORM_KD) ?: $name);
        $key = preg_replace('/[^\p{L}\p{N}]+/u', '', str_replace('&', ' and ', $plain));

        // A name of symbols alone keeps them, or every such name would be one.
        return Str::lower($key !== '' ? $key : trim($name));
    }
}
