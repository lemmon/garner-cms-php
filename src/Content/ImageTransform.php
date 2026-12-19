<?php

declare(strict_types=1);

namespace Garner\Content;

use InvalidArgumentException;
use RuntimeException;

/**
 * A recipe for a derivative of a page-owned image: a resize, a crop, a new
 * format. Every method returns a new recipe, so a chain never changes the file
 * or the recipe it started from.
 *
 * However a template chains the steps, the recipe always comes down to one
 * rectangle of the source image (in displayed pixels, EXIF orientation
 * applied), one output size, a format, and a quality. The derivative is
 * resampled once from the original, never from an earlier derivative, so
 * `crop(1600, 900).resize(800)` and `crop(800, 450)` name the same file.
 *
 * Images are never upscaled and never distorted: a request larger than the
 * source gets the requested shape at the largest size the source allows.
 *
 * SVG and animated images pass through: the original file is served, and
 * `resize()` and `crop()` only scale the reported width and height (nothing is
 * cropped), while `ratio()`, `format()` and `quality()` change nothing. SVG is
 * resolution-independent, so it may scale up; an animated image, which GD would
 * flatten to its first frame, keeps the never-upscale rule.
 */
final class ImageTransform
{
    /**
     * Bump when the pipeline's output changes for the same recipe (better
     * resampling, an orientation fix), so derivatives get new URLs instead of
     * old bytes lingering under immutable cache headers.
     */
    public const PIPELINE_VERSION = 1;

    /**
     * Output formats and their MIME types. `jpeg` is accepted as `jpg`.
     *
     * @var array<string, string>
     */
    public const FORMATS = [
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'gif' => 'image/gif',
    ];

    /**
     * Formats with a lossy quality setting; PNG and GIF ignore quality.
     */
    private const LOSSY = ['jpg', 'webp', 'avif'];

    /**
     * The region of the source to keep, held exact (fractional) so equivalent
     * chains agree to the pixel; region() rounds it for sampling.
     */
    private float $x = 0.0;
    private float $y = 0.0;
    private float $regionWidth;
    private float $regionHeight;

    /**
     * Output pixels per source pixel, held exact for the same reason.
     */
    private float $scale = 1.0;

    private ?string $format = null;
    private ?int $quality = null;

    /**
     * The output size a recorded recipe was made at (see fromRecipe()), kept as
     * is: recomputing it from the rounded region could miss it by a pixel.
     *
     * @var array{int<1, max>, int<1, max>}|null
     */
    private ?array $size = null;

    private function __construct(
        private readonly File $source,
        private readonly int $sourceWidth,
        private readonly int $sourceHeight,
        private readonly bool $passthrough,
        private readonly bool $vector,
        private readonly ?MediaPublisher $publisher,
    ) {
        $this->regionWidth = $sourceWidth;
        $this->regionHeight = $sourceHeight;
    }

    /**
     * A recorded output size belongs to the recorded recipe alone: any step
     * chained onto it works out its own.
     */
    public function __clone()
    {
        $this->size = null;
    }

    /**
     * The empty recipe for a file: the whole image at its own size and format.
     * Start from `$file->transform()` instead, which passes the file's
     * publisher, so configured qualities apply and equal recipes get equal keys.
     *
     * @internal
     *
     * @throws InvalidArgumentException when the file is not an image Garner can transform
     */
    public static function of(File $file, ?MediaPublisher $publisher = null): self
    {
        $extension = self::sourceFormat($file);
        $vector = $extension === 'svg';

        if (!$vector && !array_key_exists($extension, self::FORMATS)) {
            throw new InvalidArgumentException(sprintf(
                'Cannot transform "%s": only JPEG, PNG, WebP, AVIF, GIF and SVG images can be resized',
                $file->filename(),
            ));
        }

        $width = $file->width();
        $height = $file->height();

        if ($width === null || $height === null) {
            throw new InvalidArgumentException(sprintf(
                'Cannot transform "%s": its dimensions cannot be read',
                $file->filename(),
            ));
        }

        return new self(
            $file,
            $width,
            $height,
            $vector || $file->isAnimated(),
            $vector,
            $publisher,
        );
    }

