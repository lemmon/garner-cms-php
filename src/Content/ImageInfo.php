<?php

declare(strict_types=1);

namespace Garner\Content;

use Garner\Core\MutesWarnings;

/**
 * Reads facts about an image file from its own bytes: its displayed dimensions
 * and, for JPEG, its EXIF orientation. Only headers are read, never pixel data,
 * so probing a large photo costs a few kilobytes of I/O.
 *
 * The orientation reader is self-contained rather than built on ext-exif, which
 * is optional on many hosts and warns on malformed data (Garner's error handler
 * would turn that into a 500).
 *
 * @internal
 */
final class ImageInfo
{
    use MutesWarnings;

    /**
     * How far into an SVG to look for its root element: past an XML
     * declaration, comments, and a doctype, without reading a whole drawing.
     */
    private const SVG_HEAD_BYTES = 8192;

    private const ORIENTATION_TAG = 0x0112;
    private const TIFF_SHORT = 3;

    /**
     * Width and height as a browser displays the image, or null when the file is
     * not an image Garner can read. A JPEG whose EXIF orientation turns it a
     * quarter turn reports its dimensions swapped, the way browsers apply it. An
     * SVG reports the size its root element declares; see svgDimensions().
     *
     * @return array{int, int}|null
     */
    public static function dimensions(string $path): ?array
    {
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'svg') {
            return self::svgDimensions($path);
        }

