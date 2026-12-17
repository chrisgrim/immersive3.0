<?php

namespace App\Models;

use App\Support\Slug;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * A page gathering published listings from any organizer, in editions. A
 * festival is the first kind; later a connected series under different names
 * ("a Bond collection") could be another. Visitors never see the word
 * collection: the page is a festival at /series/{slug}.
 *
 * Made by admins only (EventCollectionPolicy::create) and handed to one
 * organizer to keep (editor_organizer_id), whose team edits it. No self
 * sign-up, no claim button yet.
 */
class EventCollection extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'collections';

    /** The one place the public address is spelled; the route reads it too. */
    public const PATH_PREFIX = 'series';

    public const KIND_FESTIVAL = 'festival';

    public const KINDS = [self::KIND_FESTIVAL];

    /** What a chosen address may look like: never a released deleted--{id}. */
    public const SLUG_PATTERN = Project::SLUG_PATTERN;

    protected $fillable = ['kind', 'slug', 'name', 'intro', 'largeImagePath', 'thumbImagePath', 'editor_organizer_id', 'current_edition_id', 'created_by'];

    protected static function booted(): void
    {
        // Gone from the site, it gives its address up, as a deleted project does.
        static::deleted(function (EventCollection $collection) {
            if (! $collection->isForceDeleting()) {
                $collection->releaseSlug();
            }
        });

        // A renamed address keeps the old one as a redirect, and taking an old
        // one back drops that alias.
        static::updated(function (EventCollection $collection) {
            if ($collection->wasChanged('slug') && ! str_starts_with($collection->slug, 'deleted--')) {
                SlugRedirect::remember(self::PATH_PREFIX.'/'.$collection->getOriginal('slug'), $collection);
                SlugRedirect::forget(self::PATH_PREFIX.'/'.$collection->slug, $collection);
            }
        });
    }

    public function getRouteKeyName()
    {
        return 'slug';
    }

    public function publicPath(): string
    {
        return '/'.self::PATH_PREFIX.'/'.$this->slug;
    }

    /** Swap this (already soft-deleted) collection's slug for its released one. */
    public function releaseSlug(): void
    {
        $slug = Event::releasedSlug($this->id);

        $released = static::withTrashed()->whereKey($this->id)->whereNotNull('deleted_at')->update(['slug' => $slug]);

        if ($released) {
            $this->slug = $slug;
            $this->syncOriginalAttribute('slug');
        }
    }

    /** Keeps the page. */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(Organizer::class, 'editor_organizer_id');
    }

    /**
     * Newest first, the order the page lists editions in: by start date
     * (undated ones last), then name, then the order they were made in.
     */
    public function editions(): HasMany
    {
        return $this->hasMany(CollectionEdition::class, 'collection_id')
            ->orderByRaw('starts_on IS NULL')
            ->orderByDesc('starts_on')
            ->orderByDesc('name')
            ->orderByDesc('id');
    }

    public function currentEdition(): BelongsTo
    {
        return $this->belongsTo(CollectionEdition::class, 'current_edition_id');
    }

    public function images(): MorphMany
    {
        return $this->morphMany(Image::class, 'imageable');
    }

    /** The page is public only while an edition holds a published listing. */
    public function isPublic(): bool
    {
        return Event::query()
            ->where('status', Event::STATUS_PUBLISHED)
            ->whereIn('id', DB::table('collection_edition_event')
                ->select('event_id')
                ->whereIn('collection_edition_id', CollectionEdition::where('collection_id', $this->id)->select('id')))
            ->exists();
    }

    /** The same test as isPublic(), for a list: `is_public` on every row in one query. */
    public function scopeWithIsPublic(Builder $query): Builder
    {
        return $query->withExists(['editions as is_public' => fn ($editions) => $editions
            ->whereHas('events', fn ($events) => $events->where('status', Event::STATUS_PUBLISHED))]);
    }

    /**
     * Whether an address is out of reach: another collection goes by it
     * (deleted ones included, though they hold a released slug by then), or an
     * old address of something else reserves it.
     */
    public static function slugTaken(string $slug, ?int $exceptId = null): bool
    {
        if (static::withTrashed()->where('slug', $slug)->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->exists()) {
            return true;
        }

        return SlugRedirect::pointsElsewhere(self::PATH_PREFIX.'/'.$slug, (new self)->getMorphClass(), $exceptId);
    }

    /** A free address built from the name: the plain slug, else -2, -3... */
    public static function uniqueSlug(string $name, ?int $exceptId = null): string
    {
        $base = Slug::base($name, self::PATH_PREFIX);
        $slug = $base;
        $count = 2;

        while (static::slugTaken($slug, $exceptId)) {
            $slug = $base.'-'.$count;
            $count++;
        }

        return $slug;
    }
}
