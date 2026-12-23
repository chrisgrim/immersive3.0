<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Genre;
use App\Services\ImageHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminGenreController extends Controller
{
    public function index(Request $request)
    {
        $query = Genre::query()
            ->withoutGlobalScope('admin')
            ->with('images');

        // Apply search filter
        if ($request->filled('search')) {
            $query->where('name', 'like', '%'.$request->search.'%');
        }

        // Apply type filter
        if ($request->filled('type')) {
            $query->where('admin', $request->type);
        }

        // Apply sorting
        $sortField = $request->input('sort_field', 'name');
        $sortDirection = $request->input('sort_direction', 'asc');

        // Handle special sort cases with name as secondary sort
        if (in_array($sortField, ['created_at', 'rank'])) {
            $query->orderBy($sortField, $sortDirection)
                ->orderBy('name', 'asc');
        } else {
            $query->orderBy($sortField, $sortDirection)
                ->orderBy('name', 'asc');
        }

        return $query->paginate(40);
    }

    public function store(Request $request)
    {
        $this->typeAsNumber($request);

        $request->validate([
            'name' => 'required|string|max:255|unique:genres,name',
            'rank' => 'integer|min:0',
            'admin' => Rule::in(Genre::TYPES),
            'image' => 'nullable|file|mimes:jpeg,png,jpg,webp,avif|max:8192',
        ]);

        // All or nothing: a failed picture upload leaves no genre behind
        $genre = DB::transaction(function () use ($request) {
            $genre = Genre::create([
                'name' => $request->name,
                'slug' => Str::slug($request->name),
                'rank' => $request->rank ?? 0,
                'admin' => $request->admin ?? true,
                'user_id' => auth()->user()->id,
            ]);

            if ($request->hasFile('image')) {
                ImageHandler::saveImage(
                    $request->file('image'),
                    $genre,
                    400,  // icon size
                    400,
                    'genre-images'
                );
            }

            return $genre;
        });

        return response()->json($genre->fresh()->load('images'), 201);
    }

    public function update(Request $request, Genre $genre)
    {
        $this->typeAsNumber($request);

        // If only updating rank
        if ($request->has('rank') && count($request->all()) === 1) {
            $request->validate([
                'rank' => 'required|integer|min:0',
            ]);

            $genre->update(['rank' => $request->rank]);

            return response()->json($genre->fresh()->load('images'));
        }

        // If only updating admin status
        if ($request->has('admin') && count($request->all()) === 1) {
            $request->validate([
                'admin' => ['required', Rule::in(Genre::TYPES)],
            ]);

            $genre->update(['admin' => (int) $request->admin]);
            // The filters keep their list for an hour; a changed type shows at once.
            Cache::forget('active-genres');

            return response()->json($genre->fresh()->load('images'));
        }

        // If only updating name
        if ($request->has('name') && count($request->all()) === 1) {
            $request->validate([
                'name' => 'required|string|max:255|unique:genres,name,'.$genre->id,
            ]);

            $genre->update([
                'name' => $request->name,
                'slug' => Str::slug($request->name),
            ]);

            return response()->json($genre->fresh()->load('images'));
        }

        // Handle image upload
        if ($request->hasFile('image')) {
            $request->validate([
                'image' => 'required|file|mimes:jpeg,png,jpg,webp,avif|max:8192',
            ]);

            // Save the new image, then remove the old ones
            ImageHandler::replaceImage(
                $genre->images()->get(),
                $request->file('image'),
                $genre,
                400,  // icon size
                400,
                'genre-images'
            );

            return response()->json($genre->fresh()->load('images'));
        }

        // Full update
        $request->validate([
            'name' => 'required|string|max:255|unique:genres,name,'.$genre->id,
            'rank' => 'required|integer|min:0',
            'admin' => ['required', Rule::in(Genre::TYPES)],
        ]);

        $genre->updateGenre($request);
        Cache::forget('active-genres');

        return response()->json($genre->fresh()->load('images'));
    }

    public function destroy(Genre $genre)
    {
        // Guard against orphaning event_genre pivot rows (Genre has no SoftDeletes).
        if ($genre->events()->count() > 0) {
            return response()->json([
                'message' => 'Cannot delete genre because it has associated events. Please remove all events from this genre first.',
                'error' => 'GENRE_HAS_EVENTS',
            ], 422);
        }

        $genre->delete();

        return response()->json(['message' => 'Genre deleted successfully']);
    }

    /** `admin` was once true or false: Admin and Guest, sent either way. */
    private function typeAsNumber(Request $request): void
    {
        if (is_bool($request->input('admin'))) {
            $request->merge(['admin' => (int) $request->input('admin')]);
        }
    }
}
