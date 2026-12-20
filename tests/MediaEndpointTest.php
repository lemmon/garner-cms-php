<?php

declare(strict_types=1);

namespace Garner\Tests;

use Garner\Content\File;
use Garner\Content\ImageTransform;
use Garner\Content\MediaCleaner;
use Garner\Content\MediaPublisher;
use Garner\Content\MediaRecords;
use Garner\Core\Request;
use Garner\Render\MediaEndpoint;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

final class MediaEndpointTest extends TestCase
{
    private string $dir;
    private FakeImageEngine $engine;
    private MediaRecords $records;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/garner-endpoint-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/routes/about', 0o777, true);
        $this->engine = new FakeImageEngine();
        $this->records = new MediaRecords(
            $this->dir . '/storage/media.sqlite',
            $this->dir . '/routes',
        );
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    public function testMakingACopyRecordsHowToMakeItAgain(): void
    {
        $hero = $this->png('hero.png', 1200, 600);
        $original = $hero->url();
        $resized = $hero->resize(800)->format('webp');
        $resized->url();

        $record = $this->records->find($hero->hash(), 'hero.png')[0] ?? null;
        self::assertNotNull($record);
        self::assertSame('about/hero.png', $record['source']);
        self::assertSame($hero->hash(), $record['source_hash']);
        self::assertNull($record['recipe']);
        self::assertStringEndsWith('/hero.png', $original);

        self::assertSame(
            [
                'version' => ImageTransform::PIPELINE_VERSION,
                'region' => [0, 0, 1200, 600],
                'size' => [800, 400],
                'format' => 'webp',
                'quality' => 80,
            ],
            $this->records->find($resized->key(), 'hero-800w.webp')[0]['recipe'] ?? null,
        );
    }

    public function testAMissingDerivativeIsMadeAgainFromItsRecord(): void
    {
        $url = $this->png('hero.png', 1200, 600)->resize(800)->url();
        new Filesystem()->remove($this->dir . '/public/media');

        $response = $this->respond($url);

        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('image/png', $response->headers->get('Content-Type'));
        self::assertSame(
            'immutable, max-age=31536000, public',
            $response->headers->get('Cache-Control'),
        );
        self::assertFileExists($this->dir . '/public' . $url);
        self::assertSame(['hero-800w.png', 'hero-800w.png'], $this->engine->rendered);
    }

    public function testAMissingOriginalIsPublishedAgain(): void
    {
        $url = $this->png('hero.png', 1200, 600)->url();
        new Filesystem()->remove($this->dir . '/public/media');

        self::assertSame(200, $this->respond($url)?->getStatusCode());
        self::assertFileEquals(
            $this->dir . '/routes/about/hero.png',
            $this->dir . '/public' . $url,
        );
    }

    public function testACropWithAFractionalRegionGetsItsOwnKeyBack(): void
    {
        $photo = $this->png('photo.png', 1536, 1023);
        $publisher = $this->publisher();

        foreach ([
            $photo->ratio(9, 16)->resize(575),
            $photo->crop(400, 400)->format('webp')->quality(70),
            $photo->ratio(16, 9)->resize(333),
            $photo->resize(1000, 500),
        ] as $transform) {
            $rebuilt = ImageTransform::fromRecipe($photo, $publisher, $transform->recipe());

            self::assertNotNull($rebuilt);
            self::assertSame($transform->key(), $rebuilt->key());
            self::assertSame($transform->filename(), $rebuilt->filename());
        }
    }