    /**
     * Rebuild a derivative's recipe from what recipe() recorded, for the media
     * endpoint. Null when the record doesn't describe a derivative of this file
     * as it is now (another pipeline version, a malformed record, a source that
     * can no longer be transformed); the caller then checks the key, which also
     * catches a host that can no longer write the recorded format.
     *
     * @internal
     *
     * @param array<string, mixed> $recipe
     */
    public static function fromRecipe(File $file, MediaPublisher $publisher, array $recipe): ?self
    {
        $region = $recipe['region'] ?? null;
        $size = $recipe['size'] ?? null;
        $format = $recipe['format'] ?? null;
        $quality = $recipe['quality'] ?? null;

        if (
            ($recipe['version'] ?? null) !== self::PIPELINE_VERSION
            || !self::isPositiveList($region, 4, 2)
            || !self::isPositiveList($size, 2, 0)
            || !is_string($format)
            || !array_key_exists($format, self::FORMATS)
            || !($quality === null || is_int($quality) && $quality >= 1 && $quality <= 100)
            || !self::canTransform($file)
        ) {
            return null;
        }

        /** @var array{int, int, int<1, max>, int<1, max>} $region */
        /** @var array{int<1, max>, int<1, max>} $size */
        $copy = self::of($file, $publisher);

        if ($copy->passthrough) {
            return null;
        }

        [$copy->x, $copy->y, $copy->regionWidth, $copy->regionHeight] = $region;
        $copy->scale = $size[0] / $region[2];
        $copy->size = $size;
        $copy->format = $format;
        $copy->quality = $quality;

        return $copy;
    }

    /**
     * What a derivative is made from, resolved, for MediaRecords: the source
     * rectangle, the output size, the format and quality actually written, and
     * the pipeline version.
     *
     * @internal
     *
     * @return array{version: int, region: list<int>, size: list<int>, format: string, quality: int|null}
     */
    public function recipe(): array
    {
        return [
            'version' => self::PIPELINE_VERSION,
            'region' => array_values($this->region()),
            'size' => [$this->width(), $this->height()],
            'format' => $this->outputFormat(),
            'quality' => $this->outputQuality(),
        ];
    }

    /**
     * Whether of() can make a recipe for the file: a raster format Garner
     * writes, with dimensions it can read. SVG gives false; it has a recipe
     * only when its dimensions are known.
     *
     * @internal
     */
    public static function canTransform(File $file): bool
    {
        return (
            array_key_exists(self::sourceFormat($file), self::FORMATS)
            && $file->width() !== null
            && $file->height() !== null
        );
    }

    /**
     * Fit inside a box, keeping the aspect ratio. With one argument, only the
     * width is bounded. Never larger than the (cropped) source.
     */
    public function resize(int $width, ?int $height = null): self
    {
        self::assertPositive($width, $height ?? 1);

        $scale = min(
            $width / $this->regionWidth,
            $height === null ? INF : $height / $this->regionHeight,
        );

        $copy = clone $this;
        $copy->scale = $this->vector ? $scale : min($scale, 1.0);

        return $copy;
    }

    /**
     * Cover a box exactly, cropping what overflows: the largest region of the
     * box's shape, around the sidecar's focal point (or centred), scaled to the
     * box. A box larger than that region gets the region at its own size.
     */
    public function crop(int $width, int $height): self
    {
        self::assertPositive($width, $height);

        if ($this->passthrough) {
            return $this->resize($width, $height);
        }

        $copy = $this->cropTo($width, $height);
        $copy->scale = min($width / $copy->regionWidth, 1.0);

        return $copy;
    }

    /**
     * Crop to an aspect ratio, keeping the current scale: the largest region of
     * that shape, around the sidecar's focal point (or centred). The usual
     * start for a `srcset` of a crop.
     */
    public function ratio(int $width, int $height): self
    {
        self::assertPositive($width, $height);

        if ($this->passthrough) {
            return $this;
        }

        return $this->cropTo($width, $height);
    }

    /**
     * Re-encode as `jpg` (or `jpeg`), `png`, `webp`, `avif` or `gif`.
     */
    public function format(string $format): self
    {
        $normalized = self::normalizeFormat($format);

        if (!array_key_exists($normalized, self::FORMATS)) {
            throw new InvalidArgumentException(sprintf(
                'Unknown image format "%s"; use one of: %s',
                $format,
                implode(', ', array_keys(self::FORMATS)),
            ));
        }

        if ($this->passthrough) {
            return $this;
        }

        $copy = clone $this;
        $copy->format = $normalized;

        return $copy;
    }