        $info = new self()->muted(static fn(): array|false => getimagesize($path));

        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            return null;
        }

        [$width, $height] = [$info[0], $info[1]];

        if ($info[2] === IMAGETYPE_JPEG && self::orientation($path) >= 5) {
            return [$height, $width];
        }

        return [$width, $height];
    }

    /**
     * The size an SVG's root element declares: its `width` and `height` when
     * they are plain numbers or pixels, otherwise the `viewBox` size, scaled to
     * match when only one side is given in pixels. Null when neither says, such
     * as a drawing sized in percent with no viewBox. Read here rather than with
     * getimagesize(), which handles SVG only from PHP 8.5.
     *
     * @return array{int, int}|null
     */
    private static function svgDimensions(string $path): ?array
    {
        $head = new self()->muted(
            static fn(): string|false => file_get_contents(
                $path,
                false,
                null,
                0,
                self::SVG_HEAD_BYTES,
            ),
        );

        if (!is_string($head)) {
            return null;
        }

        // Skip comments, which can hold markup of their own, and let quoted
        // attribute values contain ">".
        $head = (string) preg_replace('/<!--.*?(?:-->|$)/s', '', $head);

        if (preg_match('/<svg\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i', $head, $root) !== 1) {
            return null;
        }

        $attribute = static function (string $name) use ($root): ?string {
            $pattern = '/(?<![\w:-])' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i';

            return preg_match($pattern, $root[0], $match) === 1 ? $match[2] ?? $match[1] : null;
        };

        $width = self::svgLength($attribute('width'));
        $height = self::svgLength($attribute('height'));

        $box = preg_split('/[\s,]+/', trim($attribute('viewBox') ?? ''));
        [$boxWidth, $boxHeight] = is_array($box)
        && count($box) === 4
        && is_numeric($box[2])
        && is_numeric($box[3])
            ? [(float) $box[2], (float) $box[3]]
            : [0.0, 0.0];
        $hasBox = $boxWidth > 0 && $boxHeight > 0;

        [$width, $height] = match (true) {
            $width !== null && $height !== null => [$width, $height],
            $width !== null && $hasBox => [$width, ($width * $boxHeight) / $boxWidth],
            $height !== null && $hasBox => [($height * $boxWidth) / $boxHeight, $height],
            $hasBox => [$boxWidth, $boxHeight],
            default => [0.0, 0.0],
        };

        $width = (int) round($width);
        $height = (int) round($height);

        return $width > 0 && $height > 0 ? [$width, $height] : null;
    }

    /**
     * An SVG length in pixels, or null for anything else (`50%`, `10em`).
     */
    private static function svgLength(?string $value): ?float
    {
        if (
            $value === null
            || preg_match('/^\s*(\d+(?:\.\d+)?|\.\d+)\s*(?:px)?\s*$/i', $value, $match) !== 1
        ) {
            return null;
        }

        $length = (float) $match[1];

        return $length > 0 ? $length : null;
    }

    /**
     * The EXIF orientation (1–8) of a JPEG, or 1 (as stored) when the file is not
     * a JPEG, carries no orientation, or its EXIF block is malformed. Values 5–8
     * mean the stored pixels are a quarter turn from how the image is shown.
     */
    public static function orientation(string $path): int
    {
        $handle = new self()->muted(static fn(): mixed => fopen($path, 'rb'));

        if (!is_resource($handle)) {
            return 1;
        }

        try {
            return self::jpegOrientation($handle);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Walk the JPEG segments before the image data, looking for the APP1 segment
     * that holds EXIF. Every segment here carries a two-byte length, so the walk
     * skips each one in a single seek.
     *
     * @param resource $handle
     */
    private static function jpegOrientation($handle): int
    {
        if (fread($handle, 2) !== "\xFF\xD8") {
            return 1;
        }

        while (true) {
            if (fread($handle, 1) !== "\xFF") {
                return 1;
            }

            // A marker may be preceded by any number of 0xFF fill bytes.
            do {
                $byte = fread($handle, 1);
            } while ($byte === "\xFF");

            if ($byte === false || $byte === '') {
                return 1;
            }

            $marker = ord($byte);

            // Start of scan or end of image: EXIF always comes before both.
            if ($marker === 0xDA || $marker === 0xD9) {
                return 1;
            }

            $length = self::unpackInt('n', (string) fread($handle, 2), 0);

            if ($length < 2) {
                return 1;
            }

            if ($marker !== 0xE1) {
                if (fseek($handle, $length - 2, SEEK_CUR) !== 0) {
                    return 1;
                }

                continue;
            }

            $payload = $length > 2 ? fread($handle, $length - 2) : '';

            if ($payload === false || strlen($payload) !== ($length - 2)) {
                return 1;
            }

            if (str_starts_with($payload, "Exif\0\0")) {
                return self::tiffOrientation(substr($payload, 6));
            }
        }
    }

    /**
     * Read the orientation tag from the first IFD of an EXIF TIFF block.
     */
    private static function tiffOrientation(string $tiff): int
    {
        [$short, $long] = match (substr($tiff, 0, 2)) {
            'II' => ['v', 'V'],
            'MM' => ['n', 'N'],
            default => [null, null],
        };

        if ($short === null || $long === null || self::unpackInt($short, $tiff, 2) !== 42) {
            return 1;
        }

        $ifd = self::unpackInt($long, $tiff, 4);
        $count = self::unpackInt($short, $tiff, $ifd);

        for ($i = 0; $i < $count; $i++) {
            $entry = $ifd + 2 + ($i * 12);

            if (($entry + 12) > strlen($tiff)) {
                return 1;
            }

            if (self::unpackInt($short, $tiff, $entry) !== self::ORIENTATION_TAG) {
                continue;
            }

            // Orientation is exactly one SHORT; anything else is malformed.
            if (
                self::unpackInt($short, $tiff, $entry + 2) !== self::TIFF_SHORT
                || self::unpackInt($long, $tiff, $entry + 4) !== 1
            ) {
                return 1;
            }

            $value = self::unpackInt($short, $tiff, $entry + 8);

            return $value >= 1 && $value <= 8 ? $value : 1;
        }

        return 1;
    }

    /**
     * Unpack one integer at $offset, or -1 when the bytes run out.
     */
    private static function unpackInt(string $format, string $bytes, int $offset): int
    {
        $size = in_array($format, ['n', 'v'], true) ? 2 : 4;

        if ($offset < 0 || ($offset + $size) > strlen($bytes)) {
            return -1;
        }

        $value = unpack($format, $bytes, $offset);

        return is_array($value) && is_int($value[1]) ? $value[1] : -1;
    }
}
