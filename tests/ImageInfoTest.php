<?php

declare(strict_types=1);

namespace Garner\Tests;

use Garner\Content\ImageInfo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ImageInfoTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/garner-image-' . bin2hex(random_bytes(6));
        mkdir($this->dir);

        // Garner's error handler turns warnings into exceptions; probing must
        // never emit one, whatever the file holds.
        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();

        new Filesystem()->remove($this->dir);
    }

    public function testReadsPngDimensions(): void
    {
        self::assertSame(
            [3200, 1800],
            ImageInfo::dimensions($this->write('a.png', ImageBytes::png(3200, 1800))),
        );
    }

    public function testReadsJpegDimensionsWithoutExif(): void
    {
        $path = $this->write('a.jpg', ImageBytes::jpeg(640, 480));

        self::assertSame([640, 480], ImageInfo::dimensions($path));
        self::assertSame(1, ImageInfo::orientation($path));
    }

    /**
     * @return iterable<string, array{int, bool, array{int, int}}>
     */
    public static function orientations(): iterable
    {
        yield 'upright' => [1, false, [640, 480]];
        yield 'upside down' => [3, false, [640, 480]];
        yield 'quarter turn, little endian' => [6, false, [480, 640]];
        yield 'quarter turn, big endian' => [6, true, [480, 640]];
        yield 'other quarter turn' => [8, true, [480, 640]];
        yield 'mirrored and turned' => [5, false, [480, 640]];
    }

    /**
     * @param array{int, int} $expected
     */
    #[DataProvider('orientations')]
    public function testAppliesExifOrientationTheWayBrowsersDo(
        int $orientation,
        bool $bigEndian,
        array $expected,
    ): void {
        $path = $this->write('a.jpg', ImageBytes::jpeg(640, 480, $orientation, $bigEndian));

        self::assertSame($orientation, ImageInfo::orientation($path));
        self::assertSame($expected, ImageInfo::dimensions($path));
    }

    /**
     * @return iterable<string, array{string, array{int, int}|null}>
     */
    public static function svgs(): iterable
    {
        yield 'width and height' => ['width="120" height="40"', [120, 40]];
        yield 'pixel units, single quotes' => ["width='120px' height='40.4px'", [120, 40]];
        yield 'viewBox only' => ['viewBox="0 0 300 150"', [300, 150]];
        yield 'viewBox with commas' => ['viewBox="0,0,300,150"', [300, 150]];
        yield 'width scales the viewBox' => ['width="600" viewBox="0 0 300 150"', [600, 300]];
        yield 'height scales the viewBox' => ['height="75" viewBox="0 0 300 150"', [150, 75]];
        yield 'relative units fall back to the viewBox' => [
            'width="10em" height="5em" viewBox="0 0 30 15"',
            [30, 15],
        ];
        yield 'stroke-width is not the width' => ['stroke-width="4" viewBox="0 0 30 15"', [30, 15]];
        yield '">" inside a quoted value' => [
            'aria-label="1 > 0" width="120" height="40"',
            [120, 40],
        ];
    }

    /**
     * @param array{int, int}|null $expected
     */
    #[DataProvider('svgs')]
    public function testReadsTheSizeAnSvgDeclares(string $attributes, ?array $expected): void
    {
        $svg =
            "<?xml version=\"1.0\"?>\n<!-- logo -->\n"
            . '<svg xmlns="http://www.w3.org/2000/svg" '
            . $attributes
            . '><rect width="1" height="1"/></svg>';

        self::assertSame($expected, ImageInfo::dimensions($this->write('logo.svg', $svg)));
    }

    public function testSvgMarkupInsideACommentIsNotTheRoot(): void
    {
        $svg = '<!-- <svg width="12" height="9"/> --><svg xmlns="http://www.w3.org/2000/svg" width="100" height="200"/>';

        self::assertSame([100, 200], ImageInfo::dimensions($this->write('logo.svg', $svg)));
    }

    public function testFillBytesBeforeTheExifMarkerAreSkipped(): void
    {
        $path = $this->write('a.jpg', ImageBytes::jpeg(640, 480, orientation: 6, fillBytes: 2));

        self::assertSame(6, ImageInfo::orientation($path));
        self::assertSame([480, 640], ImageInfo::dimensions($path));
    }

    public function testAnOrientationEntryWithTheWrongCountIsIgnored(): void
    {
        $path = $this->write('a.jpg', ImageBytes::jpeg(
            640,
            480,
            orientation: 6,
            orientationCount: 0,
        ));

        self::assertSame(1, ImageInfo::orientation($path));
        self::assertSame([640, 480], ImageInfo::dimensions($path));
    }

    public function testBrokenExifFallsBackToStoredDimensions(): void
    {
        $path = $this->write('a.jpg', ImageBytes::jpegWithBrokenExif(640, 480));

        self::assertSame(1, ImageInfo::orientation($path));
        self::assertSame([640, 480], ImageInfo::dimensions($path));
    }

    public function testNonImagesAndMissingFilesHaveNoDimensions(): void
    {
        self::assertNull(ImageInfo::dimensions($this->write('fake.jpg', 'JPEGDATA')));
        self::assertNull(ImageInfo::dimensions($this->write('empty.png', '')));
        self::assertNull(ImageInfo::dimensions($this->write(
            'fluid.svg',
            '<svg xmlns="http://www.w3.org/2000/svg" width="100%" height="100%"/>',
        )));
        self::assertNull(ImageInfo::dimensions($this->write('notes.svg', 'not a drawing')));
        self::assertNull(ImageInfo::dimensions($this->dir . '/missing.png'));
        self::assertSame(1, ImageInfo::orientation($this->dir . '/missing.jpg'));
        self::assertSame(1, ImageInfo::orientation($this->write('b.png', ImageBytes::png(1, 1))));
    }

    private function write(string $name, string $bytes): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $bytes);

        return $path;
    }
}
