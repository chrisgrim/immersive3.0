<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Scopes\AdminScope;
use Illuminate\Support\Str;

class Genre extends Model
{
    use HasFactory;

    /**
     * What `admin` holds, the Type column of the admin Tags screen. It decides
     * two things about a tag: whether its name is a link on an event's page,
     * and whether it is offered in the search filters. Where a query asks
     * `admin = true` it means TYPE_ADMIN alone.
     */
    public const TYPE_GUEST = 0; // plain text, not in the filters

    public const TYPE_ADMIN = 1; // a link, and in the filters

    public const TYPE_LINK_ONLY = 2; // a link, but not in the filters

    public const TYPES = [self::TYPE_GUEST, self::TYPE_ADMIN, self::TYPE_LINK_ONLY];

    /**
    * What protected variables are allowed to be passed to the database
    *
    * @var array
    */
	protected $fillable = [
    	'name','admin', 'user_id', 'rank', 'slug'
    ];

    /**
     * The "booted" method of the model.
     *
     * @return void
     */
    protected static function booted()
    {
        static::addGlobalScope(new AdminScope);
    }
    
    /** Whether the tag's name links to its events on an event's page. */
    public function isLinked(): bool
    {
        return (int) $this->admin !== self::TYPE_GUEST;
    }

    /**
     * Each genre can belong to many Events
     *
     * @return \Illuminate\Database\Eloquent\Relations\belongsToMany
     */
    public function events() 
    {
    	return $this->belongsToMany(Event::class);
    }
    
    /**
     * This saves a new Genre type
     */
    public static function saveGenre($request) 
    {
        Genre::firstOrCreate([
            'slug' => Str::slug($request->name)
        ],
        [
            'name' => $request->name,
            'user_id' => auth()->user()->id,
            'admin' => true,
        ]);
    }

     /**
     * This updates a genre type
     */
    public function updateGenre($request) 
    {
        $this->update([
            'rank' => $request->rank,
            'name' => $request->name,
            'slug' => Str::slug($request->name),
            'user_id' => auth()->user()->id,
            'admin' => $request->admin,
        ]);
    }  

    public function images()
    {
        return $this->morphMany(Image::class, 'imageable');
    }

    /**
     * Save and sync genres for an event
     *
     * @param \App\Models\Event $event
     * @param array $genres
     * @return void
     */
    public static function saveGenres($event, $genres)
    {
        foreach ($genres as $content) {
            // Ensure $content is treated as a string and normalize it
            $name = is_array($content) ? $content['name'] : $content;
            $name = trim(ucfirst(strtolower($name))); // Normalize case and trim spaces

            Genre::firstOrCreate([
                'slug' => Str::slug($name)
            ],
            [
                'user_id' => auth()->user()->id,
                'name' => $name,
                'admin' => false,
            ]);
        }

        $newSync = Genre::whereIn('slug', collect($genres)->map(function ($item) {
            $name = is_array($item) ? $item['name'] : $item;
            return Str::slug(trim(strtolower($name))); // Normalize for lookup
        })->toArray())->get();

        $event->genres()->sync($newSync);

        // The event was saved — and so indexed — before this sync ran
        // (UpdateEventAction), with its previous genres; a pivot sync does
        // not touch the event, so nothing re-indexed it. Every tag added
        // after an event was last saved was invisible to the tag search
        // until some unrelated edit happened to refresh the document.
        // syncSearchIndex() re-reads the event, so the genre relation is
        // fresh, and batches to one reindex under UpdateEventAction.
        $event->syncSearchIndex();
    }
}
