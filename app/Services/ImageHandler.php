<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\Laravel\Facades\Image;

class ImageHandler
{
    /**
     * Upload the four files of one picture (jpg and webp, full and thumb) and
     * return their paths, without making an images row. A gallery uploads
     * everything this way first, then writes its rows in one locked step.
     *
     * @return array{large_image_path: string, thumb_image_path: string}
     */
    public static function storeFiles($image, $model, $width, $height, $type): array
    {
        // Validate image
        $mimeType = $image->getMimeType();
        if (strpos($mimeType, 'image/') !== 0) {
            throw new \Exception('The file is not an image.');
        }

        // Get model ID and slug with fallbacks
        $modelId = uniqid();
        $modelSlug = $model->slug ?? Str::random(8);

        // Create directory using slug (or random string if no slug)
        $directory = "$type/$modelSlug";

        // Create filename using both ID and slug
        $fileName = "{$modelSlug}-{$modelId}";

        $imagePath = $image->getPathName();
        $image = Image::read($imagePath);

        // Process and save image in both jpg and webp formats
        $variants = [
            "$fileName.jpg" => [$width, $height, new JpegEncoder(quality: 75)],
            "$fileName.webp" => [$width, $height, new WebpEncoder(quality: 75)],
            "$fileName-thumb.jpg" => [$width / 2, $height / 2, new JpegEncoder(quality: 75)],
            "$fileName-thumb.webp" => [$width / 2, $height / 2, new WebpEncoder(quality: 75)],
        ];

        // The disk doesn't throw, so a failed write only returns false. Check
        // every one: a row is saved only once all four files are stored, and a
        // half-finished upload is cleaned up rather than left pointing nowhere.
        $disk = Storage::disk('digitalocean');
        $written = [];
        foreach ($variants as $name => [$w, $h, $encoder]) {
            $path = "/public/$directory/$name";
            $encoded = (clone $image)->cover($w, $h)->encode($encoder);
            if (! $disk->put($path, (string) $encoded)) {
                if ($written) {
                    $disk->delete($written);
                }
                Log::error("Image upload failed: $path did not upload", ['written' => $written]);
                // A 422 on the upload's own field, so the form shows it beside the
                // picture (the event editor names that field "images"). The storage
                // error itself reaches Sentry through the disk's 'report' setting.
                throw \Illuminate\Validation\ValidationException::withMessages([
                    $type === 'event-images' ? 'images' : 'image' => "The picture couldn't be saved. Please try again.",
                ]);
            }
            $written[] = $path;
        }

        return [
            'large_image_path' => "$directory/$fileName.webp",
            'thumb_image_path' => "$directory/{$fileName}-thumb.webp",
        ];
    }

    /** Remove the files storeFiles() wrote, for an upload that will not be kept. */
    public static function deleteStoredFiles(array $paths): void
    {
        $files = [];
        foreach (['large_image_path', 'thumb_image_path'] as $key) {
            if (! empty($paths[$key])) {
                $base = preg_replace('/\.(webp|jpg)$/', '', $paths[$key]);
                $files[] = "/public/{$base}.webp";
                $files[] = "/public/{$base}.jpg";
            }
        }
        if ($files) {
            Storage::disk('digitalocean')->delete($files);
        }
    }

    public static function saveImage($image, $model, $width, $height, $type, $rank = 0)
    {
        // Always ensure rank is an integer
        $rank = (int) $rank;

        ['large_image_path' => $large, 'thumb_image_path' => $thumb] = static::storeFiles($image, $model, $width, $height, $type);

        // Create the image with specified rank
        $createdImage = $model->images()->create([
            'large_image_path' => $large,
            'thumb_image_path' => $thumb,
            'rank' => $rank,
        ]);

        // Only update the main event image fields if this is the primary image (rank 0)
        $table = $model->getTable();
        $hasImageColumns = \Schema::hasColumns($table, ['largeImagePath', 'thumbImagePath']);

        if ($hasImageColumns && $rank === 0) {
            $model->largeImagePath = $large;
            $model->thumbImagePath = $thumb;
            $model->save();
        }

        return $createdImage;
    }

