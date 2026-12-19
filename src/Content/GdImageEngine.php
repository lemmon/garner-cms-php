<?php

declare(strict_types=1);

namespace Garner\Content;

use Garner\Core\MutesWarnings;
use GdImage;
use LogicException;
use RuntimeException;

/**
 * Renders image transforms with PHP's GD extension: decode, apply EXIF
 * orientation, crop and resample in one pass, sharpen after a large reduction,
 * encode.
 *
 * What GD means in practice: metadata (EXIF, GPS included, and XMP) is not
 * carried over, and neither are colour profiles, so wide-gamut photos can shift
 * slightly. A transparent source keeps its alpha in PNG, WebP and AVIF, and is
 * flattened onto white for JPEG.
 *
 * GD holds every pixel in memory, 4 bytes each. Before decoding, the engine
 * estimates what it needs; when that is more than `memory_limit` allows, it
 * raises the limit for the request if the host lets it, and otherwise fails
 * with a message instead of a fatal out-of-memory error.
 *
 * @internal
 */
final class GdImageEngine implements ImageEngine
{
    use MutesWarnings;

    /**
     * Sharpen when the output is at most this fraction of the region's width:
     * GD's resampling visibly softens a large reduction.
     */
    private const SHARPEN_BELOW = 0.75;

    /**
     * A light unsharp kernel: the centre weighs 32 against eight neighbours at
     * -1, divided by their sum (24) so brightness stays the same.
     */
    private const SHARPEN_KERNEL = [[-1.0, -1.0, -1.0], [-1.0, 32.0, -1.0], [-1.0, -1.0, -1.0]];

    /**
     * The GD function that writes each format.
     */
    private const ENCODERS = [
        'jpg' => 'imagejpeg',
        'png' => 'imagepng',
        'gif' => 'imagegif',
        'webp' => 'imagewebp',
        'avif' => 'imageavif',
    ];

    private const BYTES_PER_PIXEL = 4;
    private const MEMORY_HEADROOM = 16 * 1024 * 1024;

    public function supports(string $format): bool
    {
        // A host may load GD but disable imagetypes() itself.
        if (!function_exists('imagetypes')) {
            return false;
        }

        $type = match ($format) {
            'jpg' => IMG_JPG,
            'png' => IMG_PNG,
            'gif' => IMG_GIF,
            'webp' => IMG_WEBP,
            'avif' => IMG_AVIF,
            default => 0,
        };

        // imagetypes() reports what GD was built with, even when
        // disable_functions has removed the encoder.
        return $type !== 0
        && (imagetypes() & $type) !== 0
        && function_exists(self::ENCODERS[$format]);
    }

    public function render(ImageTransform $transform, string $target): void
    {
        $file = $transform->file();

        if ($transform->isPassthrough()) {
            throw new LogicException(sprintf(
                '"%s" is served as is and has nothing to render',
                $file->filename(),
            ));
        }

        if (!extension_loaded('gd')) {
            throw new RuntimeException('Resizing images needs the GD extension for PHP');
        }

        $format = $transform->outputFormat();

        if (!$this->supports($format)) {
            throw new RuntimeException(sprintf(
                'GD on this server cannot write %s images',
                strtoupper($format),
            ));
        }

        $info = $this->muted(static fn(): array|false => getimagesize($file->path()));

        if ($info === false) {
            throw new RuntimeException(sprintf(
                'Unable to read "%s" as an image',
                $file->filename(),
            ));
        }

        $orientation = $info[2] === IMAGETYPE_JPEG ? ImageInfo::orientation($file->path()) : 1;

        // The recipe was measured on the source as it was then; a source
        // replaced since would be sampled out of bounds, or (now animated)
        // flattened instead of passed through.
        $displayed = $orientation >= 5 ? [$info[1], $info[0]] : [$info[0], $info[1]];

        if ($displayed !== $transform->sourceSize() || ImageInfo::isAnimated($file->path())) {
            throw new RuntimeException(sprintf(
                '"%s" changed while it was being resized',
                $file->filename(),
            ));
        }
        $region = $transform->region();
        $width = $transform->width();
        $height = $transform->height();
        $sharpen =
            $width <= ($region['width'] * self::SHARPEN_BELOW)
            && $this->isOpaque($info[2], $format);

        // Peak memory: the decoded source, plus the larger of the decoder's
        // own buffer (PNG, WebP and AVIF decode the whole image before GD copies
        // it in) and a turned copy; then the output, twice while it's sharpened.
        $decoder = match ($info[2]) {
            IMAGETYPE_JPEG => 0,
            IMAGETYPE_AVIF => 2,
            default => 1,
        };
        $this->reserveMemory(
            $file->filename(),
            (self::imageBytes($info[0], $info[1]) * (1 + max($decoder, $orientation === 1 ? 0 : 1)))
            + (self::imageBytes($width, $height) * ($sharpen ? 2 : 1)),
        );

        $source = $this->orient($this->decode($file, $info[2]), $orientation);
        $output = $this->resample($source, $region, $width, $height, opaque: $format === 'jpg');
        unset($source);

        if ($sharpen) {
            imageconvolution($output, self::SHARPEN_KERNEL, 24.0, 0.0);
        }

        $this->encode($output, $format, $transform->outputQuality(), $target);
    }

