<?php

declare(strict_types=1);

namespace Garner\Tests;

/**
 * Builds minimal, header-only image files for tests, so dimension and EXIF
 * reading can be exercised without ext-gd or binary fixtures.
 */
final class ImageBytes
{
    public static function png(int $width, int $height): string
    {
        $ihdr = 'IHDR' . pack('NN', $width, $height) . "\x08\x02\x00\x00\x00";

        return "\x89PNG\r\n\x1A\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr));
    }

    /**
     * A baseline JPEG with a JFIF segment, an optional EXIF orientation in
     * either byte order, and a frame header carrying the stored dimensions.
     */
    public static function jpeg(
        int $width,
        int $height,
        ?int $orientation = null,
        bool $bigEndian = false,
        int $fillBytes = 0,
        int $orientationCount = 1,
    ): string {
        $bytes = "\xFF\xD8";
        $bytes .= self::segment("\xE0", "JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00");

        if ($orientation !== null) {
            [$short, $long] = $bigEndian ? ['n', 'N'] : ['v', 'V'];
            $tiff =
                ($bigEndian ? 'MM' : 'II')
                . pack($short, 42)
                . pack($long, 8)
                . pack($short, 1)
                . pack($short, 0x0112)
                . pack($short, 3)
                . pack($long, $orientationCount)
                . pack($short, $orientation)
                . "\x00\x00"
                . pack($long, 0);
            // Fill bytes: extra 0xFF before the marker, which JPEG allows.
            $bytes .=
                str_repeat("\xFF", $fillBytes) . self::segment("\xE1", "Exif\x00\x00" . $tiff);
        }

        $bytes .= self::segment(
            "\xC0",
            "\x08" . pack('nn', $height, $width) . "\x03\x01\x11\x00\x02\x11\x01\x03\x11\x01",
        );
        $bytes .= self::segment("\xDA", "\x03\x01\x00\x02\x11\x03\x11\x00\x3F\x00");

        return $bytes . "\xFF\xD9";
    }

    /**
     * A JPEG whose APP1 segment claims EXIF but holds a truncated TIFF block.
     */
    public static function jpegWithBrokenExif(int $width, int $height): string
    {
        $bytes = "\xFF\xD8" . self::segment("\xE1", "Exif\x00\x00II\x2A\x00\xFF\xFF\x00\x00");
        $bytes .= self::segment(
            "\xC0",
            "\x08" . pack('nn', $height, $width) . "\x03\x01\x11\x00\x02\x11\x01\x03\x11\x01",
        );

        return $bytes . "\xFF\xD9";
    }

    /**
     * A real JPEG with an EXIF orientation segment inserted after its start
     * marker, the way a camera stores a turned photo.
     */
    public static function withOrientation(string $jpeg, int $orientation): string
    {
        $tiff =
            'II'
            . pack('v', 42)
            . pack('V', 8)
            . pack('v', 1)
            . pack('v', 0x0112)
            . pack('v', 3)
            . pack('V', 1)
            . pack('v', $orientation)
            . "\x00\x00"
            . pack('V', 0);

        return "\xFF\xD8" . self::segment("\xE1", "Exif\x00\x00" . $tiff) . substr($jpeg, 2);
    }

    /**
     * A GIF of 1 × 1 frames: more than one is an animation. Each frame has a
     * graphic control extension unless $control is false, and the palette's
     * last byte is $lastColorByte.
     */
    public static function gif(
        int $frames,
        bool $control = true,
        string $lastColorByte = "\x00",
    ): string {
        $frame =
            ($control ? "\x21\xF9\x04\x01\x0A\x00\x00\x00" : '')
            . "\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00"
            . "\x02\x02\x44\x01\x00";

        return (
            "GIF89a\x01\x00\x01\x00\x80\x00\x00\xFF\xFF\xFF\x00\x00"
            . $lastColorByte
            . str_repeat($frame, $frames)
            . "\x3B"
        );
    }

    /**
     * A 1 × 1 PNG header with the given chunks (type => data, in order) between
     * its header chunk and its end.
     *
     * @param list<array{string, string}> $chunks
     */
    public static function pngWith(array $chunks): string
    {
        $bytes = substr(self::png(1, 1), 0, 33);

        foreach ([...$chunks, ['IEND', '']] as [$type, $data]) {
            $bytes .= pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        }

        return $bytes;
    }

    private static function segment(string $marker, string $payload): string
    {
        return "\xFF" . $marker . pack('n', strlen($payload) + 2) . $payload;
    }
}
