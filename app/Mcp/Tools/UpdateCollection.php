<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\Creation\HostCollectionController;
use App\Mcp\Tools\Concerns\AnswersCollections;
use App\Models\AuditLog;
use App\Models\EventCollection;
use App\Services\ImageIngestException;
use App\Services\RemoteImageIngest;
use App\Support\Collections\CollectionWriter;
use App\Support\PhotoGallery;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Change the name, the words at the top or the photo of a festival or collection page you can edit. Changes show on a live page at once, so confirm them with the user first. The address stays the same on a rename. Its shows are set with set-collection-shows. Changing the address, moving a festival to another organizer and deleting a page are done on the website (edit_url).')]
class UpdateCollection extends Tool
{
    use AnswersCollections;

    public function handle(Request $request): Response
    {
        $user = $request->user();
        $validated = $request->validate([
            'slug' => 'required|string|max:255',
            'name' => ['sometimes', 'required', 'string', 'max:255', 'regex:/[\p{L}\p{N}]/u'],
            'intro' => 'sometimes|nullable|string|max:20000',
            'image_url' => 'sometimes|required|url',
        ]);

        $collection = $this->editable($user, $validated['slug']);

        if (! $collection) {
            return Response::error(self::NO_SUCH_PAGE);
        }

        // The photo first: a refused download changes nothing at all.
        if (isset($validated['image_url']) && $refused = $this->photo($collection, $validated['image_url'])) {
            return Response::error($refused);
        }

        $words = [];
        if (isset($validated['name'])) {
            $words['name'] = trim($validated['name']);
        }
        if (array_key_exists('intro', $validated)) {
            $words['intro'] = CollectionWriter::cleanIntro($this->introHtml($validated['intro']));
        }

        if ($words !== []) {
            $collection->update($words);
            AuditLog::record($collection, 'collection.page_updated', $user, ['fields' => array_keys($words)]);
        }
        if (isset($validated['image_url'])) {
            AuditLog::record($collection, 'collection.photos_updated', $user);
        }

        return Response::json(['message' => 'Saved.', 'page' => $this->pageDetail($collection->refresh(), $user)]);
    }

    /** The page's one photo, saved as the website's editor saves it; why not, when it could not be. */
    private function photo(EventCollection $collection, string $url): ?string
    {
        try {
            $image = app(RemoteImageIngest::class)->fetch($url, 5 * 1024 * 1024);
        } catch (ImageIngestException $e) {
            return 'Image download failed: '.$e->getMessage().' Nothing was changed. The photo can be uploaded on the website instead: '.url($collection->editPath());
        }

        try {
            PhotoGallery::sync(
                $collection,
                HttpRequest::create('/', 'POST', [
                    'ranks' => [0],
                    'deletedImages' => $collection->images()->pluck('large_image_path')->toJson(),
                ], [], ['images' => [$image]]),
                'collection-images',
                fn () => [900, 1200],
                HostCollectionController::MAX_PHOTOS,
            );
        } finally {
            @unlink($image->getRealPath());
        }

        return null;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'slug' => $schema->string()->description('The page, from list-collections.')->required(),
            'name' => $schema->string()->description('A new name. The address stays.'),
            'intro' => $schema->string()->description('The words at the top: plain text, or simple HTML (p, h3, strong, a, ul). Replaces what is there; empty clears it.'),
            'image_url' => $schema->string()->description('Public https URL of a picture (jpeg/png/webp/avif, max 5 MB), cropped tall, 900x1200. Replaces the page\'s photo.'),
        ];
    }
}