    /**
     * Swap pictures without ever leaving the model with none: the new upload is
     * saved first, and the old ones are removed only once it is stored. If the
     * upload fails, saveImage throws and the old pictures stay as they were.
     */
    public static function replaceImage($old, $upload, $model, $width, $height, $type, $rank = 0)
    {
        $old = $old instanceof \Illuminate\Database\Eloquent\Model ? [$old] : collect($old)->all();

        $created = static::saveImage($upload, $model, $width, $height, $type, $rank);

        // The new picture is in. A leftover old file is only clutter, so a
        // failed clean-up is reported and never undoes the upload, but the
        // old row still goes, or the model would show two pictures.
        foreach ($old as $image) {
            try {
                static::deleteImage($image);
            } catch (\Throwable $e) {
                report($e);
                $image->delete();
            }
        }

        return $created;
    }

    public static function deleteImage($image)
    {
        // Validate image path has proper subdirectory structure (type-images/slug/filename)
        $pathParts = explode('/', $image->large_image_path);
        if (count($pathParts) < 3 || ! str_ends_with($pathParts[0], '-images')) {
            throw new \Exception('Invalid image path structure');
        }

        // Get the base path without extension
        $basePath = preg_replace('/\.(webp|jpg)$/', '', $image->large_image_path);
        $baseThumbPath = preg_replace('/\.(webp|jpg)$/', '', $image->thumb_image_path);

        // Ensure we're not in a root directory
        $directory = dirname("/public/{$image->large_image_path}");
        if ($directory === '/public' || preg_match('|^/public/[^/]+-images$|', $directory)) {
            throw new \Exception('Cannot delete from root directory');
        }

        // Another row, or an event's or organizer's main-image columns, can
        // point at the very same file (a duplicated or restored listing).
        // Then only this row goes; the files stay for the other owner.
        $sharedElsewhere = \App\Models\Image::where('id', '!=', $image->id)
            ->where(fn ($q) => $q->where('large_image_path', $image->large_image_path)
                ->orWhere('thumb_image_path', $image->thumb_image_path))
            ->exists()
            || \App\Models\Event::withoutGlobalScopes()->withTrashed()
                ->where(fn ($q) => $q->where('largeImagePath', $image->large_image_path)
                    ->orWhere('thumbImagePath', $image->thumb_image_path))
                ->when($image->imageable_type === \App\Models\Event::class, fn ($q) => $q->where('id', '!=', $image->imageable_id))
                ->exists()
            || \App\Models\Organizer::withoutGlobalScopes()
                ->where(fn ($q) => $q->where('largeImagePath', $image->large_image_path)
                    ->orWhere('thumbImagePath', $image->thumb_image_path))
                ->when($image->imageable_type === \App\Models\Organizer::class, fn ($q) => $q->where('id', '!=', $image->imageable_id))
                ->exists()
            || \App\Models\Project::withTrashed()
                ->where(fn ($q) => $q->where('largeImagePath', $image->large_image_path)
                    ->orWhere('thumbImagePath', $image->thumb_image_path))
                ->when($image->imageable_type === \App\Models\Project::class, fn ($q) => $q->where('id', '!=', $image->imageable_id))
                ->exists()
            || \App\Models\Venue::query()
                ->where(fn ($q) => $q->where('largeImagePath', $image->large_image_path)
                    ->orWhere('thumbImagePath', $image->thumb_image_path))
                ->when($image->imageable_type === \App\Models\Venue::class, fn ($q) => $q->where('id', '!=', $image->imageable_id))
                ->exists();

        // Delete all image formats
        if (! $sharedElsewhere) {
            Storage::disk('digitalocean')->delete([
                "/public/{$basePath}.webp",
                "/public/{$basePath}.jpg",
                "/public/{$baseThumbPath}.webp",
                "/public/{$baseThumbPath}.jpg",
            ]);
        }

        // Get the parent model before deleting the image
        $parent = $image->imageable;

        // Store the rank before deleting
        $imageRank = $image->rank;

        // Delete the image record from database
        $image->delete();

        // If parent model has image path columns, only clear them if this was the main image (rank 0)
        // and they still point at it: after replaceImage they already show the new one.
        if ($parent && \Schema::hasColumns($parent->getTable(), ['largeImagePath', 'thumbImagePath']) && $imageRank === 0
            && $parent->largeImagePath === $image->large_image_path) {
            $parent->update([
                'largeImagePath' => null,
                'thumbImagePath' => null,
            ]);
        }

        // No folder clean-up: Spaces has no real folders (an empty prefix simply
        // is not there), and listing then deleting one could remove files another
        // save was writing into the same folder at that moment.
    }

