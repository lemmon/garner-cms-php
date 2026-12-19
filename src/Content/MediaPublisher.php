<?php

declare(strict_types=1);

namespace Garner\Content;

use Closure;
use Garner\Core\MutesWarnings;
use RuntimeException;
use Throwable;

/**
 * Publishes page-owned files into the public media directory and resolves their
 * public URLs. Content files live outside the web root (under `routes/`), so a
 * file is materialised into `public/media/<hash>/<filename>` the first time its
 * URL is requested; the web server then serves it directly.
 *
 * The path embeds a short content hash, which makes the URL immutable and
 * cache-bustable: editing the file changes the hash, so the URL changes too. The
 * published file is a copied snapshot (not a symlink to the live source), so a hash
 * URL keeps serving exactly the bytes that produced it even after the source is
 * edited, moved, or deleted. Publishing a file makes it publicly downloadable by
 * anyone holding the URL — private files should be streamed through a controller
 * instead, never published.
 */
final class MediaPublisher
{
    use MutesWarnings;

    /**
     * Encoder quality per lossy format when a template doesn't set one; see
     * `app.media.quality`.
     *
     * @var array{jpg: int, webp: int, avif: int}
     */
    public const DEFAULT_QUALITY = ['jpg' => 82, 'webp' => 80, 'avif' => 60];

    /**
     * Formats tried, in order, when a template asks for one the host can't
     * write; the source's own format comes last.
     */
    private const FALLBACK_FORMATS = ['webp'];

    /**
     * Seconds of resizing after which a request starts no new derivative (at
     * most half of max_execution_time). The rest are left to a later request,
     * so an image-heavy page's first view serves originals instead of timing
     * out with a 500. A threshold, not a ceiling: one render can run past it.
     */
    private const RENDER_BUDGET = 10.0;

    // Properties added since the first release carry defaults, so a publisher
    // unserialized from an older cache entry still has them.

    private ?ImageEngine $engine = null;

    private bool $debug = false;

    /**
     * Null logs to PHP's error log. Kept null rather than a default closure, so
     * a publisher (and the files holding it) can still be serialized.
     *
     * @var (Closure(string): void)|null
     */
    private ?Closure $log = null;

    private ?float $renderBudget = null;

    private float $renderSeconds = 0.0;

    /**
     * Fallbacks and failures already logged, so each is logged once per
     * request.
     *
     * @var array<string, true>
     */
    private array $logged = [];

    /**
     * @param array<string, int> $quality Per-format defaults over DEFAULT_QUALITY.
     * @param bool $debug Throw when a derivative can't be made, instead of
     *     logging it and serving the original.
     * @param (Closure(string): void)|null $log Where fallbacks and failures are
     *     reported; PHP's error log by default.
     * @param float|null $renderBudget Seconds of resizing per request; see
     *     RENDER_BUDGET.
     */
    public function __construct(
        private readonly string $publicPath,
        private readonly string $urlPrefix = '/media',
        private readonly array $quality = [],
        ?ImageEngine $engine = null,
        bool $debug = false,
        ?Closure $log = null,
        ?float $renderBudget = null,
    ) {
        $this->engine = $engine;
        $this->debug = $debug;
        $this->log = $log;
        $this->renderBudget = $renderBudget;
    }

    /**
     * The default encoder quality for a lossy format, or null for a format
     * without one.
     */
    public function defaultQuality(string $format): ?int
    {
        return $this->quality[$format] ?? self::DEFAULT_QUALITY[$format] ?? null;
    }

    /**
     * Publish a file (idempotently) and return its public URL.
     */
    public function url(File $file): string
    {
        $hash = $file->hash();
        $filename = $file->filename();
        $target = $this->mediaRoot() . '/' . $hash . '/' . $filename;

        if (!is_file($target)) {
            // publish() returns the hash of the bytes it actually wrote, which may
            // differ from the source hash above if the source changed mid-request.
            $hash = $this->publish($file->path(), $filename);
        }

        return $this->urlPrefix . '/' . $hash . '/' . rawurlencode($filename);
    }

    /**
     * Whether derivatives can be written in this format on this host.
     */
    public function supports(string $format): bool
    {
        return $this->engine()->supports($format);
    }

    /**
     * The format a derivative is written in: the one asked for when the host can
     * write it, otherwise WebP, otherwise the source's own format. A fallback is
     * logged once per format.
     */
    public function writableFormat(string $format, string $source): string
    {
        if ($this->supports($format)) {
            return $format;
        }

        foreach ([...self::FALLBACK_FORMATS, $source] as $fallback) {
            if ($fallback === $format || !$this->supports($fallback)) {
                continue;
            }

            $this->logOnce('format:' . $format, sprintf(
                'Garner: this PHP cannot write %s images; using %s instead',
                strtoupper($format),
                strtoupper($fallback),
            ));

            return $fallback;
        }

        // Nothing writable: keep the request, and let rendering fail and fall back.
        return $format;
    }

    /**
     * Generate a derivative (idempotently) and return its public URL. SVG and
     * animated images publish the original. When the derivative can't be made
     * (too little memory, undecodable pixel data, no GD), the failure is logged and
     * the original's URL is returned, so one image can't break a page; in debug
     * mode it throws instead.
     *
     * @internal Reached through ImageTransform::url(): a recipe resolves its
     *     format and quality against the publisher of the file it came from.
     */
    public function transformUrl(ImageTransform $transform): string
    {
        return $this->derivativeUrl($transform) ?? $this->url($transform->file());
    }