    private function decode(File $file, int $type): GdImage
    {
        $path = $file->path();
        $decoder = match ($type) {
            IMAGETYPE_JPEG => 'imagecreatefromjpeg',
            IMAGETYPE_PNG => 'imagecreatefrompng',
            IMAGETYPE_GIF => 'imagecreatefromgif',
            IMAGETYPE_WEBP => 'imagecreatefromwebp',
            IMAGETYPE_AVIF => 'imagecreatefromavif',
            default => null,
        };
        // GD can be built without any of these formats; its function is then missing.
        $image = $decoder !== null && function_exists($decoder)
            ? $this->muted(static fn(): mixed => $decoder($path))
            : false;

        if (!$image instanceof GdImage) {
            throw new RuntimeException(sprintf(
                'GD on this server cannot read "%s"',
                $file->filename(),
            ));
        }

        // Palette images (GIF, some PNGs) become truecolor so resampling blends
        // smoothly and transparency turns into an alpha channel.
        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        return $image;
    }

    /**
     * Turn the stored pixels upright, as browsers show them: EXIF orientation
     * 2–8 is a mirror, a turn, or both.
     */
    private function orient(GdImage $image, int $orientation): GdImage
    {
        // imagerotate() turns counter-clockwise; 270 is a quarter turn clockwise.
        $turn = match ($orientation) {
            3 => 180,
            5, 6, 7 => 270,
            8 => 90,
            default => 0,
        };

        if ($turn !== 0) {
            $turned = imagerotate($image, $turn, 0);

            if ($turned === false) {
                throw new RuntimeException('Unable to rotate the image');
            }

            $image = $turned;
        }

        $flip = match ($orientation) {
            2, 5 => IMG_FLIP_HORIZONTAL,
            4, 7 => IMG_FLIP_VERTICAL,
            default => null,
        };

        if ($flip !== null) {
            imageflip($image, $flip);
        }

        return $image;
    }

    /**
     * Crop and resize in one resample, onto transparency, or onto white when
     * the output (JPEG) has no alpha.
     *
     * @param array{x: int, y: int, width: int, height: int} $region
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function resample(
        GdImage $source,
        array $region,
        int $width,
        int $height,
        bool $opaque,
    ): GdImage {
        $output = imagecreatetruecolor($width, $height);

        // Fill without blending, then blend onto white for opaque output, or
        // copy the alpha channel as it is.
        imagealphablending($output, false);
        imagefill(
            $output,
            0,
            0,
            (int) (
                $opaque
                    ? imagecolorallocate($output, 255, 255, 255)
                    : imagecolorallocatealpha($output, 0, 0, 0, 127)
            ),
        );
        imagealphablending($output, $opaque);
        imagesavealpha($output, !$opaque);

        imagecopyresampled(
            $output,
            $source,
            0,
            0,
            $region['x'],
            $region['y'],
            $width,
            $height,
            $region['width'],
            $region['height'],
        );

        return $output;
    }

    private function encode(GdImage $image, string $format, ?int $quality, string $target): void
    {
        if ($format === 'jpg') {
            imageinterlace($image, true);
        }

        if ($format === 'gif') {
            $image = $this->gifPalette($image);
        }

        $bytes = $this->encoded($image, $format, $quality);
        // Encode in memory, then write: an encoder can report success with
        // nothing to show (WebP past 16383 pixels), and a full disk or a quota
        // can cut a write short. Either must not leave a file to publish.
        $written = $bytes === ''
            ? false
            : $this->muted(static fn(): int|false => file_put_contents($target, $bytes));

        if ($written !== strlen($bytes)) {
            if (is_file($target)) {
                $this->muted(static fn(): bool => unlink($target));
            }

            throw new RuntimeException(sprintf(
                'Unable to write the %s image to "%s"',
                strtoupper($format),
                $target,
            ));
        }
    }

    /**
     * The encoded image, or an empty string when the encoder fails.
     */
    private function encoded(GdImage $image, string $format, ?int $quality): string
    {
        $encoder = self::ENCODERS[$format] ?? null;

        if ($encoder === null) {
            return '';
        }

        // PNG and GIF take no quality; -1 is the encoder's own default.
        $arguments = in_array($format, ['png', 'gif'], true)
            ? [$image]
            : [$image, null, $quality ?? -1];
        ob_start();

        try {
            $encoded = $this->muted(static fn(): mixed => $encoder(...$arguments));
        } finally {
            $bytes = (string) ob_get_clean();
        }

        return $encoded === true ? $bytes : '';
    }

