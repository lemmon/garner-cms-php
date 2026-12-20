<?php

declare(strict_types=1);

namespace Garner\Content;

use RuntimeException;

/**
 * A page-owned file asset on disk — an image, document, video, or any other
 * non-content file beside a page entry. A file's identity is its location;
 * metadata comes from an optional sibling sidecar (`photo.jpg` -> `photo.jpg.json`),
 * which is never created automatically.
 */
final class File
{
    /**
     * Extension -> MIME type for the common asset formats. Anything unlisted is
     * served as a generic binary stream.
     *
     * @var array<string, string>
     */
    private const MIME_TYPES = [
        'apng' => 'image/apng',
        'avif' => 'image/avif',
        'gif' => 'image/gif',
        'ico' => 'image/x-icon',
        'jpeg' => 'image/jpeg',
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'svg' => 'image/svg+xml',
        'webp' => 'image/webp',
        'mp3' => 'audio/mpeg',
        'ogg' => 'audio/ogg',
        'wav' => 'audio/wav',
        'mp4' => 'video/mp4',
        'mov' => 'video/quicktime',
        'webm' => 'video/webm',
        'csv' => 'text/csv',
        'pdf' => 'application/pdf',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'zip' => 'application/zip',
    ];

    /**
     * @var array<string, mixed>|null
     */
    private ?array $meta = null;

    /**
     * Probed image dimensions: null until read, false when the file has none.
     *
     * @var array{int, int}|false|null
     */
    private array|false|null $dimensions = null;

    private ?string $hash = null;

    private ?bool $animated = null;

    public function __construct(
        private readonly string $path,
        private readonly ?MediaPublisher $publisher = null,
    ) {}

    public function filename(): string
    {
        return basename($this->path);
    }

    /**
     * The filename without its extension ("photo" for "photo.jpg").
     */
    public function name(): string
    {
        return pathinfo($this->path, PATHINFO_FILENAME);
    }

    public function extension(): string
    {
        return strtolower(pathinfo($this->path, PATHINFO_EXTENSION));
    }

    public function path(): string
    {
        return $this->path;
    }

    public function exists(): bool
    {
        return is_file($this->path);
    }

    public function size(): int
    {
        $size = filesize($this->path);

        return $size === false ? 0 : $size;
    }

    public function modified(): ?int
    {
        $mtime = filemtime($this->path);

        return $mtime === false ? null : $mtime;
    }

