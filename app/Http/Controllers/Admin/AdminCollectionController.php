<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\EventCollection;
use App\Models\Organizer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Festival pages are made here, by admins only, and handed to the organizer
 * that keeps them (EventCollectionPolicy). Moderators can see the list; the
 * page itself is edited at /hosting/series/{slug}/edit.
 */
class AdminCollectionController extends Controller
{
    public function index(Request $request)
    {
        return EventCollection::with('editor:id,name')
            ->withCount('editions')
            ->withIsPublic()
            ->when($request->keywords, fn ($query, $keywords) => $query->where('name', 'like', '%'.addcslashes($keywords, '\\%_').'%'))
            ->orderBy('name')
            ->paginate(20)
            ->through(fn (EventCollection $collection) => $this->present($collection));
    }

    public function store(Request $request)
    {
        $this->authorize('create', EventCollection::class);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', 'regex:/[\p{L}\p{N}]/u'],
            'kind' => ['sometimes', 'string', Rule::in(EventCollection::KINDS)],
            'editor_organizer_id' => ['nullable', 'integer', 'exists:organizers,id'],
            'slug' => ['nullable', 'string', 'max:255', 'regex:'.EventCollection::SLUG_PATTERN],
        ]);

        $slug = ! empty($validated['slug']) ? $validated['slug'] : EventCollection::uniqueSlug($validated['name']);

        try {
            $collection = DB::transaction(function () use ($validated, $request, $slug) {
                if (EventCollection::slugTaken($slug)) {
                    throw ValidationException::withMessages(['slug' => self::taken($slug)]);
                }

                $collection = EventCollection::create([
                    'kind' => $validated['kind'] ?? EventCollection::KIND_FESTIVAL,
                    'name' => trim($validated['name']),
                    'slug' => $slug,
                    'editor_organizer_id' => $validated['editor_organizer_id'] ?? null,
                    'created_by' => $request->user()->id,
                ]);

                AuditLog::record($collection, 'collection.created', $request->user(), ['editor_organizer_id' => $collection->editor_organizer_id]);

                return $collection;
            });
        } catch (UniqueConstraintViolationException) {
            // Two admins at once: the second finds the address taken after all.
            throw ValidationException::withMessages(['slug' => self::taken($slug)]);
        }

        return response()->json(['collection' => $this->present($collection->load('editor:id,name')->loadCount('editions'))], 201);
    }

    /** Its name, address and who keeps the page. */
    public function update(Request $request, EventCollection $collection)
    {
        $this->authorize('update', $collection);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', 'regex:/[\p{L}\p{N}]/u'],
            'editor_organizer_id' => ['sometimes', 'nullable', 'integer', 'exists:organizers,id'],
            'slug' => ['sometimes', 'required', 'string', 'max:255', 'regex:'.EventCollection::SLUG_PATTERN],
        ]);

        if (isset($validated['name'])) {
            $validated['name'] = trim($validated['name']);
        }

        if (isset($validated['editor_organizer_id']) && ! Organizer::whereKey($validated['editor_organizer_id'])->exists()) {
            throw ValidationException::withMessages(['editor_organizer_id' => 'That organizer does not exist.']);
        }

        try {
            // One transaction under a lock on the row: the address check, the
            // write, the redirect the updated hook keeps for the old address
            // and the audit row land together, and two admins' edits queue up.
            $collection = DB::transaction(function () use ($request, $validated, $collection) {
                $collection = EventCollection::whereKey($collection->id)->lockForUpdate()->firstOrFail();

                if (isset($validated['slug']) && $validated['slug'] !== $collection->slug && EventCollection::slugTaken($validated['slug'], $collection->id)) {
                    throw ValidationException::withMessages(['slug' => self::taken($validated['slug'])]);
                }

                $before = $collection->only(array_keys($validated));
                $collection->update($validated);

                if ($collection->wasChanged()) {
                    AuditLog::record($collection, 'collection.updated', $request->user(), ['before' => $before, 'after' => $collection->only(array_keys($validated))]);
                }

                return $collection;
            });
        } catch (UniqueConstraintViolationException) {
            // Two admins at once: the second finds the address taken after all.
            throw ValidationException::withMessages(['slug' => self::taken($validated['slug'] ?? $collection->slug)]);
        }

        return response()->json(['collection' => $this->present($collection->load('editor:id,name')->loadCount('editions'))]);
    }

    private static function taken(string $slug): string
    {
        return "The address \"{$slug}\" is taken.";
    }

    /** Taken off the site; its editions and picks stay with the soft-deleted row, so a restore is possible. */
    public function destroy(Request $request, EventCollection $collection)
    {
        $this->authorize('delete', $collection);

        $collection->delete();

        AuditLog::record($collection, 'collection.deleted', $request->user());

        return response()->json(['deleted' => true]);
    }

    /** @return array<string, mixed> */
    private function present(EventCollection $collection): array
    {
        return [
            'id' => $collection->id,
            'kind' => $collection->kind,
            'name' => $collection->name,
            'slug' => $collection->slug,
            'public_url' => $collection->publicPath(),
            'edit_url' => '/hosting/'.EventCollection::PATH_PREFIX.'/'.$collection->slug.'/edit',
            'editions_count' => $collection->editions_count,
            'editor' => $collection->editor?->only(['id', 'name']),
            // From the list query (withIsPublic); a single row asks on its own.
            'is_public' => (bool) ($collection->is_public ?? $collection->isPublic()),
        ];
    }
}