    public function testAChangedSourceRedirectsToItsCurrentOriginalOnceThatIsPublished(): void
    {
        $url = $this->png('hero.png', 1200, 600)->resize(800)->url();
        new Filesystem()->remove($this->dir . '/public/media');
        file_put_contents($this->dir . '/routes/about/hero.png', ImageBytes::png(1000, 600));

        // No render published the new bytes, so the endpoint doesn't either.
        self::assertNull($this->respond($url));
        self::assertDirectoryDoesNotExist($this->dir . '/public/media');

        $current = new File($this->dir . '/routes/about/hero.png', $this->publisher())->url();
        $response = $this->respond($url);

        self::assertSame(302, $response?->getStatusCode());
        self::assertSame('no-cache, private', $response->headers->get('Cache-Control'));
        self::assertSame($current, $response->headers->get('Location'));
        self::assertFileDoesNotExist($this->dir . '/public' . $url);
    }

    public function testARecordFollowsAFileToItsNewPage(): void
    {
        $url = $this->png('hero.png', 1200, 600)->resize(800)->url();
        rename($this->dir . '/routes/about', $this->dir . '/routes/team');
        $moved = new File($this->dir . '/routes/team/hero.png', $this->publisher());

        self::assertSame($url, $moved->resize(800)->url());

        $cleaner = new MediaCleaner($this->dir . '/public/media', $this->records);
        // The old path's record is only marked stale; the copy stays live.
        self::assertSame(0, $cleaner->clean()['records']);
        self::assertFileExists($this->dir . '/public' . $url);

        new Filesystem()->remove($this->dir . '/public/media');
        self::assertSame(200, $this->respond($url)?->getStatusCode());
    }

    public function testAnOriginalIsRecordedWithTheBytesItWasCopiedFrom(): void
    {
        $hero = $this->png('hero.png', 1200, 600);
        $hero->hash();
        file_put_contents($this->dir . '/routes/about/hero.png', ImageBytes::png(1000, 600));

        $url = $hero->url();
        [, , $key] = explode('/', $url);

        self::assertSame($key, $this->records->find($key, 'hero.png')[0]['source_hash'] ?? null);
        self::assertSame(
            0,
            new MediaCleaner($this->dir . '/public/media', $this->records)->clean()['records'],
        );
    }

    public function testAssetsUnderDotRoutesAndASlashEndedRoutesPathAreRestored(): void
    {
        mkdir($this->dir . '/routes/.well-known');
        file_put_contents($this->dir . '/routes/.well-known/badge.png', ImageBytes::png(10, 10));
        $this->records = new MediaRecords(
            $this->dir . '/storage/media.sqlite',
            $this->dir . '/routes/',
        );
        $url = new File($this->dir . '/routes//.well-known/badge.png', $this->publisher())->url();
        [, , $key] = explode('/', $url);

        self::assertSame(
            '.well-known/badge.png',
            $this->records->find($key, 'badge.png')[0]['source'] ?? null,
        );

        new Filesystem()->remove($this->dir . '/public/media');
        self::assertSame(200, $this->respond($url)?->getStatusCode());
    }

    public function testADerivativeThatCanNoLongerBeMadeFallsBackToItsOriginal(): void
    {
        $hero = $this->png('hero.png', 1200, 600);
        $url = $hero->format('avif')->url();
        new Filesystem()->remove($this->dir . '/public/media');
        $this->engine->formats = ['png', 'webp'];

        $response = $this->respond($url);

        // Built without $hero->url(), which would publish and record it itself.
        $original = '/media/' . $hero->hash() . '/hero.png';
        self::assertSame(302, $response?->getStatusCode());
        self::assertSame($original, $response->headers->get('Location'));
        self::assertNotSame(
            'immutable, max-age=31536000, public',
            $response->headers->get('Cache-Control'),
        );
        self::assertFileExists($this->dir . '/public' . $original);
        self::assertFileDoesNotExist($this->dir . '/public' . $url);
        self::assertNotSame([], $this->records->find($hero->hash(), 'hero.png'));
    }

    public function testASourceDeletedWhileItIsResizedIsNotFound(): void
    {
        $url = $this->png('hero.png', 1200, 600, defer: true)->resize(800)->url();
        $this->engine->beforeRender = function (): void {
            unlink($this->dir . '/routes/about/hero.png');
        };

        self::assertNull($this->respond($url));
    }

