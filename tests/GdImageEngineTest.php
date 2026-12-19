<?php

declare(strict_types=1);

namespace Garner\Tests;

use Garner\Content\File;
use Garner\Content\GdImageEngine;
use Garner\Content\ImageInfo;
use GdImage;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

#[RequiresPhpExtension('gd')]
final class GdImageEngineTest extends TestCase
{
    private const RED = [255, 0, 0];
    private const GREEN = [0, 255, 0];
    private const BLUE = [0, 0, 255];
    private const YELLOW = [255, 255, 0];

    private string $dir;
    private GdImageEngine $engine;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/garner-gd-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->engine = new GdImageEngine();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    public function testResizesToTheRecipe(): void
    {
        $file = $this->save('wide.png', $this->halves(400, 200), 'png');
        $out = $this->render($file->resize(100), 'out.png');

        $info = getimagesize($out);

        self::assertNotFalse($info);
        self::assertSame([100, 50, IMAGETYPE_PNG], array_slice($info, 0, 3));
    }

    public function testCropsAroundTheFocalPoint(): void
    {
        $file = $this->save('wide.png', $this->halves(400, 200), 'png');

        file_put_contents($this->dir . '/wide.png.json', '{"focus": [0, 0.5]}');
        $left = $this->load($this->render(new File($file->path())->crop(100, 100), 'left.png'));

        file_put_contents($this->dir . '/wide.png.json', '{"focus": [1, 0.5]}');
        $right = $this->load($this->render(new File($file->path())->crop(100, 100), 'right.png'));

        // Left half red, right half blue: each crop keeps only its side.
        foreach ([[0, 0], [99, 0], [50, 50], [99, 99]] as [$x, $y]) {
            self::assertColor(self::RED, $left, $x, $y);
            self::assertColor(self::BLUE, $right, $x, $y);
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function orientations(): iterable
    {
        foreach (range(1, 8) as $orientation) {
            yield 'orientation ' . $orientation => [$orientation];
        }
    }

    #[DataProvider('orientations')]
    public function testTurnsEveryExifOrientationUpright(int $orientation): void
    {
        $this->requireFormats('jpg');
        $upright = $this->quadrants(80, 40);
        ob_start();
        imagejpeg($this->stored($upright, $orientation), null, 100);
        $jpeg = (string) ob_get_clean();
        file_put_contents(
            $this->dir . '/photo.jpg',
            ImageBytes::withOrientation($jpeg, $orientation),
        );

        $out = $this->load($this->render(
            new File($this->dir . '/photo.jpg')->format('png'),
            'out.png',
        ));

        self::assertSame([80, 40], [imagesx($out), imagesy($out)]);
        self::assertColor(self::RED, $out, 10, 10);
        self::assertColor(self::GREEN, $out, 70, 10);
        self::assertColor(self::BLUE, $out, 10, 30);
        self::assertColor(self::YELLOW, $out, 70, 30);
    }

    public function testTransparencyIsKeptOrFlattenedOntoWhite(): void
    {
        $this->requireFormats('webp', 'jpg');
        $image = imagecreatetruecolor(100, 100);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, 25, 25, 74, 74, (int) imagecolorallocate($image, 255, 0, 0));
        $file = $this->save('badge.png', $image, 'png');

        $png = $this->load($this->render($file->resize(50), 'out.png'));
        $webp = $this->load($this->render($file->resize(50)->format('webp'), 'out.webp'));
        $jpeg = $this->load($this->render($file->resize(50)->format('jpg'), 'out.jpg'));

        self::assertSame(127, self::rgba($png, 0, 0)['alpha']);
        self::assertGreaterThan(120, self::rgba($webp, 0, 0)['alpha']);
        self::assertColor([255, 255, 255], $jpeg, 0, 0);
        self::assertColor(self::RED, $jpeg, 25, 25);
    }

    public function testWritesEveryFormatThisServerSupports(): void
    {
        $file = $this->save('photo.png', $this->quadrants(300, 200), 'png');
        $types = [
            'jpg' => IMAGETYPE_JPEG,
            'png' => IMAGETYPE_PNG,
            'gif' => IMAGETYPE_GIF,
            'webp' => IMAGETYPE_WEBP,
            'avif' => IMAGETYPE_AVIF,
        ];

        foreach ($types as $format => $type) {
            if (!$this->engine->supports($format)) {
                continue;
            }

            $info = getimagesize($this->render(
                $file->resize(150)->format($format),
                'out.' . $format,
            ));
            self::assertNotFalse($info, $format);
            self::assertSame([150, 100, $type], array_slice($info, 0, 3), $format);
        }

        self::assertFalse($this->engine->supports('bmp'));
    }

    public function testRaisesTheMemoryLimitForALargeImage(): void
    {
        $file = $this->save('large.png', imagecreatetruecolor(3000, 3000), 'png');
        $before = (string) ini_get('memory_limit');
        // Leave less room than a 3000 × 3000 image needs (36 MB).
        ini_set(
            'memory_limit',
            (int) ceil((memory_get_usage(true) + (20 * 1_048_576)) / 1_048_576) . 'M',
        );

        try {
            $this->render($file->resize(100), 'out.png');
            $raised = (string) ini_get('memory_limit');
        } finally {
            ini_set('memory_limit', $before);
        }

        self::assertGreaterThan(
            memory_get_usage(true) + (36 * 1_048_576),
            (int) $raised * 1_048_576,
        );
    }

    public function testTransparentGifStaysTransparent(): void
    {
        $this->requireFormats('gif');
        $image = imagecreate(40, 40);
        $clear = (int) imagecolorallocate($image, 1, 25, 50);
        imagecolortransparent($image, $clear);
        imagefilledrectangle($image, 10, 10, 29, 29, $this->color($image, self::RED));
        imagegif($image, $this->dir . '/logo.gif');

        $out = $this->load($this->render(
            new File($this->dir . '/logo.gif')->resize(20),
            'out.gif',
        ));
        $transparent = imagecolortransparent($out);

        self::assertGreaterThanOrEqual(0, $transparent);
        self::assertSame($transparent, imagecolorat($out, 0, 0));
        self::assertNotSame($transparent, imagecolorat($out, 10, 10));
        self::assertColor(self::RED, $out, 10, 10);
    }

    public function testAnEncoderThatWritesNothingFails(): void
    {
        $this->requireFormats('webp');
        // WebP stops at 16383 pixels; GD still reports success.
        $file = $this->save('strip.png', imagecreatetruecolor(16_384, 4), 'png');

        try {
            $this->render($file->format('webp'), 'out.webp');
            self::fail('Expected a RuntimeException');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('WEBP', $e->getMessage());
        }

        self::assertFileDoesNotExist($this->dir . '/out.webp');
    }

    public function testAFailedWriteLeavesNoFile(): void
    {
        $file = $this->save('photo.png', $this->quadrants(40, 20), 'png');

        $this->expectException(RuntimeException::class);
        $this->engine->render($file->resize(20), $this->dir . '/missing/out.png');
    }

    public function testASourceResizedSinceTheRecipeWasMadeIsRefused(): void
    {
        $recipe = $this->save('photo.png', $this->quadrants(400, 200), 'png')->resize(200);
        $this->save('photo.png', $this->quadrants(100, 50), 'png');

        $this->expectExceptionMessage('changed while it was being resized');
        $this->engine->render($recipe, $this->dir . '/out.png');
    }

    public function testASourceAnimatedSinceTheRecipeWasMadeIsRefused(): void
    {
        file_put_contents($this->dir . '/moving.gif', ImageBytes::gif(1));
        $recipe = new File($this->dir . '/moving.gif')->resize(1);
        file_put_contents($this->dir . '/moving.gif', ImageBytes::gif(2));

        $this->expectExceptionMessage('changed while it was being resized');
        $this->engine->render($recipe->format('png'), $this->dir . '/out.png');
    }

    public function testApngExtensionPassesThroughOrResizesAsPng(): void
    {
        file_put_contents($this->dir . '/moving.apng', ImageBytes::pngWith([
            ['acTL', str_repeat("\x00", 8)],
            ['IDAT', ''],
        ]));
        $this->save('still.apng', $this->quadrants(40, 20), 'png');

        $moving = new File($this->dir . '/moving.apng');
        self::assertTrue($moving->isImage());
        self::assertTrue($moving->resize(10)->isPassthrough());
        self::assertSame('moving.apng', $moving->resize(10)->filename());

        $still = new File($this->dir . '/still.apng')->resize(20);
        self::assertFalse($still->isPassthrough());
        self::assertSame('still-20w.png', $still->filename());
        $info = getimagesize($this->render($still, $still->filename()));
        self::assertNotFalse($info);
        self::assertSame([20, 10, IMAGETYPE_PNG], array_slice($info, 0, 3));
    }

    public function testPassthroughHasNothingToRender(): void
    {
        file_put_contents(
            $this->dir . '/logo.svg',
            '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>',
        );

        $this->expectException(LogicException::class);
        $this->engine->render(
            new File($this->dir . '/logo.svg')->resize(5),
            $this->dir . '/out.svg',
        );
    }

    public function testAnimatedImagesPassThrough(): void
    {
        file_put_contents($this->dir . '/still.gif', ImageBytes::gif(1));
        file_put_contents($this->dir . '/moving.gif', ImageBytes::gif(2));
        file_put_contents(
            $this->dir . '/moving.webp',
            'RIFF' . pack('V', 22) . 'WEBPVP8X' . pack('V', 10) . "\x02" . str_repeat("\x00", 9),
        );
        file_put_contents($this->dir . '/moving.png', ImageBytes::pngWith([
            ['acTL', str_repeat("\x00", 8)],
            ['IDAT', ''],
        ]));
        file_put_contents(
            $this->dir . '/moving.avif',
            pack('N', 24) . 'ftypavis' . str_repeat("\x00", 12),
        );

        // Frames without control extensions, after a palette ending in a nonzero byte.
        file_put_contents(
            $this->dir . '/bare.gif',
            ImageBytes::gif(2, control: false, lastColorByte: "\xFE"),
        );
        file_put_contents($this->dir . '/coloured.gif', ImageBytes::gif(2, lastColorByte: "\xFE"));
        // The chunk name in a comment is not the chunk; one behind large metadata is.
        file_put_contents($this->dir . '/text.png', ImageBytes::pngWith([
            ['tEXt', "Comment\0acTL"],
            ['IDAT', ''],
        ]));
        file_put_contents($this->dir . '/late.png', ImageBytes::pngWith([
            ['zTXt', str_repeat('x', 100_000)],
            ['acTL', str_repeat("\x00", 8)],
            ['IDAT', ''],
        ]));
        // An image sequence named among the compatible brands.
        file_put_contents(
            $this->dir . '/compatible.avif',
            pack('N', 28) . 'ftypmsf1' . pack('N', 0) . 'avifmif1avis',
        );
        file_put_contents(
            $this->dir . '/still.avif',
            pack('N', 28) . 'ftypavif' . pack('N', 0) . 'avifmif1miaf',
        );

        self::assertFalse(ImageInfo::isAnimated($this->dir . '/still.gif'));
        self::assertFalse(ImageInfo::isAnimated($this->dir . '/text.png'));
        self::assertFalse(ImageInfo::isAnimated($this->dir . '/still.avif'));
        self::assertFalse(
            ImageInfo::isAnimated(
                $this->save('still.png', imagecreatetruecolor(2, 2), 'png')->path(),
            ),
        );

        $moving = [
            'moving.gif',
            'bare.gif',
            'coloured.gif',
            'moving.webp',
            'moving.png',
            'late.png',
            'moving.avif',
            'compatible.avif',
        ];

        foreach ($moving as $name) {
            self::assertTrue(ImageInfo::isAnimated($this->dir . '/' . $name), $name);
        }

        $gif = new File($this->dir . '/moving.gif')->resize(10);
        self::assertTrue($gif->isPassthrough());
        self::assertSame('moving.gif', $gif->filename());
        // Unlike SVG, a passthrough raster is never scaled up.
        self::assertSame([1, 1], [$gif->width(), $gif->height()]);
    }

    private function requireFormats(string ...$formats): void
    {
        foreach ($formats as $format) {
            if ($this->engine->supports($format)) {
                continue;
            }

            self::markTestSkipped(sprintf('GD on this PHP cannot write %s', $format));
        }
    }

    private function render(\Garner\Content\ImageTransform $transform, string $name): string
    {
        $this->engine->render($transform, $this->dir . '/' . $name);

        return $this->dir . '/' . $name;
    }

    private function save(string $name, GdImage $image, string $format): File
    {
        $path = $this->dir . '/' . $name;
        match ($format) {
            'png' => imagepng($image, $path),
            'jpg' => imagejpeg($image, $path, 100),
            default => self::fail('Unknown format ' . $format),
        };

        return new File($path);
    }

    private function load(string $path): GdImage
    {
        $image = imagecreatefromstring((string) file_get_contents($path));
        self::assertInstanceOf(GdImage::class, $image);

        return $image;
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function halves(int $width, int $height): GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle(
            $image,
            0,
            0,
            intdiv($width, 2) - 1,
            $height - 1,
            $this->color($image, self::RED),
        );
        imagefilledrectangle(
            $image,
            intdiv($width, 2),
            0,
            $width - 1,
            $height - 1,
            $this->color($image, self::BLUE),
        );

        return $image;
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function quadrants(int $width, int $height): GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        [$w, $h] = [intdiv($width, 2), intdiv($height, 2)];
        imagefilledrectangle($image, 0, 0, $w - 1, $h - 1, $this->color($image, self::RED));
        imagefilledrectangle($image, $w, 0, $width - 1, $h - 1, $this->color($image, self::GREEN));
        imagefilledrectangle($image, 0, $h, $w - 1, $height - 1, $this->color($image, self::BLUE));
        imagefilledrectangle(
            $image,
            $w,
            $h,
            $width - 1,
            $height - 1,
            $this->color($image, self::YELLOW),
        );

        return $image;
    }

    /**
     * The pixels a camera stores for an upright image and an EXIF orientation:
     * the inverse of what the engine applies.
     */
    private function stored(GdImage $upright, int $orientation): GdImage
    {
        $image = match ($orientation) {
            3 => imagerotate($upright, 180, 0),
            6 => imagerotate($upright, 90, 0),
            8 => imagerotate($upright, 270, 0),
            5, 7 => imagerotate($upright, 270, 0),
            default => $upright,
        };
        self::assertInstanceOf(GdImage::class, $image);

        match ($orientation) {
            2 => imageflip($image, IMG_FLIP_HORIZONTAL),
            4 => imageflip($image, IMG_FLIP_VERTICAL),
            // Transpose and transverse are their own inverses: turn, then mirror.
            5 => imageflip($image, IMG_FLIP_HORIZONTAL),
            7 => imageflip($image, IMG_FLIP_VERTICAL),
            default => null,
        };

        return $image;
    }

    /**
     * @param array{int<0, 255>, int<0, 255>, int<0, 255>} $rgb
     */
    private function color(GdImage $image, array $rgb): int
    {
        return (int) imagecolorallocate($image, ...$rgb);
    }

    /**
     * @param array{int<0, 255>, int<0, 255>, int<0, 255>} $expected
     */
    private static function assertColor(array $expected, GdImage $image, int $x, int $y): void
    {
        $actual = self::rgba($image, $x, $y);

        foreach (['red', 'green', 'blue'] as $i => $channel) {
            self::assertEqualsWithDelta(
                $expected[$i],
                $actual[$channel],
                40,
                sprintf('%s at %d,%d', $channel, $x, $y),
            );
        }
    }

    /**
     * @return array{red: int, green: int, blue: int, alpha: int}
     */
    private static function rgba(GdImage $image, int $x, int $y): array
    {
        $index = imagecolorat($image, $x, $y);
        self::assertNotFalse($index);

        return imagecolorsforindex($image, $index);
    }
}
