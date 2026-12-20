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
 * Derivatives (resized or converted images) are made in one of two ways. By
 * default the render only records the recipe and returns the URL, and the media
 * endpoint makes the file when the browser first asks for it, so a page never
 * waits on resizing. With `defer` off, or when a recipe can't be recorded, the
 * render makes it on the spot, as originals always are.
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

    /**
     * A copy's directory name: the content hash of an original, or the key of
     * a derivative.
     *
     * @internal Shared with MediaCleaner.
     */
    public const KEY_PATTERN = '[0-9a-f]{32}';

    /**
     * A temporary file being written, which a request never links.
     *
     * @internal Shared with MediaCleaner.
     */
    public const TEMP_PATTERN = '/^\\.[0-9a-f]{16}\\.tmp$/D';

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

    private ?MediaRecords $records = null;

    private bool $defer = false;

    /**
     * Set after a record can't be written, so a locked or broken records file
     * costs one busy timeout per request, not one per image.
     */
    private bool $recordsFailed = false;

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
     * @param MediaRecords|null $records Where each copy made is recorded, so
     *     the media endpoint can make it again; nothing is recorded without.
     * @param bool $defer Leave a missing derivative to the media endpoint, which
     *     makes it when its URL is first requested, instead of making it while
     *     the page renders. Needs $records; see `app.media.generate`.
     */
    public function __construct(
        private readonly string $publicPath,
        private readonly string $urlPrefix = '/media',
        private readonly array $quality = [],
        ?ImageEngine $engine = null,
        bool $debug = false,
        ?Closure $log = null,
        ?float $renderBudget = null,
        ?MediaRecords $records = null,
        bool $defer = false,
    ) {
        $this->engine = $engine;
        $this->debug = $debug;
        $this->log = $log;
        $this->renderBudget = $renderBudget;
        $this->records = $records;
        $this->defer = $defer;
    }

    /**
     * A publisher cached with a file starts each request afresh: the render
     * budget, the records failure and what was logged belong to the request
     * that cached it.
     */
    public function __wakeup(): void
    {
        $this->recordsFailed = false;
        $this->renderSeconds = 0.0;
        $this->logged = [];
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
        $made = !is_file($this->mediaPath($hash, $filename));

        if ($made) {
            // publish() returns the hash of the bytes it actually wrote, which may
            // differ from the source hash above if the source changed mid-request.
            $hash = $this->publish($file->path(), $filename);
        }

        $this->record($hash, $filename, $file, null, $made);

        return $this->mediaUrl($hash, $filename);
    }

    /**
     * Publish the original again, but only if its bytes still hash to $hash,
     * the hash a render recorded; otherwise nothing is published.
     *
     * @internal For the media endpoint, which must not publish bytes no render
     *     asked for.
     */
    public function republish(File $file, string $hash): void
    {
        if (!is_file($this->mediaPath($hash, $file->filename()))) {
            $this->publish($file->path(), $file->filename(), $hash);
        }
    }

    /**
     * The URL of the file as it is now, when that is already published; null
     * otherwise. Publishes nothing.
     *
     * @internal For the media endpoint, which must not publish a file no
     *     render asked for.
     */
    public function publishedUrl(File $file): ?string
    {
        $hash = $file->hash();
        $filename = $file->filename();

        return is_file($this->mediaPath($hash, $filename))
            ? $this->mediaUrl($hash, $filename)
            : null;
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
     * A derivative's public URL. SVG and animated images publish the original.
     * A missing derivative is recorded for the media endpoint to make on first
     * request, or, with `defer` off or no way to record it, made now. When it
     * can't be made now (too little memory, undecodable pixel data, no GD), the
     * failure is logged and the original's URL is returned, so one image can't
     * break a page; in debug mode it throws instead.
     *
     * @internal Reached through ImageTransform::url(): a recipe resolves its
     *     format and quality against the publisher of the file it came from.
     */
    public function transformUrl(ImageTransform $transform): string
    {
        return $this->derivativeUrl($transform) ?? $this->url($transform->file());
    }

    /**
     * Like transformUrl(), but null when the derivative can't be made now, so a
     * srcset or `<source>` can leave it out instead of listing the original
     * under a width or type it doesn't have. A deferred derivative's URL is
     * always returned: whether it can be made is known only when it's requested.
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
        $target = $this->mediaPath($key, $filename);

        if (is_file($target)) {
            $this->record($key, $filename, $transform->file(), $transform, false);

            return $this->mediaUrl($key, $filename);
        }

        // Recorded once: a later render finds the record and writes nothing.
        if (
            $this->defers($transform->file())
            && $this->record($key, $filename, $transform->file(), $transform, false)
        ) {
            return $this->mediaUrl($key, $filename);
        }

        if (!$this->renderWithinBudget($transform, $target)) {
            return null;
        }

        $this->record($key, $filename, $transform->file(), $transform, true);

        return $this->mediaUrl($key, $filename);
    }

    /**
     * Make a recorded derivative now, whatever `defer` says, and report whether
     * it is on disk afterwards. A failure is logged (thrown in debug mode).
     *
     * @internal For the media endpoint, which has already found its record.
     */
    public function make(ImageTransform $transform): bool
    {
        $target = $this->mediaPath($transform->key(), $transform->filename());

        return is_file($target) || $this->renderWithinBudget($transform, $target);
    }

    /**
     * Publish and record the original of a derivative that can't be made, but
     * only if its bytes still hash to $hash, the source hash the derivative's
     * record names; return its URL, or null when nothing was published.
     *
     * @internal For the media endpoint: a render that deferred a derivative
     *     would have served this original had the derivative failed then.
     */
    public function fallbackUrl(File $file, string $hash): ?string
    {
        // Deleted since its record was checked (perhaps mid-render): no
        // fallback, rather than copy()'s warning turned into a 500.
        if (!is_file($file->path())) {
            return null;
        }

        $filename = $file->filename();
        $this->republish($file, $hash);

        if (!is_file($this->mediaPath($hash, $filename))) {
            return null;
        }

        $this->record($hash, $filename, $file, null, false);

        return $this->mediaUrl($hash, $filename);
    }

    /**
     * Whether a missing derivative of $source is left to the media endpoint:
     * only when it can be recorded, since the endpoint makes nothing else.
     */
    private function defers(File $source): bool
    {
        return (
            $this->defer
            && $this->records !== null
            && !$this->recordsFailed
            && $this->records->canRecord($source)
        );
    }

    /**
     * Render a derivative now unless this request has spent its render budget.
     * Returns whether it was made; a failure is logged once per reason (thrown
     * in debug mode).
     */
    private function renderWithinBudget(ImageTransform $transform, string $target): bool
    {
        if ($this->renderSeconds > $this->renderBudget()) {
            $this->logOnce('budget', sprintf(
                'Garner: spent %.1fs resizing images on this request; serving originals until a later request makes the rest',
                $this->renderSeconds,
            ));

            return false;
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
                $transform->filename(),
                $transform->file()->path(),
                $e->getMessage(),
            ));

            return false;
        } finally {
            $this->renderSeconds += microtime(true) - $started;
        }

        return true;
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
        $tmp = $this->tempPath();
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

    /**
     * Where the copy `<key>/<filename>` is (or would be) on disk.
     *
     * @internal For the media endpoint.
     */
    public function mediaPath(string $key, string $filename): string
    {
        return $this->mediaRoot() . '/' . $key . '/' . $filename;
    }

    /**
     * The public URL of the copy `<key>/<filename>`.
     *
     * @internal For the media endpoint.
     */
    public function mediaUrl(string $key, string $filename): string
    {
        return $this->urlPrefix . '/' . $key . '/' . rawurlencode($filename);
    }

    /**
     * The key and filename a request path names under the media prefix, or
     * null when it names no copy.
     *
     * @internal For the media endpoint.
     *
     * @return array{string, string}|null
     */
    public function parseMediaPath(string $path): ?array
    {
        $pattern =
            '~^' . preg_quote($this->urlPrefix, '~') . '/(' . self::KEY_PATTERN . ')/([^/]+)$~D';

        return (
            preg_match($pattern, rawurldecode($path), $match) === 1 ? [$match[1], $match[2]] : null
        );
    }

    private function tempPath(): string
    {
        return $this->mediaRoot() . '/.' . bin2hex(random_bytes(8)) . '.tmp';
    }

    /**
     * Record how a copy was made. A copy found already made is recorded only
     * for a source it has no record for yet (the same file in another page, a
     * page that moved), so its record follows wherever the file lives now. A
     * record that can't be written costs only the endpoint's ability to remake
     * the copy, so it is logged (thrown in debug mode) rather than failing the
     * image.
     *
     * @param bool $made Whether this request made the copy, rather than finding
     *     it (or deferring it).
     * @return bool Whether the copy has a record for this source now (always
     *     true for a source that can't be recorded).
     */
    private function record(
        string $key,
        string $filename,
        File $source,
        ?ImageTransform $transform,
        bool $made,
    ): bool {
        if ($this->records === null || $this->recordsFailed) {
            return false;
        }

        try {
            if (!$made && $this->records->has($key, $filename, $source)) {
                return true;
            }

            // An original's key is the hash of the bytes it was copied from.
            $this->records->record(
                $key,
                $filename,
                $source,
                $transform?->recipe(),
                $transform === null ? $key : $source->hash(),
            );

            return true;
        } catch (Throwable $e) {
            if ($this->debug) {
                throw $e;
            }

            $this->recordsFailed = true;
            $this->log(sprintf(
                'Garner: cannot record how %s was made, so no more copies are recorded on this request: %s',
                $filename,
                $e->getMessage(),
            ));

            return false;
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

    /**
     * @internal For MediaCleaner.
     */
    public function mediaRoot(): string
    {
        return $this->publicPath . $this->urlPrefix;
    }

    /**
     * Copy the source to a temporary snapshot, hash *that snapshot*, and atomically
     * move it into <media>/<hash>/<filename>. Hashing the copied bytes rather than the
     * live source guarantees the hash in the URL always matches the published bytes,
     * even if the source is edited mid-request — so any file at <media>/<H>/name holds
     * bytes whose hash is H. Returns the snapshot's hash, or null when $expected is
     * given and the snapshot doesn't match it (nothing is published then).
     *
     * A snapshot copy (not a symlink to the live source) also keeps the published file
     * serving its exact bytes after the source changes, and avoids the symlink()
     * warning the error handler would turn into a 500 on hosts that disallow symlinks.
     *
     * @return ($expected is null ? string : string|null)
     */
    private function publish(string $source, string $filename, ?string $expected = null): ?string
    {
        $mediaRoot = $this->mediaRoot();
        $this->ensureDirectory($mediaRoot);

        $tmp = $this->tempPath();

        if (!copy($source, $tmp)) {
            $this->discard($tmp);

            throw new RuntimeException(sprintf('Unable to publish media file "%s"', $source));
        }

        $hash = hash_file('xxh128', $tmp);

        if ($hash === false) {
            $this->discard($tmp);

            throw new RuntimeException(sprintf('Unable to hash media file "%s"', $source));
        }

        if ($expected !== null && $hash !== $expected) {
            $this->discard($tmp);

            return null;
        }

        $target = $this->mediaPath($hash, $filename);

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