    public function mimeType(): string
    {
        return self::MIME_TYPES[$this->extension()] ?? 'application/octet-stream';
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mimeType(), 'image/');
    }

    /**
     * The image's width in pixels as a browser displays it (EXIF rotation
     * applied), read from the file itself: an SVG's from its width and height or
     * viewBox. Null when the file states no size (a fluid SVG, an unreadable
     * image) or is not an image. Use it for `<img width height>` instead of a
     * number typed into the sidecar, which goes stale when the image is replaced.
     */
    public function width(): ?int
    {
        return $this->dimensions()[0] ?? null;
    }

    /**
     * The image's height in pixels; see width().
     */
    public function height(): ?int
    {
        return $this->dimensions()[1] ?? null;
    }

    /**
     * @return array{int, int}|null
     */
    private function dimensions(): ?array
    {
        if ($this->dimensions === null) {
            $this->dimensions = $this->isImage()
                ? ImageInfo::dimensions($this->path) ?? false
                : false;
        }

        return $this->dimensions === false ? null : $this->dimensions;
    }

    /**
     * Whether the image has more than one frame (an animated GIF, WebP, PNG or
     * AVIF). Transforms serve animated images as they are.
     */
    public function isAnimated(): bool
    {
        return $this->animated ??= $this->isImage() && ImageInfo::isAnimated($this->path);
    }

    /**
     * A short content hash used to build the immutable, cache-bustable public URL.
     * Read once per instance: a srcset names the same source many times. A File
     * lives for one render, so a source replaced on disk mid-render keeps the hash
     * it was first read with; the next render reads the new bytes.
     */
    public function hash(): string
    {
        if ($this->hash !== null) {
            return $this->hash;
        }

        $hash = hash_file('xxh128', $this->path);

        if ($hash === false) {
            throw new RuntimeException(sprintf('Unable to hash file "%s"', $this->path));
        }

        return $this->hash = $hash;
    }

    /**
     * A resized copy of this image; see ImageTransform::resize().
     */
    public function resize(int $width, ?int $height = null): ImageTransform
    {
        return $this->transform()->resize($width, $height);
    }

    /**
     * A copy cropped to fill a box; see ImageTransform::crop().
     */
    public function crop(int $width, int $height): ImageTransform
    {
        return $this->transform()->crop($width, $height);
    }

    /**
     * A copy cropped to an aspect ratio; see ImageTransform::ratio().
     */
    public function ratio(int $width, int $height): ImageTransform
    {
        return $this->transform()->ratio($width, $height);
    }

    /**
     * A copy in another format; see ImageTransform::format().
     */
    public function format(string $format): ImageTransform
    {
        return $this->transform()->format($format);
    }

    /**
     * A copy at another encoder quality; see ImageTransform::quality().
     */
    public function quality(int $quality): ImageTransform
    {
        return $this->transform()->quality($quality);
    }

    /**
     * The image at several widths, for `srcset`; see ImageTransform::srcset().
     *
     * @param array<mixed> $widths
     */
    public function srcset(array $widths): string
    {
        // An image Garner can't resize (SVG, ICO, an unreadable file) is served
        // as is, like a passthrough. Anything else (a PDF) is refused below.
        if ($this->isImage() && !ImageTransform::canTransform($this)) {
            return $this->url();
        }

        return $this->transform()->srcset($widths);
    }

    /**
     * One `<source>` per extra format; see ImageTransform::sources().
     *
     * @param array<mixed> $widths
     * @param array<mixed> $formats
     * @return list<array{type: string, format: string, srcset: string}>
     */
    public function sources(array $widths, array $formats): array
    {
        if ($this->isImage() && !ImageTransform::canTransform($this)) {
            return [];
        }

        return $this->transform()->sources($widths, $formats);
    }

    /**
     * The empty recipe for this image, the start of every transform chain.
     */
    public function transform(): ImageTransform
    {
        return ImageTransform::of($this, $this->publisher);
    }

    /**
     * Sidecar metadata (`<file>.json` / `.yaml` / `.yml`), or an empty array when
     * no sidecar exists.
     *
     * @return array<string, mixed>
     */
    public function meta(): array
    {
        if ($this->meta !== null) {
            return $this->meta;
        }

        $sidecar = $this->sidecarPath();
        $data = $sidecar === null ? null : FormatParser::parse($sidecar);

        return $this->meta = is_array($data) ? $data : [];
    }

    /**
     * Path to this file's sidecar (`<file>.json` / `.yaml` / `.yml`). The filename
     * must match exactly; only the extension is case-insensitive (like every other
     * extension in Garner) so an uppercase `.JSON` is not lost on case-sensitive
     * filesystems. Matching the exact basename keeps this in step with how the loader
     * and validator classify the same file. json wins, then yaml, then yml.
     */
    private function sidecarPath(): ?string
    {
        $directory = dirname($this->path);
        $names = scandir($directory);

        if ($names === false) {
            return null;
        }

        $prefix = $this->filename() . '.';
        $found = [];

        foreach ($names as $name) {
            if (!str_starts_with($name, $prefix)) {
                continue;
            }

            $suffix = strtolower(substr($name, strlen($prefix)));

            if (in_array($suffix, ['json', 'yaml', 'yml'], true)) {
                $found[$suffix] = $directory . '/' . $name;
            }
        }

        foreach (['json', 'yaml', 'yml'] as $extension) {
            if (array_key_exists($extension, $found)) {
                return $found[$extension];
            }
        }

        return null;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->meta()[$key] ?? $default;
    }

    /**
     * The sidecar's `alt` text, or null when none is set. An empty string is
     * kept as is: it marks a decorative image.
     */
    public function alt(): ?string
    {
        $alt = $this->get('alt');

        return is_scalar($alt) ? (string) $alt : null;
    }

    /**
     * The file's public URL, publishing it into the public media directory on the
     * first call. Publishing makes the file publicly downloadable by anyone with
     * the URL.
     */
    public function url(): string
    {
        if ($this->publisher === null) {
            throw new RuntimeException(sprintf(
                'Cannot resolve a public URL for "%s" without a media publisher',
                $this->path,
            ));
        }

        return $this->publisher->url($this);
    }
}