    public function testEveryRecordedSourceIsTriedBeforeFallingBack(): void
    {
        $hero = $this->png('hero.png', 1200, 600, defer: true);
        mkdir($this->dir . '/routes/team');
        copy($this->dir . '/routes/about/hero.png', $this->dir . '/routes/team/hero.png');
        $team = new File($this->dir . '/routes/team/hero.png', $this->publisher(defer: true));
        $url = $hero->resize(800)->url();
        $team->resize(800)->url();
        $hero->url();
        $replaced = false;
        $this->engine->beforeRender = function () use (&$replaced): void {
            if (!$replaced) {
                $replaced = true;
                file_put_contents(
                    $this->dir . '/routes/about/hero.png',
                    ImageBytes::png(1000, 600),
                );
            }
        };

        self::assertSame(200, $this->respond($url)?->getStatusCode());
        self::assertFileExists($this->dir . '/public' . $url);
    }

    public function testADeferredDerivativeIsRecordedNotMade(): void
    {
        $hero = $this->png('hero.png', 1200, 600, defer: true);
        $resized = $hero->resize(800);

        $url = $resized->url();
        $srcset = $hero->srcset([400, 800]);

        self::assertSame([], $this->engine->rendered);
        self::assertFileDoesNotExist($this->dir . '/public' . $url);
        self::assertStringContainsString($url . ' 800w', $srcset);
        self::assertNotSame([], $this->records->find($resized->key(), 'hero-800w.png'));

        $response = $this->respond($url);

        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame(200, $response->getStatusCode());
        self::assertFileExists($this->dir . '/public' . $url);
        self::assertSame(['hero-800w.png'], $this->engine->rendered);
    }

    public function testADeferredDerivativeThatFailsRedirectsToItsOriginal(): void
    {
        $hero = $this->png('hero.png', 1200, 600, defer: true);
        $url = $hero->resize(800)->url();
        $this->engine->failure = new RuntimeException('undecodable');

        $response = $this->respond($url);

        self::assertSame(302, $response?->getStatusCode());
        $original = (string) $response->headers->get('Location');
        self::assertStringEndsWith('/' . $hero->hash() . '/hero.png', $original);
        self::assertFileEquals(
            $this->dir . '/routes/about/hero.png',
            $this->dir . '/public' . $original,
        );
        self::assertSame([], glob($this->dir . '/public/media/*/hero-800w.png'));
    }

    public function testADeferredDerivativeThatFailsThrowsInDebugMode(): void
    {
        $url = $this->png('hero.png', 1200, 600, defer: true)->resize(800)->url();
        $this->engine->failure = new RuntimeException('undecodable');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('undecodable');

        $this->respond($url, debug: true);
    }

    public function testADeferredDerivativeOfAChangedSourceIsNotFound(): void
    {
        $url = $this->png('hero.png', 1200, 600, defer: true)->resize(800)->url();
        file_put_contents($this->dir . '/routes/about/hero.png', ImageBytes::png(1000, 600));

        self::assertNull($this->respond($url));
        self::assertSame([], $this->engine->rendered);
        self::assertDirectoryDoesNotExist($this->dir . '/public/media');
    }

    public function testADerivativeThatCannotBeRecordedIsMadeWhileRendering(): void
    {
        mkdir($this->dir . '/elsewhere');
        file_put_contents($this->dir . '/elsewhere/hero.png', ImageBytes::png(1200, 600));
        $hero = new File($this->dir . '/elsewhere/hero.png', $this->publisher(defer: true));

        $url = $hero->resize(800)->url();

        self::assertFileExists($this->dir . '/public' . $url);
        self::assertSame(['hero-800w.png'], $this->engine->rendered);
    }

