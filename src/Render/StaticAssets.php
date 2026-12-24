<?php

declare(strict_types=1);

namespace Garner\Render;

use Garner\Core\MutesWarnings;
use Garner\Core\Request;
use Garner\Support\ExactCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Versioned URLs for the site's own static files in `public/`: the CSS and
 * JavaScript a build step writes there, fonts, icons. `url('assets/main.css')`
 * returns `/assets/main.3f2a9c0d81be.css`, with 12 hex characters of the
 * file's xxh128 content hash in its name, so the URL changes exactly when the
 * content does and the version is part of the path, which every CDN caches by.
 *
 * Nothing is copied or written: no file by that name exists, so the request
 * falls through to Garner, and respond() serves `public/assets/main.css` for
 * it. The file is served from its own directory, so relative references inside
 * it (a stylesheet's fonts, a module's imports, a manifest's scope) resolve as
 * they always did.
 */
final class StaticAssets
{
    use MutesWarnings;

    private const string IMMUTABLE = 'public, max-age=31536000, immutable';

    /** For a redirect from an outdated URL: never stored. */
    private const string REVALIDATE = 'private, no-cache';

    /**
     * The types asset() versions and respond() serves, by lowercase extension.
     * Listing them keeps respond() from serving anything else in `public/`
     * (`index.php` above all), and gives each its correct Content-Type, which a
     * stylesheet or module script needs to load at all. No charset, as Apache
     * and nginx send none by default: the file's own declaration (a BOM,
     * `@charset`, an XML declaration) decides, as it does at its original URL.
     */
    private const array TYPES = [
        'css' => 'text/css',
        'js' => 'text/javascript',
        'mjs' => 'text/javascript',
        'map' => 'application/json',
        'json' => 'application/json',
        'webmanifest' => 'application/manifest+json',
        'txt' => 'text/plain',
        'xml' => 'application/xml',
        'vtt' => 'text/vtt',
        'svg' => 'image/svg+xml',
        'apng' => 'image/apng',
        'avif' => 'image/avif',
        'bmp' => 'image/bmp',
        'gif' => 'image/gif',
        'ico' => 'image/vnd.microsoft.icon',
        'jpeg' => 'image/jpeg',
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'eot' => 'application/vnd.ms-fontobject',
        'otf' => 'font/otf',
        'ttf' => 'font/ttf',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'aac' => 'audio/aac',
        'flac' => 'audio/flac',
        'm4a' => 'audio/mp4',
        'mp3' => 'audio/mpeg',
        'oga' => 'audio/ogg',
        'ogg' => 'audio/ogg',
        'opus' => 'audio/ogg',
        'wav' => 'audio/wav',
        'mp4' => 'video/mp4',
        'ogv' => 'video/ogg',
        'webm' => 'video/webm',
        'pdf' => 'application/pdf',
        'wasm' => 'application/wasm',
    ];

    /** @var array<string, string> version keyed by "file|mtime|size" */
    private array $versions = [];

    public function __construct(
        private readonly string $publicPath,
    ) {}

    /**
     * The versioned URL for a file under `public/` (a leading slash is
     * optional), with a query string or fragment written after the path kept.
     * A URL with a scheme (`https:`, `data:`) or a protocol-relative one
     * (`//cdn…`) is returned unchanged. A file that doesn't exist, a type not
     * in TYPES, or a path with a hidden or `..` segment gets the path as
     * written, so a typo surfaces as a 404 rather than an error page.
     */
    public function url(string $path): string
    {
        if (preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $path) === 1) {
            return $path;
        }

        $cut = strcspn($path, '?#');
        $suffix = substr($path, $cut);
        $path = '/' . ltrim(substr($path, 0, $cut), '/');
        $extension = $this->extension($path);
        $file = $extension === null ? null : $this->file($path);
        $version = $file === null ? null : $this->version($file);

        if ($extension === null || $version === null) {
            return $path . $suffix;
        }

        $versioned = substr($path, 0, -strlen($extension)) . $version . '.' . $extension;

        return $this->encodePath($versioned) . $suffix;
    }

    /**
     * The Content-Type served for a file extension, or null for a type that
     * isn't served this way.
     */
    public static function mimeType(string $extension): ?string
    {
        return self::TYPES[strtolower($extension)] ?? null;
    }

    /**
     * The response for a request to a versioned URL, or null when the path
     * isn't one (the request then routes as usual).
     *
     * Only the current version is served, as immutable: its hash comes from
     * asset() output (or from knowing the bytes already), so PHP never serves
     * a file the site didn't link, or one the web server's own rules deny at
     * its plain URL. Any other version, such as one a page cached before a
     * deploy still links, is redirected to the plain URL, uncached, where the
     * web server serves the current file under its own rules.
     */
    public function respond(string $path, Request $request): ?Response
    {
        if (!in_array($request->method(), ['GET', 'HEAD'], true)) {
            return null;
        }

        $path = rawurldecode($path);

        if (
            preg_match(
                '~^(?<base>/.+)\.(?<version>[0-9a-f]{12})\.(?<ext>[A-Za-z0-9]+)$~D',
                $path,
                $match,
            ) !== 1
        ) {
            return null;
        }

        $source = $match['base'] . '.' . $match['ext'];
        $extension = $this->extension($source);
        $file = $extension === null ? null : $this->file($source);
        $version = $file === null ? null : $this->version($file);

        if ($extension === null || $file === null || $version === null) {
            return null;
        }

        if ($version !== $match['version']) {
            return self::redirect(
                $request->basePath()
                . $this->encodePath($source)
                . ($request->queryString() === '' ? '' : '?' . $request->queryString()),
            );
        }

        return self::fileResponse($request, $file, self::TYPES[strtolower($extension)], $version);
    }

    /**
     * A file whose URL changes with its content, cached for a year and
     * revalidated by its ETag.
     *
     * @internal Also serves the copies MediaEndpoint makes again.
     */
    public static function fileResponse(
        Request $request,
        string $path,
        string $type,
        string $etag,
    ): BinaryFileResponse {
        $response = new BinaryFileResponse(
            $path,
            headers: ['Content-Type' => $type],
            public: false,
            autoLastModified: true,
        );
        $response->headers->set('Cache-Control', self::IMMUTABLE);
        $response->setEtag($etag);
        $request->prepareFileResponse($response);

        // prepare() appends `charset=utf-8` to every text/* type; restore the
        // bare type (a 304 carries none).
        if ($response->headers->has('Content-Type')) {
            $response->headers->set('Content-Type', $type);
        }

        return $response;
    }

    /**
     * A redirect from an outdated URL to the current one, never stored.
     *
     * @internal Also used by MediaEndpoint.
     */
    public static function redirect(string $url): Response
    {
        return new Response('', 302, [
            'Location' => $url,
            'Cache-Control' => self::REVALIDATE,
        ]);
    }

    /**
     * The path's extension as written, if it's a served type and every segment
     * is safe: no empty, hidden (`.env`), `.` or `..` segment, no backslash or
     * NUL. Null otherwise.
     */
    private function extension(string $path): ?string
    {
        if (str_contains($path, "\0") || str_contains($path, '\\')) {
            return null;
        }

        foreach (explode('/', substr($path, 1)) as $segment) {
            if ($segment === '' || str_starts_with($segment, '.')) {
                return null;
            }
        }

        $extension = pathinfo($path, PATHINFO_EXTENSION);

        return array_key_exists(strtolower($extension), self::TYPES) ? $extension : null;
    }

    private function file(string $path): ?string
    {
        $file = $this->publicPath . $path;
        clearstatcache(true, $file);

        return ExactCase::isFile($this->publicPath, $path) ? $file : null;
    }

    /**
     * Each file is hashed at most once per process for a given mtime and size.
     */
    private function version(string $file): ?string
    {
        $stat = $this->muted(static fn(): array|false => stat($file));

        if ($stat === false) {
            return null;
        }

        $key = $file . '|' . $stat['mtime'] . '|' . $stat['size'];
        $version = $this->versions[$key] ?? null;

        if ($version === null) {
            $hash = $this->muted(static fn(): string|false => hash_file('xxh128', $file));

            if ($hash === false) {
                return null;
            }

            $version = substr($hash, 0, 12);
            $this->versions[$key] = $version;
        }

        return $version;
    }

    private function encodePath(string $path): string
    {
        return implode('/', array_map($this->encodeSegment(...), explode('/', $path)));
    }

    /**
     * Percent-encode what a URL path segment can't hold (spaces, `%`, non-ASCII),
     * keeping the characters it can (RFC 3986 pchar), so `icon@2x.png` stays
     * readable.
     */
    private function encodeSegment(string $segment): string
    {
        return strtr(rawurlencode($segment), [
            '%21' => '!',
            '%24' => '$',
            '%26' => '&',
            '%27' => "'",
            '%28' => '(',
            '%29' => ')',
            '%2A' => '*',
            '%2B' => '+',
            '%2C' => ',',
            '%3B' => ';',
            '%3D' => '=',
            '%3A' => ':',
            '%40' => '@',
        ]);
    }
}
