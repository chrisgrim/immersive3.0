<?php

namespace App\Support\Collections;

use App\Models\CollectionEdition;
use App\Models\Event;
use App\Models\EventCollection;
use App\Support\Projects\InstanceAddress;
use App\Support\Projects\RunRow;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What a festival's page says, from the published listings in its editions:
 * nothing else appears. The current edition leads; the rest are past, newest
 * first. Each listing is a run row (RunRow) plus its tagline, never its
 * description.
 *
 * A collection has no current or past: `lists` holds every list with
 * something published in it, all shown open, in the order an admin put them,
 * each with an `anchor` of its own (/series/terpeca-2026#winners).
 */
class CollectionPage
{
    /** @return array<string, mixed> */
    public static function for(EventCollection $collection): array
    {
        $editions = $collection->editions()->with([
            'events' => fn ($query) => $query
                ->where('status', Event::STATUS_PUBLISHED)
                ->with(['organizer:id,name,slug,status', 'location', 'remotelocations', 'images']),
        ])->get();

        InstanceAddress::primeFirstDays($editions->flatMap->events);

        $sections = $editions->map(fn (CollectionEdition $edition) => [
            'id' => $edition->id,
            'name' => $edition->name,
            'dates' => $edition->datesLine(),
            'start' => $edition->starts_on?->toDateString(),
            'end' => $edition->ends_on?->toDateString(),
            'shows' => $edition->events->map(fn (Event $event) => self::row($event))->values(),
        ]);

        if ($collection->isCollection()) {
            return self::forLists($sections) + ['image' => $collection->largeImagePath ?? self::firstImage($sections)];
        }

        $current = $sections->firstWhere('id', $collection->current_edition_id) ?? $sections->first();
        // Past editions with nothing published are not announced.
        $past = $sections
            ->reject(fn (array $section) => $current && $section['id'] === $current['id'])
            ->filter(fn (array $section) => $section['shows']->isNotEmpty())
            ->values();

        return [
            'show_count' => $sections->sum(fn (array $section) => $section['shows']->count()),
            'current' => $current,
            'past' => $past,
            'lists' => null,
            'image' => $collection->largeImagePath ?? self::firstImage(collect([$current])->filter()->concat($past)),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $sections
     * @return array<string, mixed>
     */
    private static function forLists(Collection $sections): array
    {
        // Ids the page itself uses (show.blade.php, the layout).
        $taken = ['shows' => true, 'app' => true, 'header' => true];

        $lists = $sections
            ->filter(fn (array $section) => $section['shows']->isNotEmpty())
            ->map(function (array $section) use (&$taken) {
                // Two lists of one name still get a link each, and never one another list's name makes.
                // A name with no plain letters goes by its id: the same link on every load.
                $anchor = $base = Str::slug($section['name']) ?: 'list-'.$section['id'];
                for ($n = 2; isset($taken[$anchor]); $n++) {
                    $anchor = $base.'-'.$n;
                }
                $section['anchor'] = $anchor;
                $taken[$anchor] = true;

                return $section;
            })
            ->values();

        return [
            // One listing in two lists is still one.
            'show_count' => $lists->flatMap(fn (array $section) => $section['shows'])->unique('id')->count(),
            'current' => null,
            'past' => collect(),
            'lists' => $lists,
        ];
    }

    /** @return array<string, mixed> */
    private static function row(Event $event): array
    {
        // No show name to compare against: every listing shows its own name.
        return RunRow::for($event) + ['tag_line' => $event->tag_line];
    }

    /**
     * Without a picture of its own, the current edition's first listing that
     * has one, then the past editions' in the order the page lists them.
     * Given current-first, not the editions' date order: an older edition
     * the keeper leads with comes before a newer one.
     */
    private static function firstImage(Collection $sections): ?string
    {
        return $sections->flatMap(fn (array $section) => $section['shows'])
            ->pluck('large_image')
            ->filter()
            ->first();
    }
}