    public static function updateImages($model, $currentImages)
    {
        if ($currentImages) {
            $existingImages = $model->images->pluck('large_image_path', 'id')->toArray();
            $currentImagePaths = array_column($currentImages, 'url');

            $imagesToDelete = array_diff($existingImages, $currentImagePaths);

            foreach ($imagesToDelete as $id => $imagePath) {
                $image = $model->images()->find($id);
                if ($image) {
                    self::deleteImage($image);
                }
            }

            foreach ($currentImages as $index => $currentImage) {
                $image = $model->images()->where('large_image_path', $currentImage['url'])->first();
                if ($image) {
                    $image->rank = $currentImage['rank'];
                    $image->save();
                }
            }
        }
    }

    public static function finalize($model, $slug, $type)
    {
        $images = $model->images;
        $originalDirectories = [];

        foreach ($images as $image) {
            $newDirectory = "$type-images/$slug-final";
            $currentPath = $image->large_image_path;
            $currentDirectory = dirname($currentPath);
            $originalDirectories[] = $currentDirectory;

            // Extract the original filename part
            $originalFileName = basename($currentPath, '.webp');
            $modelId = uniqid();
            $newFileName = "$slug-$modelId";

            // Ensure the directory exists
            if (! Storage::disk('digitalocean')->exists("/public/$newDirectory")) {
                Storage::disk('digitalocean')->makeDirectory("/public/$newDirectory");
            }

            // Copy all image files with proper paths
            try {
                // Copy large webp
                if (Storage::disk('digitalocean')->exists("/public/$currentPath")) {
                    Storage::disk('digitalocean')->copy(
                        "/public/$currentPath",
                        "/public/$newDirectory/$newFileName.webp"
                    );
                }

                // Copy large jpg
                $currentJpgPath = preg_replace('/\.webp$/', '.jpg', $currentPath);
                if (Storage::disk('digitalocean')->exists("/public/$currentJpgPath")) {
                    Storage::disk('digitalocean')->copy(
                        "/public/$currentJpgPath",
                        "/public/$newDirectory/$newFileName.jpg"
                    );
                }

                // Copy thumb webp
                if (Storage::disk('digitalocean')->exists("/public/$image->thumb_image_path")) {
                    Storage::disk('digitalocean')->copy(
                        "/public/$image->thumb_image_path",
                        "/public/$newDirectory/$newFileName-thumb.webp"
                    );
                }

                // Copy thumb jpg
                $thumbJpgPath = preg_replace('/\.webp$/', '.jpg', $image->thumb_image_path);
                if (Storage::disk('digitalocean')->exists("/public/$thumbJpgPath")) {
                    Storage::disk('digitalocean')->copy(
                        "/public/$thumbJpgPath",
                        "/public/$newDirectory/$newFileName-thumb.jpg"
                    );
                }

                // The row moves only once its files have: a copy that failed
                // leaves the row, and so the folder it points into, untouched.
                static::assertCopied([
                    ["/public/$currentPath", "/public/$newDirectory/$newFileName.webp"],
                    ["/public/$currentJpgPath", "/public/$newDirectory/$newFileName.jpg"],
                    ["/public/$image->thumb_image_path", "/public/$newDirectory/$newFileName-thumb.webp"],
                    ["/public/$thumbJpgPath", "/public/$newDirectory/$newFileName-thumb.jpg"],
                ], $image->id);

                // Update the image record with new paths
                $image->update([
                    'large_image_path' => "$newDirectory/$newFileName.webp",
                    'thumb_image_path' => "$newDirectory/$newFileName-thumb.webp",
                ]);

                // Update model image columns if they exist
                $table = $model->getTable();
                $hasImageColumns = \Schema::hasColumns($table, ['largeImagePath', 'thumbImagePath']);
                if ($hasImageColumns && $image->rank === 0) {
                    $model->largeImagePath = "$newDirectory/$newFileName.webp";
                    $model->thumbImagePath = "$newDirectory/$newFileName-thumb.webp";
                    $model->save();
                }
            } catch (\Exception $e) {
                report($e);
                \Log::error('Failed to copy image: '.$e->getMessage());
            }
        }

        // Clean up original directories after all files are copied
        $uniqueDirectories = array_unique($originalDirectories);
        foreach ($uniqueDirectories as $directory) {
            static::deleteDirectoryIfUnused($directory);
        }
    }