    public function testASourceReplacedDuringARebuildIsNotPublished(): void
    {
        $url = $this->png('hero.png', 1200, 600)->resize(800)->url();
        new Filesystem()->remove($this->dir . '/public/media');
        $this->engine->beforeRender = function (): void {
            file_put_contents($this->dir . '/routes/about/hero.png', ImageBytes::png(1000, 600));
        };

        self::assertNull($this->respond($url));
        self::assertDirectoryDoesNotExist(
            $this->dir . '/public/media/'
                . hash_file('xxh128', $this->dir . '/routes/about/hero.png'),
        );
    }

    public function testAnOriginalReplacedBeforeItIsRepublishedIsNotPublished(): void
    {
        $hero = $this->png('hero.png', 1200, 600);
        $url = $hero->url();
        new Filesystem()->remove($this->dir . '/public/media');

        // The endpoint's File hashes the source first; the bytes change before
        // the copy, as if replaced in between.
        $publisher = $this->publisher();
        $stale = new File($this->dir . '/routes/about/hero.png', $publisher);
        $stale->hash();
        file_put_contents($this->dir . '/routes/about/hero.png', ImageBytes::png(1000, 600));

        $publisher->republish($stale, $hero->hash());

        self::assertDirectoryDoesNotExist($this->dir . '/public/media/' . $hero->hash());
        self::assertSame([], glob($this->dir . '/public/media/.*.tmp'));
        self::assertStringEndsWith('/hero.png', $url);
    }

    public function testRecordsThatCannotBeWrittenAreGivenUpOnOncePerRequest(): void
    {
        file_put_contents($this->dir . '/storage', 'not a directory');
        $this->records = new MediaRecords(
            $this->dir . '/storage/media.sqlite',
            $this->dir . '/routes',
        );
        $log = [];
        $publisher = new MediaPublisher(
            publicPath: $this->dir . '/public',
            engine: $this->engine,
            log: static function (string $message) use (&$log): void {
                $log[] = $message;
            },
            records: $this->records,
            defer: true,
        );
        file_put_contents($this->dir . '/routes/about/hero.png', ImageBytes::png(1200, 600));
        $hero = new File($this->dir . '/routes/about/hero.png', $publisher);

        $hero->url();
        $hero->resize(800)->url();
        $hero->resize(400)->url();

        self::assertCount(1, $log);
        self::assertStringContainsString('no more copies are recorded on this request', $log[0]);
        // Without records the endpoint couldn't make them, so they are made now.
        self::assertCount(2, $this->engine->rendered);
    }

    public function testACachedPublisherRecordsAgainOnTheNextRequest(): void
    {
        $publisher = $this->publisher(log: false);
        new ReflectionProperty(MediaPublisher::class, 'recordsFailed')->setValue($publisher, true);
        file_put_contents($this->dir . '/routes/about/hero.png', ImageBytes::png(1200, 600));
        $hero = unserialize(serialize(new File($this->dir . '/routes/about/hero.png', $publisher)));
        self::assertInstanceOf(File::class, $hero);

        $hero->url();

        self::assertCount(1, $this->records->find($hero->hash(), 'hero.png'));
    }

    public function testRecordsAreMadeOwnerOnlyBeforeTheyAreRead(): void
    {
        $hero = $this->png('hero.png', 1200, 600);
        $hero->url();
        chmod($this->dir . '/storage/media.sqlite', 0o644);
        $records = new MediaRecords($this->dir . '/storage/media.sqlite', $this->dir . '/routes');

        self::assertCount(1, $records->find($hero->hash(), 'hero.png'));
        clearstatcache();
        self::assertSame(0o600, fileperms($this->dir . '/storage/media.sqlite') & 0o777);
    }