    /**
     * Encoder quality, 1–100, for JPEG, WebP and AVIF. Otherwise each format's
     * default from `app.media.quality` applies. PNG and GIF ignore it.
     */
    public function quality(int $quality): self
    {
        if ($quality < 1 || $quality > 100) {
            throw new InvalidArgumentException(sprintf(
                'Image quality must be 1–100, got %d',
                $quality,
            ));
        }

        if ($this->passthrough) {
            return $this;
        }

        $copy = clone $this;
        $copy->quality = $quality;

        return $copy;
    }

    /**
     * Width of the result in pixels, known without generating it.
     *
     * @return int<1, max>
     */
    public function width(): int
    {
        if ($this->size !== null) {
            return $this->size[0];
        }

        return max(1, (int) round($this->regionWidth * $this->scale));
    }

    /**
     * Height of the result in pixels, known without generating it.
     *
     * @return int<1, max>
     */
    public function height(): int
    {
        if ($this->size !== null) {
            return $this->size[1];
        }

        return max(1, (int) round($this->regionHeight * $this->scale));
    }

    /**
     * The file the recipe starts from.
     */
    /**
     * The source's displayed size the recipe was made from.
     *
     * @internal
     *
     * @return array{int, int}
     */
    public function sourceSize(): array
    {
        return [$this->sourceWidth, $this->sourceHeight];
    }

    public function file(): File
    {
        return $this->source;
    }