    /**
     * Delete an image directory (a path under /public, as image rows store
     * it) once nothing points into it any more. Directories are named from
     * slugs, and a slug a deleted event gave up can be taken by another
     * listing or come back with a restore, so one directory can hold more
     * than one owner's files. Deleting it while any image row, or an event's
     * or organizer's main-image columns, still points there would take those
     * pictures with it.
     */
    public static function deleteDirectoryIfUnused(string $directory): void
    {
        // Only ever an owner's own folder, "<type>-images/<name>". A path
        // with no folder in it makes dirname() give "." or "", and
        // "/public/." is the whole public/ tree.
        if (! preg_match('#^[a-z0-9-]+-images/(?!\.{1,2}$)[^/]+$#i', $directory)) {
            Log::warning("Refused to delete image directory '{$directory}': not an owner folder");

            return;
        }

        $prefix = $directory.'/';
        $pointsHere = fn ($query, string $column) => $query->where($column, 'like', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix).'%');

        $inUse = $pointsHere(\App\Models\Image::query(), 'large_image_path')->exists()
            || $pointsHere(\App\Models\Image::query(), 'thumb_image_path')->exists()
            || $pointsHere(\App\Models\Event::withoutGlobalScopes()->withTrashed(), 'largeImagePath')->exists()
            || $pointsHere(\App\Models\Organizer::withoutGlobalScopes(), 'largeImagePath')->exists()
            || $pointsHere(\App\Models\Project::withTrashed(), 'largeImagePath')->exists()
            || $pointsHere(\App\Models\EventCollection::withTrashed(), 'largeImagePath')->exists()
            || $pointsHere(\App\Models\Venue::query(), 'largeImagePath')->exists();

        if ($inUse) {
            return;
        }

