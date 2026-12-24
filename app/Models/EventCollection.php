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
 * A page gathering published listings from any organizer. Two kinds share the
 * tables, the editor and the public page; `kind` is set when the page is made
 * and never changes:
 *
 * - festival, at /festival/{slug}: editions by year, kept by one organizer.
 * - collection, at /series/{slug}: Everything Immersive's own lists (TERPECA
 *   2026: Winners, Finalists). ADMINS ONLY, start to finish: no organizer
 *   keeps one, no moderator or invited team can add, open or change one, and
 *   there is no approval. Its lists (CollectionEdition rows) all show open, in
 *   the order an admin puts them, with no dates and no current one.
 *
 * A festival is made on the Festivals page (/hosting/festivals) by an admin, or by the team
 * of an organizer an admin invited (Organizer::can_create_festivals, set
 * through the MCP tool allow-festivals only), and kept by one organizer
 * (editor_organizer_id), whose team edits it. An admin's page is published at
 * once; an invited team's waits in the approval queue (status `r`) as a venue
 * does. Either kind's public page opens once it is approved AND an edition
 * holds a published listing. No claim button yet.
 */
class EventCollection extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'collections';

    public const KIND_FESTIVAL = 'festival';

    public const KIND_COLLECTION = 'collection';

    public const KINDS = [self::KIND_FESTIVAL, self::KIND_COLLECTION];

    /** The one place each kind's public address is spelled; the routes read it too. */
    public const PATHS = [self::KIND_FESTIVAL => 'festival', self::KIND_COLLECTION => 'series'];

    /** A row made without a kind is a festival, as the column's default says. */
    protected $attributes = ['kind' => self::KIND_FESTIVAL];

    /** The site's status letters (CLAUDE.md): waiting for a moderator. */
    public const STATUS_REVIEW = 'r';

    /** Approved (or made by an admin): public once a published show is in it. */
    public const STATUS_PUBLISHED = 'p';

    /** Sent back with a reason; its keeper may send it for review again. */
    public const STATUS_REJECTED = 'n';

    /** What a chosen address may look like: never a released deleted--{id}. */
    public const SLUG_PATTERN = Project::SLUG_PATTERN;

    protected $fillable = ['kind', 'status', 'slug', 'name', 'intro', 'largeImagePath', 'thumbImagePath', 'editor_organizer_id', 'current_edition_id', 'created_by'];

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
                SlugRedirect::remember($collection->pathPrefix().'/'.$collection->getOriginal('slug'), $collection);
                SlugRedirect::forget($collection->pathPrefix().'/'.$collection->slug, $collection);
            }
        });
    }

    public function getRouteKeyName()
    {
        return 'slug';
    }

    public function pathPrefix(): string
    {
        return self::PATHS[$this->kind];
    }

    public function publicPath(): string
    {
        return '/'.$this->pathPrefix().'/'.$this->slug;
    }

    /** Where the editor's saves go; the editor itself is at editPath(). */
    public function hostingPath(): string
    {
        return '/hosting/'.$this->pathPrefix().'/'.$this->slug;
    }

    public function editPath(): string
    {
        return $this->hostingPath().'/edit';
    }

    /** Everything Immersive's own page: admins only, no organizer, no approval (EventCollectionPolicy). */
    public function isCollection(): bool
    {
        return $this->kind === self::KIND_COLLECTION;
    }

    /** What people call it: "festival" or "collection". */
    public function noun(): string
    {
        return $this->kind;
    }

    /** What people call one of its parts: a festival's "edition", a collection's "list". */
    public function partNoun(): string
    {
        return $this->isCollection() ? 'list' : 'edition';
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
     * The order the page lists them in. A collection's lists go by position,
     * the order an admin put them in. A festival's editions all hold position
     * 0, so they go newest first: by start date (undated ones last), then
     * name, then the order they were made in.
     */
    public function editions(): HasMany
    {
        return $this->hasMany(CollectionEdition::class, 'collection_id')
            ->orderBy('position')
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

    /** Approved by a moderator, or made by an admin: not waiting, not sent back. */
    public function isApproved(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    /** Whether an edition holds a published listing: the other half of being public. */
    public function hasPublishedShow(): bool
    {
        return Event::query()
            ->where('status', Event::STATUS_PUBLISHED)
            ->whereIn('id', DB::table('collection_edition_event')
                ->select('event_id')
                ->whereIn('collection_edition_id', CollectionEdition::where('collection_id', $this->id)->select('id')))
            ->exists();
    }

    /** The page is public only once approved AND while an edition holds a published listing. */
    public function isPublic(): bool
    {
        return $this->isApproved() && $this->hasPublishedShow();
    }

    /**
     * The show half of isPublic(), for a list: `has_published_show` on every
     * row in one query; the status half is on the row already (see rowIsPublic).
     */
    public function scopeWithIsPublic(Builder $query): Builder
    {
        return $query->withExists(['editions as has_published_show' => fn ($editions) => $editions
            ->whereHas('events', fn ($events) => $events->where('status', Event::STATUS_PUBLISHED))]);
    }

    /** isPublic() for a row loaded withIsPublic(); a single row asks on its own. */
    public function rowIsPublic(): bool
    {
        return $this->isApproved() && (bool) ($this->has_published_show ?? $this->hasPublishedShow());
    }

    /** Only pages that open to visitors (the sitemap, old-address redirects). */
    public function scopePublic(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED)
            ->whereHas('editions.events', fn ($events) => $events->where('status', Event::STATUS_PUBLISHED));
    }

    /** Waiting in the approval queue. */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_REVIEW);
    }

    /** The festival pages a person keeps: those of the organizers they are on (Organizer::belongingTo). */
    public function scopeKeptBy(Builder $query, User $user): Builder
    {
        return $query->whereIn('editor_organizer_id', Organizer::belongingTo($user)->select('organizers.id'));
    }

    /** Whether this user's team keeps the page (not staff). Nobody's team keeps a collection. */
    public function isKeptBy(User $user): bool
    {
        if ($this->isCollection()) {
            return false;
        }

        $editor = $this->editor;

        return $editor !== null && $user->belongsToOrganization($editor);
    }

    /** The reason a moderator gave when sending it back, from the audit log (no column holds it). */
    public function rejectionReason(): ?string
    {
        if ($this->status !== self::STATUS_REJECTED) {
            return null;
        }

        $details = AuditLog::where('subject_type', $this->getMorphClass())
            ->where('subject_id', $this->id)
            ->where('action', 'collection.rejected')
            ->latest('id')
            ->value('details');

        return is_array($details) ? ($details['reason'] ?? null) : (json_decode((string) $details, true)['reason'] ?? null);
    }

    /**
     * Whether an address is out of reach: another collection goes by it
     * (either kind: one table, one unique slug; deleted ones included, though
     * they hold a released slug by then), or an
     * old address of something else reserves it.
     */
    public static function slugTaken(string $slug, string $kind, ?int $exceptId = null): bool
    {
        if (static::withTrashed()->where('slug', $slug)->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->exists()) {
            return true;
        }

        return SlugRedirect::pointsElsewhere(self::PATHS[$kind].'/'.$slug, (new self)->getMorphClass(), $exceptId);
    }

    /** A free address built from the name: the plain slug, else -2, -3... */
    public static function uniqueSlug(string $name, string $kind, ?int $exceptId = null): string
    {
        $base = Slug::base($name, self::PATHS[$kind]);
        $slug = $base;
        $count = 2;

        while (static::slugTaken($slug, $kind, $exceptId)) {
            $slug = $base.'-'.$count;
            $count++;
        }

        return $slug;
    }
}
