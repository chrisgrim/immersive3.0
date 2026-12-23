<?php

namespace App\Models;

use App\Support\Slug;
use Elastic\ScoutDriverPlus\Searchable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Organizer extends Model
{
    use HasFactory, Searchable;

    /**
     * User types considered "EI staff" for ownership-claim eligibility. An organizer
     * is only claimable if it was entered by staff (or has no owner) and no external
     * user is attached. NOTE: curators ('c') are intentionally NOT treated as staff —
     * revisit with Kathryn if EI ever pre-enters orgs under curator accounts.
     */
    public const STAFF_TYPES = ['a', 'm'];

    /** Set by the updating hook while a rename moves this organizer's address. */
    public ?string $renamedFromSlug = null;

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($organizer) {
            $organizer->slug = static::generateUniqueSlug($organizer->name);
        });

        static::updating(function ($organizer) {
            if ($organizer->isDirty('name')) {
                $organizer->slug = static::generateUniqueSlug($organizer->name, $organizer->id);
                $organizer->renamedFromSlug = $organizer->isDirty('slug') ? $organizer->getOriginal('slug') : null;
            }
        });

        // A rename keeps the old address as a redirect, and going back to an
        // earlier name drops that alias. Only renames: the admin slug swap in
        // moveEvents hands addresses over by its own rules.
        static::updated(function ($organizer) {
            if ($organizer->renamedFromSlug !== null) {
                SlugRedirect::remember('organizers/'.$organizer->renamedFromSlug, $organizer);
                SlugRedirect::forget('organizers/'.$organizer->slug, $organizer);
                $organizer->renamedFromSlug = null;
            }
        });

        // The owner (user_id) is always also a member with the owner role.
        // Most access checks read membership (organizer_user) only: hosting,
        // team search, the MCP whoami, the admin user list. An owner missing
        // from it could edit the organizer but not reach any of those, and a
        // "removed" owner kept access through user_id. Holding this here
        // covers every way ownership is set: creation, admin owner changes,
        // ownership claims, direct updates.
        static::saved(function ($organizer) {
            if ($organizer->wasRecentlyCreated || $organizer->wasChanged('user_id')) {
                $organizer->ensureOwnerMembership();
            }
        });
    }

    /**
     * Make the owner (user_id) an owner member. Idempotent; also repairs an
     * organizer whose owner went missing from organizer_user.
     */
    public function ensureOwnerMembership(): void
    {
        if (! $this->user_id) {
            return;
        }

        $this->users()->syncWithoutDetaching([$this->user_id => ['role' => 'owner']]);
        $this->users()->updateExistingPivot($this->user_id, ['role' => 'owner']);
    }

    /**
     * Generate a unique slug for the organizer
     */
    protected static function generateUniqueSlug($name, $excludeId = null)
    {
        // Slug::base() guarantees a non-empty base even for CJK / emoji /
        // symbol-only names, which Str::slug() alone reduces to ''.
        $baseSlug = Slug::base($name, 'organizer');
        $slug = $baseSlug;
        $counter = 1;

        // Keep checking until we find a unique slug
        while (static::slugExists($slug, $excludeId)) {
            $slug = $baseSlug.'-'.$counter;
            $counter++;
        }

        return $slug;
    }

    /**
     * Check if a slug is taken: by another organizer, or as an old address
     * of anything but this one.
     */
    public static function slugExists($slug, $excludeId = null)
    {
        $query = static::where('slug', $slug);

        if ($excludeId) {
            $query->where('id', '!=', $excludeId);
        }

        return $query->exists()
            || SlugRedirect::pointsElsewhere('organizers/'.$slug, (new static)->getMorphClass(), $excludeId);
    }

    protected $fillable = [
        'user_id', 'name', 'website', 'slug', 'description', 'rating', 'largeImagePath', 'thumbImagePath', 'instagramHandle', 'twitterHandle', 'facebookHandle', 'email', 'status', 'patreon', 'threadsHandle', 'blueskyHandle', 'linkedinUrl',
    ];

    /**
     * can_create_festivals is deliberately not fillable: an admin turns it on
     * through the MCP tool allow-festivals (App\Mcp\Tools\AllowFestivals),
     * which writes it with forceFill, and nothing else writes it.
     */
    protected $casts = ['can_create_festivals' => 'boolean'];

    /**
     * The organizers a person is on: a team row (organizer_user), or the owner
     * (organizers.user_id; always a member too since the saved hook, but not
     * on every old row). Subqueries, so it stays one statement wherever it is
     * used (the menu asks on every page).
     */
    public function scopeBelongingTo(Builder $query, User $user): Builder
    {
        return $query->where(fn ($mine) => $mine
            ->whereIn('organizers.id', fn ($member) => $member->select('organizer_id')->from('organizer_user')->where('user_id', $user->id))
            ->orWhere('organizers.user_id', $user->id));
    }

    /** Invited to make festival pages (see AllowFestivals). */
    public function allowsFestivals(): bool
    {
        return (bool) $this->can_create_festivals;
    }

    public function getRouteKeyName()
    {
        return 'slug';
    }

    public function publicPath(): string
    {
        return '/organizers/'.$this->slug;
    }

    public function toSearchableArray()
    {
        return [
            'name' => $this->name,
            'email' => $this->email,
            'priority' => 3,
            'published_at' => $this->published_at ? $this->published_at->format('Y-m-d H:i:s') : null,
        ];
    }

    public function shouldBeSearchable()
    {
        return $this->status == 'p';
    }

    public function isPublished()
    {
        return $this->status == 'p';
    }

    public function events()
    {
        return $this->hasMany(Event::class)->orderByDesc('updated_at');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function images()
    {
        return $this->morphMany(Image::class, 'imageable');
    }

    public function listedEvents()
    {
        return $this->hasMany(Event::class)->orderByDesc('updated_at')->where('archived', false);
    }

    public function archivedEvents()
    {
        return $this->hasMany(Event::class)->orderByDesc('updated_at')->where('archived', true);
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function users()
    {
        return $this->belongsToMany(User::class)
            ->withPivot('role')
            ->withTimestamps()
            ->as('membership');
    }

    public function allUsers()
    {
        return $this->users->merge([$this->owner]);
    }

    /**
     * Public followers (distinct from users()'s team-membership pivot above).
     * The table name must be explicit — Laravel's default alphabetical-join
     * convention would otherwise also resolve to 'organizer_user', colliding
     * with the team-membership pivot.
     */
    public function followers()
    {
        return $this->belongsToMany(User::class, 'organizer_followers')->withTimestamps();
    }

    /**
     * Follow this organizer for the current user. Idempotent even under a
     * concurrent double-request (e.g. two tabs) — insertOrIgnore is an atomic
     * DB-level "insert if not present", unlike syncWithoutDetaching's
     * check-then-insert, which can lose a race to the unique constraint and
     * throw instead of quietly no-op'ing.
     */
    public function follow(): void
    {
        DB::table('organizer_followers')->insertOrIgnore([
            'organizer_id' => $this->id,
            'user_id' => auth()->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Unfollow this organizer for the current user. Idempotent — detach() is a
     * no-op, not an error, when nothing exists to remove.
     */
    public function unfollow(): void
    {
        $this->followers()->detach(auth()->id());
    }

    public function isFollowed(): bool
    {
        $userId = auth()->id();

        if (! $userId) {
            return false;
        }

        return $this->followers()->where('organizer_followers.user_id', $userId)->exists();
    }

    public function getHandles()
    {
        $result = [];
        if ($this->instagramHandle) {
            array_push($result, "https://www.instagram.com/{$this->instagramHandle}");
        }
        if ($this->facebookHandle) {
            array_push($result, "https://www.facebook.com/{$this->facebookHandle}");
        }
        if ($this->twitterHandle) {
            array_push($result, "https://www.twitter.com/{$this->twitterHandle}");
        }
        if ($this->threadsHandle) {
            array_push($result, "https://www.threads.com/@{$this->threadsHandle}");
        }
        if ($this->blueskyHandle) {
            array_push($result, "https://bsky.app/profile/{$this->blueskyHandle}");
        }
        if ($this->linkedinUrl) {
            array_push($result, $this->linkedinUrl);
        }

        return $result;
    }

    /** Why an organizer with a festival cannot be deleted. */
    public const HOLDS_FESTIVAL = 'This organizer still has a festival page. Give it to another organizer or delete it first.';

    /** Whether a festival page belongs to this organizer. */
    public function holdsFestivals(): bool
    {
        return EventCollection::where('editor_organizer_id', $this->id)->exists();
    }

    /** Whether this organizer still makes or keeps a project. */
    public function holdsProjects(): bool
    {
        return Project::where('organizer_id', $this->id)->orWhere('editor_organizer_id', $this->id)->exists();
    }

    /**
     * Deletes the organizer and its own listings. Refused while it makes or
     * keeps a project: a project is never left without a company, so a
     * moderator reassigns those first. Another presenter's run of its show is
     * that presenter's listing and is never touched. Refused the same way
     * while it has a festival page: a festival always belongs to an organizer.
     */
    public function deleteOrganizer($organizer)
    {
        if ($organizer->holdsProjects()) {
            throw ValidationException::withMessages([
                'organizer' => 'This organizer still makes or keeps a show run. Reassign it first.',
            ]);
        }

        if ($organizer->holdsFestivals()) {
            throw ValidationException::withMessages(['organizer' => self::HOLDS_FESTIVAL]);
        }

        if ($organizer->users()->exists()) {
            $organizer->users()->detach();
        }
        $organizer->followers()->detach();
        // Only deleted festivals are left here: one restored later points at nobody rather than at a gone id.
        EventCollection::withTrashed()->where('editor_organizer_id', $organizer->id)->update(['editor_organizer_id' => null]);
        foreach ($organizer->events as $event) {
            $event->delete();
            // As any deleted listing: its requests withdrawn, an empty show run gone.
            app(\App\Actions\Projects\DissolveProject::class)->afterEventDeleted($event, auth()->user());
        }
        $organizer->delete();
    }

    public function scopeWithPaginatedEvents($query)
    {
        return $query->with(['events' => function ($query) {
            $query->where('status', 'p')
                ->where('archived', false)
                ->with(['category', 'genres', 'currentUserFavorite']) // Add relationships needed for the listings
                ->orderBy('created_at', 'desc')
                ->paginate(10);
        }]);
    }

    public function scopeWithUserRole($query)
    {
        if (! auth()->check()) {
            return $query;
        }

        return $query
            ->addSelect(['user_role' => function ($query) {
                $query->selectRaw("CASE 
                    WHEN organizers.user_id = ? THEN 'owner'
                    WHEN ? = 'a' THEN 'admin'
                    WHEN ? = 'm' THEN 'moderator'
                    ELSE (
                        SELECT role 
                        FROM organizer_user 
                        WHERE organizer_id = organizers.id 
                        AND user_id = ?
                    )
                    END", [
                    auth()->id(),
                    auth()->user()->type,
                    auth()->user()->type,
                    auth()->id(),
                ]);
            }]);
    }

    public function scopeWithDetails($query)
    {
        return $query->withPaginatedEvents()
            ->withUserRole();
    }

    public function nameChangeRequests()
    {
        return $this->morphMany(NameChangeRequest::class, 'requestable');
    }

    public function ownershipClaims()
    {
        return $this->hasMany(OwnershipClaim::class);
    }

    /**
     * Whether this organizer can be claimed by an external user. True only when the
     * record was entered by EI staff (or has no owner) and no external (non-staff)
     * user is attached — i.e. a pre-entered, externally-unowned organizer.
     */
    public function isClaimable(): bool
    {
        // Deactivated/deleted organizers are never claimable.
        if ($this->status === 'd') {
            return false;
        }

        // loadMissing keeps this safe to call on a model that wasn't eager-loaded
        // (and a no-op when it was), avoiding both N+1 surprises and null reads.
        $this->loadMissing(['owner', 'users']);

        // A real external owner makes it unclaimable; a staff owner or no owner is fine.
        if ($this->owner && ! in_array($this->owner->type, self::STAFF_TYPES, true)) {
            return false;
        }

        // No external (non-staff) member may already be attached.
        return ! $this->users->contains(
            fn ($user) => ! in_array($user->type, self::STAFF_TYPES, true)
        );
    }
}