    /**
     * GIF has no alpha channel, only one fully transparent colour, and GD drops
     * alpha when it reduces colours. So reduce to 255 colours, keeping a slot
     * for transparency, and give it every mostly transparent pixel, read from
     * the image before the reduction.
     */
    private function gifPalette(GdImage $image): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $palette = imagecrop($image, ['x' => 0, 'y' => 0, 'width' => $width, 'height' => $height]);

        if ($palette === false) {
            throw new RuntimeException('Unable to copy the image for GIF');
        }

        imagetruecolortopalette($palette, true, 255);
        $transparent = null;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                // Truecolor alpha runs from 0 (opaque) to 127, in the top bits.
                if (((int) imagecolorat($image, $x, $y) >> 24) < 64) {
                    continue;
                }

                $transparent ??= (int) imagecolorallocate($palette, 0, 0, 0);
                imagesetpixel($palette, $x, $y, $transparent);
            }
        }

        if ($transparent !== null) {
            imagecolortransparent($palette, $transparent);
        }

        return $palette;
    }

    /**
     * Sharpening convolves colour but not alpha, which darkens the edges of
     * transparent areas, so only results without transparency are sharpened: a
     * JPEG source, or JPEG output (flattened onto white).
     */
    private function isOpaque(int $sourceType, string $format): bool
    {
        return $sourceType === IMAGETYPE_JPEG || $format === 'jpg';
    }

    /**
     * Make sure $bytes more (source copies plus output) fits in
     * memory_limit, raising the limit for this request if the host allows it.
     */
    private function reserveMemory(string $filename, int $bytes): void
    {
        $limit = self::bytes((string) ini_get('memory_limit'));

        if ($limit < 0) {
            return;
        }

        $required = memory_get_usage(true) + $bytes + self::MEMORY_HEADROOM;

        if ($required <= $limit) {
            return;
        }

        $raised = (int) ceil($required / 1_048_576) . 'M';
        $this->muted(static fn(): string|false => ini_set('memory_limit', $raised));

        if (self::bytes((string) ini_get('memory_limit')) >= $required) {
            return;
        }

        throw new RuntimeException(sprintf(
            'Resizing "%s" needs about %d MB of memory, more than memory_limit (%s) allows; raise memory_limit or use a smaller image',
            $filename,
            (int) ceil($required / 1_048_576),
            ini_get('memory_limit'),
        ));
    }

    /**
     * Memory for a truecolor image: GD allocates each row on its own, and PHP
     * rounds an allocation past 3 KB up to whole 4 KB pages.
     */
    private static function imageBytes(int $width, int $height): int
    {
        $row = $width * self::BYTES_PER_PIXEL;

        return $height * ($row > 3072 ? (int) ceil($row / 4096) * 4096 : $row);
    }

    /**
     * A php.ini size ("128M", "1G", "-1") in bytes; -1 means no limit.
     */
    private static function bytes(string $value): int
    {
        $value = trim($value);

        if ($value === '' || $value === '-1') {
            return -1;
        }

        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1_073_741_824,
            'm' => $number * 1_048_576,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