    public function testRequestsWithoutAUsableRecordGoOnToRouting(): void
    {
        $hero = $this->png('hero.png', 1200, 600);
        $url = $hero->resize(800)->url();
        $other = '/media/' . str_repeat('ab', 16) . '/hero-800w.png';

        self::assertNull($this->respond($other));
        self::assertNull($this->respond(dirname($url) . '/hero-900w.png'));
        self::assertNull($this->respond($url, 'POST'));
        self::assertNull($this->respond('/media/../routes/about/hero.png'));

        unlink($this->dir . '/routes/about/hero.png');
        new Filesystem()->remove($this->dir . '/public/media');
        self::assertNull($this->respond($url));
    }

    public function testCleaningRemovesStaleCopiesAndUnrecordedOnesOnlyWhenAsked(): void
    {
        $hero = $this->png('hero.png', 1200, 600);
        $kept = $hero->resize(800)->url();
        $team = $this->png('team.png', 800, 800);
        $replaced = $team->resize(400)->url();
        file_put_contents($this->dir . '/routes/about/team.png', ImageBytes::png(600, 600));

        $unrecorded = $this->dir . '/public/media/' . str_repeat('cd', 16) . '/old.jpg';
        mkdir(dirname($unrecorded));
        file_put_contents($unrecorded, 'old');
        touch($unrecorded, time() - 7200);
        // Unrecorded but new: a render may be about to record it.
        $new = $this->dir . '/public/media/' . str_repeat('ef', 16) . '/new.jpg';
        mkdir(dirname($new));
        file_put_contents($new, 'new');
        $leftover = $this->dir . '/public/media/.0123456789abcdef.tmp';
        file_put_contents($leftover, 'partial');
        touch($leftover, time() - 7200);
        $fresh = $this->dir . '/public/media/.fedcba9876543210.tmp';
        file_put_contents($fresh, 'partial');

        $cleaner = new MediaCleaner($this->dir . '/public/media', $this->records);
        $dryRun = $cleaner->clean(dryRun: true);

        self::assertSame(0, $dryRun['records']);
        self::assertCount(2, $dryRun['files']);
        self::assertFileExists($replaced = $this->dir . '/public' . $replaced);

        $result = $cleaner->clean();

        self::assertSame($dryRun, $result);
        self::assertFileExists($this->dir . '/public' . $kept);
        self::assertFileExists($fresh);
        self::assertFileExists($new);
        self::assertFileDoesNotExist($replaced);
        self::assertFileDoesNotExist($leftover);
        // The replaced file's record stays, marked stale, for other servers.
        self::assertCount(2, iterator_to_array($this->records->all(), false));

        // A copy with no record can't be made again, so it goes only when asked.
        self::assertFileExists($unrecorded);
        self::assertSame(
            [str_repeat('cd', 16) . '/old.jpg'],
            $cleaner->clean(unrecorded: true)['files'],
        );
        self::assertDirectoryDoesNotExist(dirname($unrecorded));
        self::assertFileExists($new);
    }

    public function testCleaningDropsRecipesOfAnotherPipelineVersion(): void
    {
        $url = $this->png('hero.png', 1200, 600)->resize(800)->url();
        [, , $key, $filename] = explode('/', $url);
        $record = $this->records->find($key, $filename)[0] ?? null;
        self::assertNotNull($record);
        $this->records->record(
            $key,
            $filename,
            new File($this->dir . '/routes/about/hero.png'),
            [...($record['recipe'] ?? []), 'version' => ImageTransform::PIPELINE_VERSION - 1],
            $record['source_hash'],
        );

        $result = new MediaCleaner($this->dir . '/public/media', $this->records)->clean();

        self::assertSame([$key . '/' . $filename], $result['files']);
        self::assertNotNull($this->records->find($key, $filename)[0]['stale_since'] ?? null);
    }

    public function testCleaningAllRemovesEveryCopyAndRecord(): void
    {
        $hero = $this->png('hero.png', 1200, 600);
        $hero->url();
        $hero->resize(800)->url();

        $result = new MediaCleaner($this->dir . '/public/media', $this->records)->clean(all: true);

        self::assertCount(2, $result['files']);
        self::assertSame(2, $result['records']);
        self::assertSame([], iterator_to_array($this->records->all(), false));
        self::assertSame(['.', '..'], scandir($this->dir . '/public/media'));
    }

