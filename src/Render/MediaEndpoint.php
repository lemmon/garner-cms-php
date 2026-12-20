<?php

declare(strict_types=1);

namespace Garner\Render;

use Garner\Content\File;
use Garner\Content\ImageTransform;
use Garner\Content\MediaPublisher;
use Garner\Content\MediaRecords;
use Garner\Core\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Makes a missing copy in `public/media/` again when it is requested. Copies
 * are made while a page renders, so HTML served without a render (a page
 * cache, a CDN, a new release, another server) can link one that isn't on this
 * disk. The web server finds no file and hands the request to Garner, which
 * looks the copy up in MediaRecords and makes it from its record.
 *
 * Only a copy some render made has a record, so this never makes a size or
 * publishes a file that no template asked for.
 */
final class MediaEndpoint
{
    public function __construct(
        private readonly MediaPublisher $publisher,
        private readonly MediaRecords $records,
    ) {}

    /**
     * The copy for a `/media/<key>/<filename>` request, a redirect to the
     * source's original when the recorded copy can't be made, or null when the
     * path names no copy with a usable record (the request goes on to a 404).
     */
    public function respond(string $path, Request $request): ?Response
    {
        if (!in_array($request->method(), ['GET', 'HEAD'], true)) {
            return null;
        }

        $copy = $this->publisher->parseMediaPath($path);

        if ($copy === null) {
            return null;
        }

        [$key, $filename] = $copy;
        $originals = [];
        $fallbacks = [];

        foreach ($this->records->find($key, $filename) as $record) {
            $source = $this->records->source($record['source'], $this->publisher);

            if ($source === null) {
                continue;
            }

            try {
                $unchanged = $source->hash() === $record['source_hash'];
            } catch (Throwable) {
                // Unreadable to this process: try the copy's other records.
                continue;
            }

            // Checked on disk: a copy that can't be made leaves no file.
            if ($unchanged && $this->remake($source, $key, $filename, $record['recipe'])) {
                return $this->serve($request, $key, $filename, $source);
            }

            if ($unchanged && $record['recipe'] !== null) {
                $originals[] = [$source, $record['source_hash']];
            }

            $fallbacks[] = $source;
        }

        // Only once no record could make the copy: a derivative that can't be
        // made from an unchanged source (another pipeline version, a format the
        // host no longer writes, a failed render) falls back to the original,
        // as a render does, since the render that recorded it asked for an
        // image of exactly these bytes.
        foreach ($originals as [$source, $hash]) {
            $original = $this->publisher->fallbackUrl($source, $hash);

            if ($original !== null) {
                return StaticAssets::redirect($original);
            }
        }

        // Otherwise only to an original some render already published: the
        // endpoint never publishes bytes no template asked for.
        foreach ($fallbacks as $source) {
            $published = $this->publishedOriginal($source);

            if ($published !== null) {
                return StaticAssets::redirect($published);
            }
        }

        return null;
    }

    /**
     * The URL of the source's current original if a render published it, here
     * or on another server sharing the records (this endpoint then makes the
     * copy when the redirect arrives).
     */
    private function publishedOriginal(File $source): ?string
    {
        $published = $this->publisher->publishedUrl($source);

        if (
            $published !== null
            || !$this->records->has($source->hash(), $source->filename(), $source)
        ) {
            return $published;
        }

        return $this->publisher->mediaUrl($source->hash(), $source->filename());
    }

    private function serve(Request $request, string $key, string $filename, File $source): Response
    {
        $response = StaticAssets::fileResponse(
            $request,
            $this->publisher->mediaPath($key, $filename),
            $this->type($filename, $source),
            $key,
        );
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /**
     * Make the copy from an unchanged source's record, and report whether it
     * is on disk afterwards. Nothing is made when the record no longer
     * describes it: another pipeline version, a format the host can no longer
     * write, or a source that changed meanwhile. A failed render throws in
     * debug mode, so the image request shows why.
     *
     * @param array<string, mixed>|null $recipe
     */
    private function remake(File $source, string $key, string $filename, ?array $recipe): bool
    {
        if ($recipe === null) {
            // Copied only if the bytes still hash to the key, so a file
            // replaced a moment ago isn't published in its place.
            if ($source->filename() === $filename) {
                $this->publisher->republish($source, $key);
            }

            return is_file($this->publisher->mediaPath($key, $filename));
        }

        $transform = ImageTransform::fromRecipe($source, $this->publisher, $recipe);

        return $transform !== null
        && $transform->key() === $key
        && $transform->filename() === $filename
        && $this->publisher->make($transform);
    }

    private function type(string $filename, File $source): string
    {
        // The same types the web server and asset() serve (stylesheets,
        // scripts, fonts, images), so a rebuilt copy loads as its original does.
        return (
            StaticAssets::mimeType(pathinfo($filename, PATHINFO_EXTENSION)) ?? $source->mimeType()
        );
    }
}
