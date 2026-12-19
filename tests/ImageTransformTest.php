<?php

declare(strict_types=1);

namespace Garner\Tests;

use Garner\Content\File;
use Garner\Content\ImageTransform;
use Garner\Content\MediaPublisher;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ImageTransformTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/garner-transform-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    public function testResizeFitsTheWidthAndKeepsTheShape(): void
    {
        $hero = $this->png('hero.png', 3200, 1800)->resize(800);

        self::assertSame([800, 450], [$hero->width(), $hero->height()]);
        self::assertSame(['x' => 0, 'y' => 0, 'width' => 3200, 'height' => 1800], $hero->region());
        self::assertSame('hero-800w.png', $hero->filename());
    }

    public function testResizeFitsInsideABox(): void
    {
        $file = $this->png('hero.png', 3200, 1800);

        self::assertSame([800, 450], self::dimensions($file->resize(800, 800)));
        self::assertSame([533, 300], self::dimensions($file->resize(1000, 300)));
    }

    public function testNeverUpscales(): void
    {
        $file = $this->png('hero.png', 3200, 1800);

        self::assertSame([3200, 1800], self::dimensions($file->resize(4000)));
        self::assertSame('hero.png', $file->resize(4000)->filename());
        // The requested shape at the largest size that fits.
        self::assertSame([1800, 1800], self::dimensions($file->crop(4000, 4000)));
    }

    public function testRatioAfterAHeightBoundResizeStaysInsideTheBox(): void
    {
        $tall = $this->png('tall.png', 1000, 1500)->resize(800, 400);

        self::assertSame([267, 400], self::dimensions($tall));
        self::assertSame([200, 400], self::dimensions($tall->ratio(1, 2)));
    }

    public function testResizingACropToItsOwnWidthChangesNothing(): void
    {
        // 1080 × 540/960 is 607.5 source pixels wide: the crop's shape must not
        // be rounded away before the resize.
        $crop = $this->png('wide.png', 1920, 1080)->crop(540, 960);
        $resized = $crop->resize(540);

        self::assertSame([540, 960], self::dimensions($crop));
        self::assertSame([540, 960], self::dimensions($resized));
        self::assertSame($crop->key(), $resized->key());
    }

    public function testAnEquivalentCropIsNamedLikeAPlainResize(): void
    {
        $file = $this->png('hero.png', 3200, 1800);

        // A 16:9 crop of a 16:9 image crops nothing.
        self::assertSame('hero-800w.png', $file->ratio(16, 9)->resize(800)->filename());
        self::assertSame($file->resize(800)->key(), $file->ratio(16, 9)->resize(800)->key());
    }

    public function testCropCoversTheBoxFromTheCentre(): void
    {
        $card = $this->png('hero.png', 3200, 1800)->crop(400, 400);

        self::assertSame([400, 400], self::dimensions($card));
        self::assertSame(
            ['x' => 700, 'y' => 0, 'width' => 1800, 'height' => 1800],
            $card->region(),
        );
        self::assertSame('hero-400x400c.png', $card->filename());
    }

    public function testAChainCollapsesIntoOneRecipe(): void
    {
        $file = $this->png('hero.png', 3200, 1800);
        $chained = $file->crop(1600, 900)->resize(800);
        $direct = $file->crop(800, 450);

        self::assertSame(self::dimensions($direct), self::dimensions($chained));
        self::assertSame($direct->region(), $chained->region());
        self::assertSame($direct->filename(), $chained->filename());
        self::assertSame($direct->key(), $chained->key());
    }

    public function testRatioCropsWithoutResizing(): void
    {
        $card = $this->png('photo.png', 1200, 900)->ratio(16, 9);

        self::assertSame([1200, 675], self::dimensions($card));
        self::assertSame(['x' => 0, 'y' => 113, 'width' => 1200, 'height' => 675], $card->region());
        self::assertSame([800, 450], self::dimensions($card->resize(800)));
    }

    public function testRatioKeepsTheCurrentScale(): void
    {
        $square = $this->png('photo.png', 1200, 900)->resize(600)->ratio(1, 1);

        self::assertSame([450, 450], self::dimensions($square));
        self::assertSame(
            ['x' => 150, 'y' => 0, 'width' => 900, 'height' => 900],
            $square->region(),
        );
    }

    public function testCropsNestInsideEarlierCrops(): void
    {
        $nested = $this->png('photo.png', 1600, 900)->ratio(1, 1)->ratio(2, 1);

        self::assertSame(
            ['x' => 350, 'y' => 225, 'width' => 900, 'height' => 450],
            $nested->region(),
        );
    }

    public function testAnEdgeCropKeepsItsFullSizeInsideTheImage(): void
    {
        $this->png('wide.png', 1920, 1080, ['focus' => [1, 0.5]]);
        $file = new File($this->dir . '/wide.png');

        foreach ([[9, 16], [1, 1], [1, 4], [2, 3]] as [$width, $height]) {
            $crop = $file->ratio($width, $height);
            $region = $crop->region();

            // No pixel lost to rounding, and nothing outside the source.
            self::assertSame($crop->width(), $region['width']);
            self::assertSame(1920, $region['x'] + $region['width']);
        }
    }

    public function testCropsCentreOnTheSidecarFocalPoint(): void
    {
        $this->png('left.png', 3200, 1800, ['focus' => [0, 0.5]]);
        $this->png('right.png', 3200, 1800, ['focus' => [0.9, 0.5]]);
        $this->png('bogus.png', 3200, 1800, ['focus' => [2, 'x']]);

        self::assertSame(
            0,
            new File($this->dir . '/left.png')
                ->crop(400, 400)
                ->region()['x'],
        );
        // As far as the edges allow: 0.9 × 3200 − 900 would overrun, so it stops at 1400.
        self::assertSame(
            1400,
            new File($this->dir . '/right.png')
                ->crop(400, 400)
                ->region()['x'],
        );
        self::assertSame(
            700,
            new File($this->dir . '/bogus.png')
                ->crop(400, 400)
                ->region()['x'],
        );
    }

    public function testFormatAndQuality(): void
    {
        $file = $this->png('hero.png', 3200, 1800);

        self::assertSame('png', $file->transform()->outputFormat());
        self::assertNull($file->transform()->outputQuality());

        $jpeg = $file->resize(800)->format('JPEG');
        self::assertSame('jpg', $jpeg->outputFormat());
        self::assertSame('image/jpeg', $jpeg->mimeType());
        self::assertSame('hero-800w.jpg', $jpeg->filename());
        self::assertSame(82, $jpeg->outputQuality());
        self::assertSame(50, $jpeg->quality(50)->outputQuality());

        self::assertNotSame($file->resize(800)->key(), $jpeg->key());
        self::assertNotSame($jpeg->key(), $jpeg->quality(50)->key());
    }

    public function testConfiguredQualityOverridesTheDefault(): void
    {
        $this->png('hero.png', 320, 180);
        $file = new File(
            $this->dir . '/hero.png',
            new MediaPublisher($this->dir, quality: ['webp' => 70], engine: new FakeImageEngine()),
        );

        self::assertSame(70, $file->format('webp')->outputQuality());
        self::assertSame(60, $file->format('avif')->outputQuality());
    }

    public function testTheKeyFollowsTheSourceBytes(): void
    {
        $before = $this->png('hero.png', 3200, 1800)->resize(800)->key();
        $after = $this->png('hero.png', 3200, 1801)->resize(800)->key();

        self::assertNotSame($before, $after);
    }

    public function testRecipesAreImmutable(): void
    {
        $base = $this->png('hero.png', 3200, 1800)->resize(800);
        $base->crop(100, 100);
        $base->format('webp');

        self::assertSame([800, 450], self::dimensions($base));
        self::assertSame('png', $base->outputFormat());
    }

    public function testSidecarDataCarriesThrough(): void
    {
        $card = $this->png('team.png', 320, 180, [
            'alt' => 'The team',
            'credit' => 'Jane',
        ])->ratio(1, 1);

        self::assertSame('The team', $card->alt());
        self::assertSame('Jane', $card->get('credit'));
        self::assertSame('team.png', $card->file()->filename());
    }

    public function testSvgPassesThrough(): void
    {
        file_put_contents(
            $this->dir . '/logo.svg',
            '<svg xmlns="http://www.w3.org/2000/svg" width="100" height="50"/>',
        );
        $logo = new File($this->dir . '/logo.svg')->transform();

        self::assertTrue($logo->isPassthrough());
        // Vector art scales up, and a crop only fits the drawing in the box.
        self::assertSame([200, 100], self::dimensions($logo->resize(200)));
        self::assertSame([300, 150], self::dimensions($logo->crop(300, 300)));
        self::assertSame([100, 50], self::dimensions($logo->ratio(1, 1)));
        self::assertSame('svg', $logo->format('webp')->quality(50)->outputFormat());
        // The original file is what gets used, so it's what the recipe names.
        self::assertSame('logo.svg', $logo->resize(300)->filename());
        self::assertSame($logo->file()->hash(), $logo->resize(300)->key());
    }

    public function testOnlyReadableImagesTransform(): void
    {
        file_put_contents($this->dir . '/brochure.pdf', '%PDF-1.4');
        file_put_contents($this->dir . '/broken.jpg', 'JPEGDATA');

        $this->assertRejected(
            fn() => new File($this->dir . '/brochure.pdf')->resize(100),
            'brochure.pdf',
        );
        $this->assertRejected(
            fn() => new File($this->dir . '/broken.jpg')->resize(100),
            'dimensions',
        );
    }

    public function testInvalidArgumentsAreRejected(): void
    {
        $file = $this->png('hero.png', 320, 180);

        $this->assertRejected(static fn() => $file->resize(0), 'positive');
        $this->assertRejected(static fn() => $file->crop(100, -1), 'positive');
        $this->assertRejected(static fn() => $file->ratio(0, 1), 'positive');
        $this->assertRejected(static fn() => $file->quality(101), '1–100');
        $this->assertRejected(static fn() => $file->format('bmp'), 'bmp');
    }

    /**
     * @param array<string, mixed> $sidecar
     */
    private function png(string $name, int $width, int $height, array $sidecar = []): File
    {
        file_put_contents($this->dir . '/' . $name, ImageBytes::png($width, $height));

        if ($sidecar !== []) {
            file_put_contents(
                $this->dir . '/' . $name . '.json',
                json_encode($sidecar, JSON_THROW_ON_ERROR),
            );
        }

        return new File($this->dir . '/' . $name);
    }

    /**
     * @return array{int, int}
     */
    private static function dimensions(ImageTransform $transform): array
    {
        return [$transform->width(), $transform->height()];
    }

    private function assertRejected(callable $callback, string $message): void
    {
        try {
            $callback();
            self::fail('Expected an InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }
}