    public function testAPublisherWithRecordsCanBeCachedAfterWriting(): void
    {
        file_put_contents($this->dir . '/routes/about/hero.png', ImageBytes::png(1200, 600));
        $hero = new File($this->dir . '/routes/about/hero.png', $this->publisher(log: false));
        $hero->url();

        $restored = unserialize(serialize($hero));
        self::assertInstanceOf(File::class, $restored);

        // The restored records reconnect on their next write.
        $restored->resize(600)->url();
        self::assertNotSame([], $this->records->find($hero->resize(600)->key(), 'hero-600w.png'));
    }

    public function testACopyThatCannotBeRemovedIsReportedAndKeepsItsRecord(): void
    {
        $url = $this->png('hero.png', 1200, 600)->resize(800)->url();
        [, , $key, $filename] = explode('/', $url);
        file_put_contents($this->dir . '/routes/about/hero.png', ImageBytes::png(1000, 600));
        $directory = dirname($this->dir . '/public' . $url);
        chmod($directory, 0o555);
        clearstatcache();

        if (is_writable($directory)) {
            chmod($directory, 0o755);
            self::markTestSkipped('Permissions are not enforced for this user (e.g. root).');
        }

        try {
            $result = new MediaCleaner($this->dir . '/public/media', $this->records)->clean();
        } finally {
            chmod($directory, 0o755);
        }

        self::assertSame([], $result['files']);
        self::assertSame([$key . '/' . $filename], $result['failed']);
        self::assertFileExists($this->dir . '/public' . $url);

        // Kept, the record lets a retry remove the copy once it can.
        self::assertCount(1, $this->records->find($key, $filename));
        self::assertSame(
            [$key . '/' . $filename],
            new MediaCleaner($this->dir . '/public/media', $this->records)->clean()['files'],
        );
    }

    public function testAChangedSourceRedirectsToAnOriginalPublishedOnAnotherServer(): void
    {
        $url = $this->png('hero.png', 1200, 600)->resize(800)->url();
        file_put_contents($this->dir . '/routes/about/hero.png', ImageBytes::png(1000, 600));
        $current = new File($this->dir . '/routes/about/hero.png', $this->publisher())->url();

        // This server's public/media is empty; the records are shared.
        new Filesystem()->remove($this->dir . '/public/media');

        self::assertSame($current, $this->respond($url)?->headers->get('Location'));
    }

    public function testEveryChangedSourceIsTriedForARedirect(): void
    {
        mkdir($this->dir . '/routes/team');
        $url = $this->png('hero.png', 1200, 600)->resize(800)->url();
        copy($this->dir . '/routes/about/hero.png', $this->dir . '/routes/team/hero.png');
        new File($this->dir . '/routes/team/hero.png', $this->publisher())->resize(800)->url();

        file_put_contents($this->dir . '/routes/about/hero.png', ImageBytes::png(1000, 600));
        file_put_contents($this->dir . '/routes/team/hero.png', ImageBytes::png(900, 600));
        $current = new File($this->dir . '/routes/team/hero.png', $this->publisher())->url();
        new Filesystem()->remove(dirname($this->dir . '/public' . $url));

        self::assertSame($current, $this->respond($url)?->headers->get('Location'));
    }

    public function testARebuiltPageAssetKeepsItsBrowserType(): void
    {
        file_put_contents($this->dir . '/routes/about/print.css', 'body { color: red }');
        $url = new File($this->dir . '/routes/about/print.css', $this->publisher())->url();
        new Filesystem()->remove($this->dir . '/public/media');

        self::assertSame('text/css', $this->respond($url)?->headers->get('Content-Type'));
    }