    public function alt(): ?string
    {
        return $this->source->alt();
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(): array
    {
        return $this->source->meta();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->source->get($key, $default);
    }

    /**
     * Whether the source is served as is (SVG, animated images) rather than
     * re-encoded.
     */
    public function isPassthrough(): bool
    {
        return $this->passthrough;
    }

    /**
     * The region of the source to keep, in displayed pixels (EXIF orientation
     * applied).
     *
     * @return array{x: int, y: int, width: int, height: int}
     */
    public function region(): array
    {
        // Size first, then place it: rounding the origin and the size on their
        // own can lose a pixel at an edge or start outside the image.
        $width = max(1, min((int) round($this->regionWidth), $this->sourceWidth));
        $height = max(1, min((int) round($this->regionHeight), $this->sourceHeight));

        return [
            'x' => max(0, min((int) round($this->x), $this->sourceWidth - $width)),
            'y' => max(0, min((int) round($this->y), $this->sourceHeight - $height)),
            'width' => $width,
            'height' => $height,
        ];
    }

    /**
     * The output format: the one asked for, or the source's own. When the host
     * can't write the one asked for, the publisher's fallback (WebP, then the
     * source's format), so the key, filename and MIME type name what is
     * actually written.
     */
    public function outputFormat(): string
    {
        $source = self::sourceFormat($this->source);
        $format = $this->format ?? $source;

        if ($this->passthrough || $this->publisher === null) {
            return $format;
        }

        return $this->publisher->writableFormat($format, $source);
    }

    /**
     * The derivative's public URL, generating it on first use. SVG and animated
     * images give the original's URL.
     */
    public function url(): string
    {
        return $this->publisher()->transformUrl($this);
    }

    /**
     * A `srcset` of this recipe at each width (`… 400w, … 800w`), keeping its
     * crop, format and quality. Widths larger than the recipe's region are
     * dropped, and the largest width it allows takes their place. SVG and
     * animated images give the original's URL alone, and so does a recipe
     * none of whose widths could be made (see MediaPublisher::transformUrl()).
     *
     * @param array<mixed> $widths
     */
    public function srcset(array $widths): string
    {
        if ($this->passthrough) {
            return $this->url();
        }

        $candidates = $this->candidates($widths);

        if ($candidates === []) {
            return $this->publisher()->url($this->source);
        }

        return implode(', ', $candidates);
    }

    /**
     * One `<source>` per format, best first: `type` (the MIME type), `format`
     * and `srcset`, all at the same widths. Formats the host can't write are
     * left out rather than falling back, and so is this recipe's own format,
     * which the `<img>` already covers. SVG and animated images give none, so
     * a template prints a plain `<img>` of the original.
     *
     * @param array<mixed> $widths
     * @param array<mixed> $formats
     * @return list<array{type: string, format: string, srcset: string}>
     */
    public function sources(array $widths, array $formats): array
    {
        if ($this->passthrough) {
            return [];
        }

        $own = $this->outputFormat();
        $sources = [];

        foreach ($formats as $name) {
            $format = self::normalizeFormat(is_string($name) ? $name : '');

            if (!array_key_exists($format, self::FORMATS)) {
                throw new InvalidArgumentException(sprintf(
                    'Unknown image format "%s"; use one of: %s',
                    is_scalar($name) ? (string) $name : get_debug_type($name),
                    implode(', ', array_keys(self::FORMATS)),
                ));
            }

            if (
                $format === $own
                || array_key_exists($format, $sources)
                || !$this->publisher?->supports($format)
            ) {
                continue;
            }

            $candidates = $this->format($format)->candidates($widths);

            if ($candidates === []) {
                continue;
            }

            $sources[$format] = [
                'type' => self::FORMATS[$format],
                'format' => $format,
                'srcset' => implode(', ', $candidates),
            ];
        }

        return array_values($sources);
    }

    public function mimeType(): string
    {
        return self::FORMATS[$this->outputFormat()] ?? $this->source->mimeType();
    }

    /**
     * The quality the encoder uses: the one asked for, or the format's default.
     * Null for formats without a quality setting (PNG, GIF, SVG).
     */
    public function outputQuality(): ?int
    {
        if (!in_array($this->outputFormat(), self::LOSSY, true)) {
            return null;
        }

        $format = $this->outputFormat();

        return (
            $this->quality
            ?? $this->publisher?->defaultQuality($format)
            ?? MediaPublisher::DEFAULT_QUALITY[$format]
        );
    }

    /**
     * Identifies the derivative: a hash of the source bytes, the normalized
     * recipe, and the pipeline version. A file at `/media/<key>/…` was made from
     * exactly what the key names. A passthrough (SVG, animated) is the original file, so
     * its key is the original's content hash.
     */
    public function key(): string
    {
        if ($this->passthrough) {
            return $this->source->hash();
        }

        // The recipe's fields with the source hash after the version: the
        // order every published key was hashed in.
        $recipe = $this->recipe();

        return hash('xxh128', json_encode([
            $recipe['version'],
            $this->source->hash(),
            $recipe['region'],
            $recipe['size'],
            $recipe['format'],
            $recipe['quality'],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The derivative's filename: the source name with a readable suffix
     * (`hero-800w.webp`, `hero-400x400c.jpg`) for people reading HTML and logs.
     * The key alone identifies the file. A passthrough keeps the original's
     * filename.
     */
    public function filename(): string
    {
        if ($this->passthrough) {
            return $this->source->filename();
        }

        $region = $this->region();
        $cropped = $region !== [
            'x' => 0,
            'y' => 0,
            'width' => $this->sourceWidth,
            'height' => $this->sourceHeight,
        ];
        $resized = $this->width() !== $this->sourceWidth || $this->height() !== $this->sourceHeight;

        $suffix = match (true) {
            $cropped => sprintf('-%dx%dc', $this->width(), $this->height()),
            $resized => sprintf('-%dw', $this->width()),
            default => '',
        };

        return $this->source->name() . $suffix . '.' . $this->outputFormat();
    }

    /**
     * The `<url> <width>w` entries of a srcset, leaving out any derivative
     * that couldn't be made, since the original's URL would claim a width it
     * doesn't have.
     *
     * @param array<mixed> $widths
     * @return list<string>
     */
    private function candidates(array $widths): array
    {
        $publisher = $this->publisher();
        $variants = [];

        // Smallest first, so a larger request for the same output width wins:
        // an oversized one keeps the region at full scale, as resize() alone
        // would, instead of shaving a pixel off a fractional crop.
        foreach ($this->widths($widths) as $width) {
            $variant = $this->resize($width);
            $variants[$variant->width()] = $variant;
        }

        ksort($variants);
        $candidates = [];

        foreach ($variants as $width => $variant) {
            $url = $publisher->derivativeUrl($variant);

            if ($url !== null) {
                $candidates[] = $url . ' ' . $width . 'w';
            }
        }

        return $candidates;
    }

    private function publisher(): MediaPublisher
    {
        if ($this->publisher === null) {
            throw new RuntimeException(sprintf(
                'Cannot resolve a public URL for "%s" without a media publisher',
                $this->source->path(),
            ));
        }

        return $this->publisher;
    }

    /**
     * The widths asked for a srcset: positive integers, smallest first.
     *
     * @param array<mixed> $widths
     * @return list<int>
     */
    private function widths(array $widths): array
    {
        foreach ($widths as $width) {
            if (!is_int($width) || $width < 1) {
                throw new InvalidArgumentException(sprintf(
                    'srcset widths must be positive integers, got %s',
                    is_scalar($width) ? var_export($width, true) : get_debug_type($width),
                ));
            }
        }

        /** @var list<int> $widths */
        $widths = array_values(array_unique($widths));
        sort($widths);

        return $widths;
    }

    /**
     * A copy cropped to the largest region of the given shape inside the current
     * one, placed around the focal point and kept within the current region.
     */
    private function cropTo(int $width, int $height): self
    {
        $aspect = $width / $height;

        // Wider than the target keeps the full height; otherwise the full width.
        $wider = ($this->regionWidth / $this->regionHeight) > $aspect;
        $newWidth = $wider ? $this->regionHeight * $aspect : $this->regionWidth;
        $newHeight = $wider ? $this->regionHeight : $this->regionWidth / $aspect;

        [$focusX, $focusY] = $this->focus();

        $copy = clone $this;
        $copy->x = self::clamp(
            $focusX - ($newWidth / 2),
            $this->x,
            $this->x + $this->regionWidth - $newWidth,
        );
        $copy->y = self::clamp(
            $focusY - ($newHeight / 2),
            $this->y,
            $this->y + $this->regionHeight - $newHeight,
        );
        $copy->regionWidth = $newWidth;
        $copy->regionHeight = $newHeight;

        return $copy;
    }

    /**
     * The point to keep in frame, in source pixels: the sidecar's `focus`
     * (`[x, y]` as fractions of the width and height), or the centre of the
     * current region.
     *
     * @return array{float, float}
     */
    private function focus(): array
    {
        $focus = $this->source->get('focus');

        if (
            is_array($focus)
            && array_is_list($focus)
            && count($focus) === 2
            && is_numeric($focus[0])
            && is_numeric($focus[1])
            && $focus[0] >= 0
            && $focus[0] <= 1
            && $focus[1] >= 0
            && $focus[1] <= 1
        ) {
            return [
                (float) $focus[0] * $this->sourceWidth,
                (float) $focus[1] * $this->sourceHeight,
            ];
        }

        return [$this->x + ($this->regionWidth / 2), $this->y + ($this->regionHeight / 2)];
    }

    /**
     * Whether $value is a list of $count non-negative ints, those from index
     * $positiveFrom on at least 1.
     */
    private static function isPositiveList(mixed $value, int $count, int $positiveFrom): bool
    {
        if (!is_array($value) || !array_is_list($value) || count($value) !== $count) {
            return false;
        }

        foreach ($value as $index => $number) {
            if (!is_int($number) || $number < ($index >= $positiveFrom ? 1 : 0)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The source's format from its extension. An `.apng` is a PNG: animated, it
     * passes through; a single frame is resized like any PNG.
     */
    private static function sourceFormat(File $file): string
    {
        $extension = $file->extension();

        return $extension === 'apng' ? 'png' : self::normalizeFormat($extension);
    }

    private static function normalizeFormat(string $format): string
    {
        $format = strtolower($format);

        return $format === 'jpeg' ? 'jpg' : $format;
    }

    private static function assertPositive(int $width, int $height): void
    {
        if ($width < 1 || $height < 1) {
            throw new InvalidArgumentException(sprintf(
                'Image dimensions must be positive, got %dx%d',
                $width,
                $height,
            ));
        }
    }

    private static function clamp(float $value, float $min, float $max): float
    {
        return max($min, min($value, $max));
    }
}
