<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One edition of a collection: a festival's year ("2027", or "2027 Winter"
 * when a year holds two), with its own dates and its own list of listings,
 * in the order its keeper puts them. Or one of a collection's lists
 * ("Winners"): no dates, and a `position` among the others.
 */
class CollectionEdition extends Model
{
    use HasFactory;

    protected $fillable = ['collection_id', 'name', 'starts_on', 'ends_on', 'position'];

    /** A changed edition is a changed page (the sitemap's lastmod). */
    protected $touches = ['collection'];

    protected $casts = ['starts_on' => 'date', 'ends_on' => 'date'];

    public function collection(): BelongsTo
    {
        return $this->belongsTo(EventCollection::class, 'collection_id');
    }

    /** Every listing picked for this edition, in order; readers filter to published ones. */
    public function events(): BelongsToMany
    {
        return $this->belongsToMany(Event::class, 'collection_edition_event', 'collection_edition_id', 'event_id')
            ->withPivot('position')
            ->withTimestamps()
            ->orderBy('collection_edition_event.position')
            ->orderBy('collection_edition_event.id');
    }

    /** Whether this is the edition the page leads with. */
    public function isCurrent(): bool
    {
        return $this->collection?->current_edition_id === $this->id;
    }

    /** "Jun 5 to Jun 14, 2027", one day, or nothing when no dates are set. */
    public function datesLine(): ?string
    {
        if (! $this->starts_on && ! $this->ends_on) {
            return null;
        }

        $first = $this->starts_on ?? $this->ends_on;
        $last = $this->ends_on ?? $this->starts_on;

        return match (true) {
            $first->isSameDay($last) => $first->format('M j, Y'),
            $first->year === $last->year => $first->format('M j').' to '.$last->format('M j, Y'),
            default => $first->format('M j, Y').' to '.$last->format('M j, Y'),
        };
    }
}