    public function testRecordsAreReadPastOneBatch(): void
    {
        $file = $this->png('hero.png', 10, 10);

        for ($i = 0; $i < 501; $i++) {
            $this->records->record(sprintf('%032x', $i), 'hero.png', $file, null, $file->hash());
        }

        self::assertCount(501, iterator_to_array($this->records->all(), false));
    }

    public function testAStaleRecordOutlivesItsCopyForOtherServersAndRedirects(): void
    {
        $url = $this->png('hero.png', 1200, 600)->resize(800)->url();
        $copy = $this->dir . '/public' . $url;
        $bytes = (string) file_get_contents($copy);
        file_put_contents($this->dir . '/routes/about/hero.png', ImageBytes::png(1000, 600));
        $current = new File($this->dir . '/routes/about/hero.png', $this->publisher())->url();
        $cleaner = new MediaCleaner($this->dir . '/public/media', $this->records);

        $cleaner->clean();
        self::assertFileDoesNotExist($copy);

        // Old cached HTML still gets the current original.
        self::assertSame($current, $this->respond($url)?->headers->get('Location'));

        // Another server's copy of the same URL is still found stale.
        mkdir(dirname($copy), 0o777, true);
        file_put_contents($copy, $bytes);
        self::assertSame([substr($url, strlen('/media/'))], $cleaner->clean()['files']);
    }

    public function testAStaleRecordIsRemovedAfterItsRetention(): void
    {
        $url = $this->png('hero.png', 1200, 600)->resize(800)->url();
        [, , $key, $filename] = explode('/', $url);
        file_put_contents($this->dir . '/routes/about/hero.png', ImageBytes::png(1000, 600));
        $cleaner = new MediaCleaner($this->dir . '/public/media', $this->records);

        self::assertSame(0, $cleaner->clean()['records']);
        $this->records->markStale($key, $filename, 'about/hero.png', time() - (31 * 86_400));
        self::assertSame(1, $cleaner->clean()['records']);
        self::assertSame([], $this->records->find($key, $filename));
    }

    public function testAnUnreadableSourceIsKeptAndDoesNotStopCleaning(): void
    {
        $readable = $this->png('hero.png', 1200, 600)->resize(800)->url();
        $team = $this->png('team.png', 800, 800);
        $stale = $team->resize(400)->url();
        file_put_contents($this->dir . '/routes/about/team.png', ImageBytes::png(600, 600));
        chmod($this->dir . '/routes/about/hero.png', 0o000);

        if (is_readable($this->dir . '/routes/about/hero.png')) {
            chmod($this->dir . '/routes/about/hero.png', 0o644);
            self::markTestSkipped('Permissions are not enforced for this user (e.g. root).');
        }

        try {
            $result = new MediaCleaner($this->dir . '/public/media', $this->records)->clean();
        } finally {
            chmod($this->dir . '/routes/about/hero.png', 0o644);
        }

        self::assertSame([substr($stale, strlen('/media/'))], $result['files']);
        self::assertFileExists($this->dir . '/public' . $readable);
    }

    private function respond(string $path, string $method = 'GET', bool $debug = false): ?Response
    {
        return new MediaEndpoint(
            $this->publisher(debug: $debug),
            $this->records,
        )->respond($path, Request::create($path, $method));
    }

    private function png(string $name, int $width, int $height, bool $defer = false): File
    {
        file_put_contents($this->dir . '/routes/about/' . $name, ImageBytes::png($width, $height));

        return new File($this->dir . '/routes/about/' . $name, $this->publisher(defer: $defer));
    }

    /**
     * @param bool $log Without a logging closure the publisher can be serialized.
     */
    private function publisher(
        bool $log = true,
        bool $defer = false,
        bool $debug = false,
    ): MediaPublisher {
        return new MediaPublisher(
            publicPath: $this->dir . '/public',
            engine: $this->engine,
            debug: $debug,
            log: $log ? static function (): void {} : null,
            records: $this->records,
            defer: $defer,
        );
    }
}
