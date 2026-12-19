<?php

declare(strict_types=1);

namespace Garner\Tests;

use Garner\Content\File;
use Garner\Content\MediaPublisher;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class ImagePublishingTest extends TestCase
{
    private string $dir;
    private FakeImageEngine $engine;

    /**
     * @var list<string>
     */
    private array $log = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/garner-publish-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/routes', 0o777, true);
        $this->engine = new FakeImageEngine();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    public function testUrlRendersTheDerivativeOnceIntoPublicMedia(): void
    {
        $hero = $this->png('hero.png', 1200, 600)->resize(800);
        $url = $hero->url();

        self::assertSame('/media/' . $hero->key() . '/hero-800w.png', $url);
        self::assertFileExists($this->dir . '/public' . $url);
        self::assertSame(['hero-800w.png'], $this->engine->rendered);

        // A later request (a fresh File) finds the file and renders nothing.
        self::assertSame($url, $this->file('hero.png')->resize(800)->url());
        self::assertCount(1, $this->engine->rendered);
        self::assertSame([], glob($this->dir . '/public/media/.*.tmp'));
    }

    public function testPassthroughPublishesTheOriginal(): void
    {
        file_put_contents(
            $this->dir . '/routes/logo.svg',
            '<svg xmlns="http://www.w3.org/2000/svg" width="100" height="50"/>',
        );
        $logo = $this->file('logo.svg');

        self::assertSame($logo->url(), $logo->resize(300)->url());
        self::assertSame($logo->url(), $logo->srcset([100, 200]));
        self::assertSame([], $logo->sources([100], ['webp']));
        self::assertSame([], $this->engine->rendered);
    }

    public function testAnUnwritableFormatFallsBackToWebpAndIsLoggedOnce(): void
    {
        $this->engine->formats = ['jpg', 'png', 'webp'];
        $hero = $this->png('hero.png', 1200, 600)->format('avif');

        self::assertSame('webp', $hero->outputFormat());
        self::assertSame('image/webp', $hero->resize(400)->mimeType());
        self::assertStringEndsWith('/hero-400w.webp', $hero->resize(400)->url());
        self::assertStringEndsWith('/hero-800w.webp', $hero->resize(800)->url());
        self::assertSame(
            ['Garner: this PHP cannot write AVIF images; using WEBP instead'],
            $this->log,
        );
    }

    public function testWithoutWebpTheSourceFormatIsTheFallback(): void
    {
        $this->engine->formats = ['png'];

        self::assertSame('png', $this->png('hero.png', 1200, 600)->format('avif')->outputFormat());
    }

    public function testAFailedRenderServesTheOriginalAndLogsWhy(): void
    {
        $this->engine->failure = new RuntimeException('out of memory');
        $hero = $this->png('hero.png', 1200, 600);

        self::assertSame($hero->url(), $hero->resize(800)->url());
        self::assertCount(1, $this->log);
        self::assertStringContainsString('hero-800w.png', $this->log[0]);
        self::assertStringEndsWith('out of memory', $this->log[0]);
        self::assertSame([], glob($this->dir . '/public/media/.*.tmp'));
    }

    public function testAFailureIsLoggedOncePerReason(): void
    {
        $this->engine->failure = new RuntimeException(
            'Resizing images needs the GD extension for PHP',
        );
        $hero = $this->png('hero.png', 1200, 600);

        $hero->srcset([400, 800]);
        $hero->resize(600)->url();

        self::assertCount(1, $this->log);
    }

    public function testRenderingStopsWhenTheRequestsBudgetIsSpent(): void
    {
        $this->png('hero.png', 1200, 600);

        // A zero budget lets one render through per request.
        self::assertStringContainsString(
            ' 400w',
            $this->file('hero.png', budget: 0.0)->srcset([400, 800]),
        );
        self::assertSame(['hero-400w.png'], $this->engine->rendered);
        self::assertStringContainsString('serving originals until a later request', $this->log[0]);

        $srcset = $this->file('hero.png', budget: 0.0)->srcset([400, 800]);
        self::assertStringContainsString(' 400w', $srcset);
        self::assertStringContainsString(' 800w', $srcset);
        self::assertSame(['hero-400w.png', 'hero-800w.png'], $this->engine->rendered);
    }

    public function testFailedRendersAreLeftOutOfSrcsetsAndSources(): void
    {
        $this->engine->failure = new RuntimeException('out of memory');
        $hero = $this->png('hero.png', 1200, 600);

        // The original alone, not the original claiming to be 400 and 800 wide.
        self::assertSame($hero->url(), $hero->srcset([400, 800]));
        self::assertSame([], $hero->sources([400, 800], ['webp']));
    }

    public function testASourceChangedMidRenderIsNotPublishedUnderTheOldKey(): void
    {
        $hero = $this->png('hero.png', 1200, 600)->resize(800);
        $key = $hero->key();
        $this->engine->beforeRender = function (): void {
            file_put_contents($this->dir . '/routes/hero.png', ImageBytes::png(1200, 601));
        };

        self::assertStringStartsNotWith('/media/' . $key . '/', $hero->url());
        self::assertDirectoryDoesNotExist($this->dir . '/public/media/' . $key);
        self::assertStringContainsString('changed while it was being resized', $this->log[0]);
    }

    public function testAnSvgWithoutDimensionsStillGivesASrcset(): void
    {
        file_put_contents(
            $this->dir . '/routes/fluid.svg',
            '<svg xmlns="http://www.w3.org/2000/svg" width="100%" height="100%"/>',
        );
        $fluid = $this->file('fluid.svg');

        self::assertSame($fluid->url(), $fluid->srcset([400, 800]));
        self::assertSame([], $fluid->sources([400], ['webp']));
    }

    public function testImagesThatCannotBeResizedGiveTheOriginal(): void
    {
        file_put_contents($this->dir . '/routes/broken.jpg', 'not a jpeg');
        file_put_contents($this->dir . '/routes/favicon.ico', "\x00\x00\x01\x00");

        foreach (['broken.jpg', 'favicon.ico'] as $name) {
            $file = $this->file($name);

            self::assertSame($file->url(), $file->srcset([400, 800]));
            self::assertSame([], $file->sources([400], ['webp']));
        }
    }

    public function testSrcsetRefusesFilesThatAreNotImages(): void
    {
        file_put_contents($this->dir . '/routes/menu.pdf', '%PDF-1.4');

        $this->expectException(InvalidArgumentException::class);

        try {
            $this->file('menu.pdf')->srcset([400]);
        } finally {
            self::assertDirectoryDoesNotExist($this->dir . '/public/media');
        }
    }

    public function testAPublisherFromAnOlderCacheEntryHasEveryNewProperty(): void
    {
        // unserialize() fills in declared defaults, not constructor arguments.
        $publisher = new ReflectionClass(MediaPublisher::class)->newInstanceWithoutConstructor();
        $original = ['publicPath', 'urlPrefix', 'quality'];

        foreach (new ReflectionClass(MediaPublisher::class)->getProperties() as $property) {
            if (in_array($property->getName(), $original, true)) {
                continue;
            }

            self::assertTrue($property->isInitialized($publisher), $property->getName());
        }
    }

    public function testAPublisherWithTheDefaultLogCanBeSerialized(): void
    {
        $file = new File(
            $this->dir . '/routes/hero.png',
            new MediaPublisher($this->dir . '/public'),
        );

        self::assertInstanceOf(File::class, unserialize(serialize($file)));
    }

    public function testAFailedRenderThrowsInDebugMode(): void
    {
        $this->engine->failure = new RuntimeException('out of memory');

        $this->expectExceptionMessage('out of memory');
        $this->png('hero.png', 1200, 600, debug: true)->resize(800)->url();
    }

    public function testSrcsetDropsWidthsLargerThanTheSource(): void
    {
        $hero = $this->png('hero.png', 1200, 600);
        $srcset = $hero->srcset([800, 400, 1600, 2400]);

        self::assertSame(
            ['400w', '800w', '1200w'],
            array_map(
                static fn(string $entry): string => explode(' ', $entry)[1],
                explode(', ', $srcset),
            ),
        );
        self::assertStringContainsString($hero->resize(400)->url() . ' 400w', $srcset);
    }

    public function testSrcsetOfACropKeepsItsShape(): void
    {
        $srcset = $this->png('hero.png', 1200, 600)->ratio(1, 1)->srcset([300, 1000]);

        self::assertStringContainsString('/hero-300x300c.png 300w', $srcset);
        self::assertStringContainsString('/hero-600x600c.png 600w', $srcset);
    }

    public function testAnOversizedSrcsetWidthKeepsAFractionalCropAtFullScale(): void
    {
        // A 9:16 crop of 1536x1023 is 575.4 pixels wide.
        $crop = $this->png('hero.png', 1536, 1023)->ratio(9, 16);

        self::assertSame($crop->resize(1600)->url() . ' 575w', $crop->srcset([575, 1600]));
    }

    public function testSrcsetRejectsWidthsThatAreNotPositiveIntegers(): void
    {
        $hero = $this->png('hero.png', 1200, 600);

        foreach ([[0], ['400'], [400.5]] as $widths) {
            try {
                $hero->srcset($widths);
                self::fail('Expected an InvalidArgumentException');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('positive integers', $e->getMessage());
            }
        }
    }

    public function testSourcesListOnlyWritableFormatsBesidesTheImagesOwn(): void
    {
        $this->engine->formats = ['jpg', 'png', 'webp'];
        $sources = $this->png('hero.png', 1200, 600)->sources([400, 800], [
            'avif',
            'webp',
            'png',
            'webp',
        ]);

        self::assertCount(1, $sources);
        self::assertSame('image/webp', $sources[0]['type']);
        self::assertSame('webp', $sources[0]['format']);
        self::assertStringContainsString('/hero-400w.webp 400w', $sources[0]['srcset']);
        self::assertStringContainsString('/hero-800w.webp 800w', $sources[0]['srcset']);

        $this->expectException(InvalidArgumentException::class);
        $this->png('hero.png', 1200, 600)->sources([400], ['bmp']);
    }

    private function png(string $name, int $width, int $height, bool $debug = false): File
    {
        file_put_contents($this->dir . '/routes/' . $name, ImageBytes::png($width, $height));

        return $this->file($name, $debug);
    }

    private function file(string $name, bool $debug = false, ?float $budget = null): File
    {
        return new File($this->dir . '/routes/' . $name, new MediaPublisher(
            publicPath: $this->dir . '/public',
            engine: $this->engine,
            debug: $debug,
            renderBudget: $budget,
            log: function (string $message): void {
                $this->log[] = $message;
            },
        ));
    }
}