        try {
            if (Storage::disk('digitalocean')->exists("/public/$directory")) {
                Storage::disk('digitalocean')->deleteDirectory("/public/$directory");
            }
        } catch (\Exception $e) {
            report($e);
            Log::error("Error deleting directory /public/$directory: {$e->getMessage()}");
        }
    }

    /**
     * Throw unless the main image landed and every other source that exists
     * has its copy. The disk returns false rather than throwing when a copy
     * fails, and a row repointed at a copy that never landed is how an
     * original folder came to be deleted with its only files in it.
     *
     * @param  array<int, array{0: string, 1: string}>  $pairs  [from, to]; the first is the main image
     */
    private static function assertCopied(array $pairs, $imageId): void
    {
        $disk = Storage::disk('digitalocean');

        foreach ($pairs as $i => [$from, $to]) {
            $mustExist = $i === 0 || $disk->exists($from);
            if ($mustExist && ! $disk->exists($to)) {
                throw new \RuntimeException("Image {$imageId}: {$from} was not copied to {$to}; left where it is.");
            }
        }
    }

    /**
     * Duplicate images for a new model (used during event duplication)
     */
    public static function duplicateImages($originalModel, $newModel, $type)
    {
        if (! $originalModel->images()->exists()) {
            return;
        }

        foreach ($originalModel->images as $originalImage) {
            $modelId = uniqid();
            $newSlug = $newModel->slug ?? Str::random(8);
            $newDirectory = "$type-images/$newSlug";
            $newFileName = "$newSlug-$modelId";

            $disk = Storage::disk('digitalocean');
            $largeJpgPath = preg_replace('/\.webp$/', '.jpg', $originalImage->large_image_path);
            $thumbJpgPath = preg_replace('/\.webp$/', '.jpg', $originalImage->thumb_image_path);
            // [from, to]; the first is the main image (see assertCopied)
            $pairs = [
                ["/public/$originalImage->large_image_path", "/public/$newDirectory/$newFileName.webp"],
                ["/public/$originalImage->thumb_image_path", "/public/$newDirectory/$newFileName-thumb.webp"],
                ["/public/$largeJpgPath", "/public/$newDirectory/$newFileName.jpg"],
                ["/public/$thumbJpgPath", "/public/$newDirectory/$newFileName-thumb.jpg"],
            ];

            $copied = false;

            try {
                // The new row points at the two WebPs, so without them there is
                // nothing to show: skip the image rather than save a broken one.
                if (! $disk->exists($pairs[0][0]) || ! $disk->exists($pairs[1][0])) {
                    Log::warning("Image {$originalImage->id} not duplicated: its WebP files are missing", [
                        'large' => $pairs[0][0],
                        'thumb' => $pairs[1][0],
                    ]);

                    continue;
                }

                // Ensure destination directory exists
                if (! $disk->exists("/public/$newDirectory")) {
                    $disk->makeDirectory("/public/$newDirectory");
                }

                // The JPEG fallbacks are optional; copy whichever exist.
                foreach ($pairs as [$from, $to]) {
                    if ($disk->exists($from)) {
                        $disk->copy($from, $to);
                    }
                }

                // copy() can report failure by returning false instead of
                // throwing, so check the files really arrived.
                try {
                    self::assertCopied($pairs, $originalImage->id);
                } catch (\RuntimeException $e) {
                    $disk->delete(array_column($pairs, 1));

                    throw $e;
                }

                // Create new image record for the duplicated model
                $newImage = $newModel->images()->create([
                    'large_image_path' => "$newDirectory/$newFileName.webp",
                    'thumb_image_path' => "$newDirectory/$newFileName-thumb.webp",
                    'rank' => $originalImage->rank,
                ]);

                // Update model image columns if this is the primary image (rank 0)
                $table = $newModel->getTable();
                $hasImageColumns = \Schema::hasColumns($table, ['largeImagePath', 'thumbImagePath']);
                if ($hasImageColumns && $originalImage->rank === 0) {
                    $newModel->largeImagePath = "$newDirectory/$newFileName.webp";
                    $newModel->thumbImagePath = "$newDirectory/$newFileName-thumb.webp";
                    $newModel->save();
                }

                $copied = true;
            } catch (\Exception $e) {
                report($e);
                Log::error("Failed to duplicate image {$originalImage->id}: ".$e->getMessage());
            } finally {
                // The copy starts with the original's picture columns
                // (Event::duplicate replicates them), so a main picture that
                // was skipped must not leave them pointing at the original.
                if (! $copied && $originalImage->rank === 0
                    && \Schema::hasColumns($newModel->getTable(), ['largeImagePath', 'thumbImagePath'])) {
                    $newModel->largeImagePath = null;
                    $newModel->thumbImagePath = null;
                    $newModel->save();
                }
            }
        }
    }

    public static function moveImagesForNewSlug($model, $oldSlug, $newSlug, $type)
    {

        if ($model->images()->exists()) {
            foreach ($model->images as $index => $image) {

                $currentDirectory = dirname($image->large_image_path);
                $newDirectory = str_replace($oldSlug, $newSlug, $currentDirectory);

                $modelId = uniqid();
                $newFileName = "$newSlug-$modelId";

                try {
                    // Check if source files exist
                    $largeWebpExists = Storage::disk('digitalocean')->exists("/public/$image->large_image_path");
                    $largeJpgPath = preg_replace('/\.webp$/', '.jpg', $image->large_image_path);
                    $largeJpgExists = Storage::disk('digitalocean')->exists("/public/$largeJpgPath");
                    $thumbWebpExists = Storage::disk('digitalocean')->exists("/public/$image->thumb_image_path");
                    $thumbJpgPath = preg_replace('/\.webp$/', '.jpg', $image->thumb_image_path);
                    $thumbJpgExists = Storage::disk('digitalocean')->exists("/public/$thumbJpgPath");

                    // Log a warning if any source files are missing
                    if (! $largeWebpExists || ! $largeJpgExists || ! $thumbWebpExists || ! $thumbJpgExists) {
                        Log::warning("Some source files missing for image {$image->id}", [
                            'largeWebp' => $largeWebpExists,
                            'largeJpg' => $largeJpgExists,
                            'thumbWebp' => $thumbWebpExists,
                            'thumbJpg' => $thumbJpgExists,
                        ]);
                    }

                    // Ensure destination directory exists
                    if (! Storage::disk('digitalocean')->exists("/public/$newDirectory")) {
                        Storage::disk('digitalocean')->makeDirectory("/public/$newDirectory");
                    }

                    // Copy files
                    if ($largeWebpExists) {
                        Storage::disk('digitalocean')->copy(
                            "/public/$image->large_image_path",
                            "/public/$newDirectory/$newFileName.webp"
                        );
                    }

                    if ($largeJpgExists) {
                        Storage::disk('digitalocean')->copy(
                            "/public/$largeJpgPath",
                            "/public/$newDirectory/$newFileName.jpg"
                        );
                    }

                    if ($thumbWebpExists) {
                        Storage::disk('digitalocean')->copy(
                            "/public/$image->thumb_image_path",
                            "/public/$newDirectory/$newFileName-thumb.webp"
                        );
                    }

                    if ($thumbJpgExists) {
                        Storage::disk('digitalocean')->copy(
                            "/public/$thumbJpgPath",
                            "/public/$newDirectory/$newFileName-thumb.jpg"
                        );
                    }

                    // The row moves only once its files have (see finalize).
                    static::assertCopied([
                        ["/public/$image->large_image_path", "/public/$newDirectory/$newFileName.webp"],
                        ["/public/$largeJpgPath", "/public/$newDirectory/$newFileName.jpg"],
                        ["/public/$image->thumb_image_path", "/public/$newDirectory/$newFileName-thumb.webp"],
                        ["/public/$thumbJpgPath", "/public/$newDirectory/$newFileName-thumb.jpg"],
                    ], $image->id);

                    // Update image record
                    $oldLargePath = $image->large_image_path;

                    $image->update([
                        'large_image_path' => "$newDirectory/$newFileName.webp",
                        'thumb_image_path' => "$newDirectory/$newFileName-thumb.webp",
                    ]);

                    // Update model image columns if needed
                    $table = $model->getTable();
                    $hasImageColumns = \Schema::hasColumns($table, ['largeImagePath', 'thumbImagePath']);
                    if ($hasImageColumns && $image->rank === 0) {
                        $model->largeImagePath = "$newDirectory/$newFileName.webp";
                        $model->thumbImagePath = "$newDirectory/$newFileName-thumb.webp";
                        $model->save();
                    }
                } catch (\Exception $e) {
                    report($e);
                    Log::error("Error processing image {$image->id}: {$e->getMessage()}");
                }
            }

            // Only delete original directories after all images are processed
            $processedDirectories = [];

            foreach ($model->images as $image) {
                $originalDirectory = str_replace($newSlug, $oldSlug, dirname($image->large_image_path));
                if (! in_array($originalDirectory, $processedDirectories)) {
                    $processedDirectories[] = $originalDirectory;
                    static::deleteDirectoryIfUnused($originalDirectory);
                }
            }
        }
    }
}