    /**
     * Like transformUrl(), but null when the derivative can't be made, so a
     * srcset or `<source>` can leave it out instead of listing the original
     * under a width or type it doesn't have.
     *
     * @internal
     */
    public function derivativeUrl(ImageTransform $transform): ?string
    {
        if ($transform->isPassthrough()) {
            return $this->url($transform->file());
        }

        $key = $transform->key();
        $filename = $transform->filename();
        $target = $this->mediaRoot() . '/' . $key . '/' . $filename;

        if (!is_file($target)) {
            if ($this->renderSeconds > $this->renderBudget()) {
                $this->logOnce('budget', sprintf(
                    'Garner: spent %.1fs resizing images on this request; serving originals until a later request makes the rest',
                    $this->renderSeconds,
                ));

                return null;
            }

            $started = microtime(true);

            try {
                $this->render($transform, $target);
            } catch (Throwable $e) {
                if ($this->debug) {
                    throw $e;
                }

                // Once per reason, so a host without GD logs one line per
                // request rather than one per image and width.
                $this->logOnce('failure:' . $e->getMessage(), sprintf(
                    'Garner: cannot make %s from "%s", serving the original: %s',
                    $filename,
                    $transform->file()->path(),
                    $e->getMessage(),
                ));

                return null;
            } finally {
                $this->renderSeconds += microtime(true) - $started;
            }
        }

        return $this->urlPrefix . '/' . $key . '/' . rawurlencode($filename);
    }

    /**
     * Render into a temporary file and rename it into place, so a request never
     * sees half an image. Two requests racing for one derivative render the same
     * recipe, so whichever rename lands last leaves identical bytes.
     *
     * The key names the source bytes the file was hashed from earlier in the
     * request, but the engine reads the source again. If the source changed in
     * between, the result is dropped: those pixels must never sit under a key
     * that names other bytes.
     */
    private function render(ImageTransform $transform, string $target): void
    {
        $mediaRoot = $this->mediaRoot();
        $this->ensureDirectory($mediaRoot);
        $tmp = $mediaRoot . '/.' . bin2hex(random_bytes(8)) . '.tmp';
        $file = $transform->file();

        try {
            $this->engine()->render($transform, $tmp);

            if (
                $this->muted(static fn(): string|false => hash_file(
                    'xxh128',
                    $file->path(),
                )) !== $file->hash()
            ) {
                throw new RuntimeException(sprintf(
                    '"%s" changed while it was being resized',
                    $file->path(),
                ));
            }

            $this->ensureDirectory(dirname($target));

            if (!$this->muted(static fn(): bool => rename($tmp, $target)) && !is_file($target)) {
                throw new RuntimeException(sprintf(
                    'Unable to publish media file to "%s"',
                    $target,
                ));
            }
        } finally {
            $this->discard($tmp);
        }
    }

    private function renderBudget(): float
    {
        if ($this->renderBudget !== null) {
            return $this->renderBudget;
        }

        $limit = (int) ini_get('max_execution_time');

        return $limit > 0 ? min(self::RENDER_BUDGET, $limit / 2) : self::RENDER_BUDGET;
    }

    private function logOnce(string $reason, string $message): void
    {
        if (array_key_exists($reason, $this->logged)) {
            return;
        }

        $this->logged[$reason] = true;
        $this->log($message);
    }

    private function log(string $message): void
    {
        if ($this->log === null) {
            error_log($message);

            return;
        }

        ($this->log)($message);
    }

    private function engine(): ImageEngine
    {
        return $this->engine ??= new GdImageEngine();
    }

    private function mediaRoot(): string
    {
        return $this->publicPath . $this->urlPrefix;
    }

    /**
     * Copy the source to a temporary snapshot, hash *that snapshot*, and atomically
     * move it into <media>/<hash>/<filename>. Hashing the copied bytes rather than the
     * live source guarantees the hash in the URL always matches the published bytes,
     * even if the source is edited mid-request — so any file at <media>/<H>/name holds
     * bytes whose hash is H. Returns the snapshot's hash.
     *
     * A snapshot copy (not a symlink to the live source) also keeps the published file
     * serving its exact bytes after the source changes, and avoids the symlink()
     * warning the error handler would turn into a 500 on hosts that disallow symlinks.
     */
    private function publish(string $source, string $filename): string
    {
        $mediaRoot = $this->mediaRoot();
        $this->ensureDirectory($mediaRoot);

        $tmp = $mediaRoot . '/.' . bin2hex(random_bytes(8)) . '.tmp';

        if (!copy($source, $tmp)) {
            $this->discard($tmp);

            throw new RuntimeException(sprintf('Unable to publish media file "%s"', $source));
        }

        $hash = hash_file('xxh128', $tmp);

        if ($hash === false) {
            $this->discard($tmp);

            throw new RuntimeException(sprintf('Unable to hash media file "%s"', $source));
        }

        $target = $mediaRoot . '/' . $hash . '/' . $filename;

        if (is_file($target)) {
            // Identical content is already published; drop the redundant snapshot.
            $this->discard($tmp);

            return $hash;
        }

        $this->ensureDirectory($mediaRoot . '/' . $hash);

        // rename() atomically publishes the snapshot, so a request never sees a
        // half-written file.
        if (!rename($tmp, $target)) {
            $this->discard($tmp);

            throw new RuntimeException(sprintf('Unable to publish media file to "%s"', $target));
        }

        return $hash;
    }

    /**
     * Concurrent first requests can race to create the same directory. The
     * loser's mkdir() warning is muted (Garner's error handler would turn it
     * into a 500); what counts is that the directory exists afterwards.
     */
    private function ensureDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }

        $this->muted(static fn(): bool => mkdir($directory, 0o777, true));

        if (!is_dir($directory)) {
            throw new RuntimeException(sprintf(
                'Unable to create media directory "%s"',
                $directory,
            ));
        }
    }

    private function discard(string $path): void
    {
        if (is_file($path)) {
            unlink($path);
        }
    }
}
