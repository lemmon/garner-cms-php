<?php

declare(strict_types=1);

namespace Garner\Tests;

use Garner\Core\Request;
use Garner\Render\StaticAssets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

final class StaticAssetsTest extends TestCase
{
    private const string CSS = 'body { color: red }';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/garner-assets-test-' . bin2hex(random_bytes(6));
        $this->write('public/assets/main.css', self::CSS);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testPutsAShortContentHashInTheFilename(): void
    {
        $url = '/assets/main.' . $this->hash(self::CSS) . '.css';

        self::assertSame($url, $this->assets()->url('assets/main.css'));
        self::assertSame($url, $this->assets()->url('/assets/main.css'));
    }

    public function testTheVersionFollowsContentNotModificationTime(): void
    {
        $file = $this->root . '/public/assets/main.css';
        $before = $this->assets()->url('assets/main.css');

        touch($file, time() + 60);
        self::assertSame($before, $this->assets()->url('assets/main.css'));

        file_put_contents($file, 'body { color: blue }');
        touch($file, time() + 120);
        self::assertNotSame($before, $this->assets()->url('assets/main.css'));
    }

    public function testOneInstanceNoticesAFileChangedSinceItsLastCall(): void
    {
        $assets = $this->assets();
        $before = $assets->url('assets/main.css');

        // A different size changes the memo key even within the same second.
        file_put_contents(
            $this->root . '/public/assets/main.css',
            'body { color: blue; margin: 0 }',
        );

        self::assertNotSame($before, $assets->url('assets/main.css'));
    }

    public function testKeepsDotsInTheNameAndTheExtensionsCase(): void
    {
        $this->write('public/assets/main.min.css', 'min');
        $this->write('public/Logo.PNG', 'png');

        self::assertSame(
            '/assets/main.min.' . $this->hash('min') . '.css',
            $this->assets()->url('assets/main.min.css'),
        );
        self::assertSame('/Logo.' . $this->hash('png') . '.PNG', $this->assets()->url('Logo.PNG'));
    }

    public function testEncodesWhatAPathSegmentCantHold(): void
    {
        $this->write('public/fonts/My Font.woff2', 'font');
        $this->write('public/icons/icon@2x.png', 'icon');
        $this->write('public/img/čaj.webp', 'tea');

        self::assertSame(
            '/fonts/My%20Font.' . $this->hash('font') . '.woff2',
            $this->assets()->url('fonts/My Font.woff2'),
        );
        self::assertSame(
            '/icons/icon@2x.' . $this->hash('icon') . '.png',
            $this->assets()->url('icons/icon@2x.png'),
        );
        self::assertSame(
            '/img/%C4%8Daj.' . $this->hash('tea') . '.webp',
            $this->assets()->url('img/čaj.webp'),
        );
    }

    public function testMatchesTheFileByExactCase(): void
    {
        $this->write('assets/main.css', 'body{}');

        self::assertSame('/Assets/main.css', $this->assets()->url('Assets/main.css'));
        self::assertSame('/assets/Main.css', $this->assets()->url('assets/Main.css'));
        self::assertNotSame('/assets/main.css', $this->assets()->url('assets/main.css'));
    }

    public function testKeepsAQueryStringAndFragment(): void
    {
        $url = '/assets/main.' . $this->hash(self::CSS) . '.css';

        self::assertSame(
            $url . '?media=print',
            $this->assets()->url('assets/main.css?media=print'),
        );
        self::assertSame($url . '#top', $this->assets()->url('assets/main.css#top'));
        self::assertSame($url . '?a=1#top', $this->assets()->url('assets/main.css?a=1#top'));
    }

    #[DataProvider('pathsLeftAsWritten')]
    public function testLeavesAPathItCannotVersionAsWritten(string $path, string $expected): void
    {
        $this->write('public/index.php', '<?php');
        $this->write('public/page.html', '<p>');
        $this->write('public/.well-known/security.txt', 'contact');
        $this->write('secret.txt', 'secret');

        self::assertSame($expected, $this->assets()->url($path));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pathsLeftAsWritten(): iterable
    {
        yield 'missing file' => ['assets/missing.css', '/assets/missing.css'];
        yield 'directory' => ['assets', '/assets'];
        yield 'php' => ['index.php', '/index.php'];
        yield 'unlisted type' => ['page.html', '/page.html'];
        yield 'hidden segment' => ['.well-known/security.txt', '/.well-known/security.txt'];
        yield 'leaves public' => ['../secret.txt', '/../secret.txt'];
        yield 'climbs back out' => ['assets/../../secret.txt', '/assets/../../secret.txt'];
        yield 'https' => ['https://cdn.example.com/main.css', 'https://cdn.example.com/main.css'];
        yield 'protocol-relative' => ['//cdn.example.com/main.css', '//cdn.example.com/main.css'];
        yield 'data' => ['data:image/svg+xml,%3Csvg/%3E', 'data:image/svg+xml,%3Csvg/%3E'];
    }

    public function testServesTheCurrentVersionAsImmutable(): void
    {
        $response = $this->respond($this->assets()->url('assets/main.css'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            $this->root . '/public/assets/main.css',
            $response->getFile()->getPathname(),
        );
        self::assertSame('text/css', $response->headers->get('Content-Type'));
        self::assertSame('"' . $this->hash(self::CSS) . '"', $response->getEtag());
        self::assertSame(
            ['immutable', 'max-age=31536000', 'public'],
            $this->cacheControl($response),
        );
        self::assertSame(self::CSS, $this->body($response));
    }

    public function testRedirectsAnyOtherVersionToThePlainUrlUncached(): void
    {
        $this->write('public/fonts/My Font.woff2', 'font');

        foreach ([
            '/assets/main.0123456789ab.css' => '/assets/main.css',
            '/fonts/My%20Font.0123456789ab.woff2' => '/fonts/My%20Font.woff2',
            '/assets/main.0123456789ab.css?media=print' => '/assets/main.css?media=print',
        ] as $url => $plain) {
            // As the router calls it: the path without the query string.
            $request = Request::create($url);
            $response = $this->assets()->respond($request->path(), $request);

            // Never the file itself: PHP serves bytes only under their current
            // hash, which only asset() hands out.
            self::assertNotNull($response);
            self::assertNotInstanceOf(BinaryFileResponse::class, $response);
            self::assertSame(302, $response->getStatusCode());
            self::assertSame($plain, $response->headers->get('Location'));
            self::assertSame(['no-cache', 'private'], $this->cacheControl($response));
        }
    }

    public function testRoundTripsAnEncodedName(): void
    {
        $this->write('public/fonts/My Font.woff2', 'font');
        $this->write('public/img/čaj.webp', 'tea');

        foreach (['fonts/My Font.woff2' => 'font', 'img/čaj.webp' => 'tea'] as $path => $bytes) {
            $response = $this->respond($this->assets()->url($path));

            self::assertSame(
                ['immutable', 'max-age=31536000', 'public'],
                $this->cacheControl($response),
            );
            self::assertSame($bytes, $this->body($response));
        }
    }

    public function testHonoursConditionalHeadAndRangeRequests(): void
    {
        $url = $this->assets()->url('assets/main.css');
        $etag = '"' . $this->hash(self::CSS) . '"';

        $notModified = $this->respond($url, server: ['HTTP_IF_NONE_MATCH' => $etag]);
        self::assertSame(304, $notModified->getStatusCode());
        self::assertSame('', $this->body($notModified));

        $head = $this->respond($url, 'HEAD');
        self::assertSame(200, $head->getStatusCode());
        self::assertSame((string) strlen(self::CSS), $head->headers->get('Content-Length'));
        self::assertSame('', $this->body($head));

        $range = $this->respond($url, server: ['HTTP_RANGE' => 'bytes=0-3']);
        self::assertSame(206, $range->getStatusCode());
        self::assertSame('body', $this->body($range));

        $pastEnd = $this->respond($url, server: ['HTTP_RANGE' => 'bytes=100-200']);
        self::assertSame(416, $pastEnd->getStatusCode());
        self::assertSame('0', $pastEnd->headers->get('Content-Length'));
        self::assertSame(['no-store', 'private'], $this->cacheControl($pastEnd));
        self::assertSame('', $this->body($pastEnd));
    }

    #[DataProvider('requestsLeftToRouting')]
    public function testLeavesOtherRequestsToRouting(string $path, string $method = 'GET'): void
    {
        $this->write('public/index.php', '<?php echo "source";');
        $this->write('public/.hidden/x.txt', 'hidden');
        $this->write('secret.txt', 'secret');

        self::assertNull($this->assets()->respond($path, Request::create($path, $method)));
    }

    /**
     * @return iterable<string, array{0: string, 1?: string}>
     */
    public static function requestsLeftToRouting(): iterable
    {
        yield 'no version' => ['/assets/main.css'];
        yield 'short version' => ['/assets/main.0123456789a.css'];
        yield 'uppercase version' => ['/assets/main.0123456789AB.css'];
        yield 'missing source' => ['/assets/other.0123456789ab.css'];
        yield 'post' => ['/assets/main.0123456789ab.css', 'POST'];
        yield 'php source' => ['/index.0123456789ab.php'];
        yield 'hidden segment' => ['/.hidden/x.0123456789ab.txt'];
        yield 'leaves public' => ['/../secret.0123456789ab.txt'];
        yield 'encoded climb' => ['/%2e%2e/secret.0123456789ab.txt'];
        yield 'encoded backslash' => ['/assets%5C..%5C..%5Csecret.0123456789ab.txt'];
        yield 'encoded nul' => ['/assets/main.css%00.0123456789ab.css'];
        yield 'trailing newline' => ['/assets/main.0123456789ab.css%0A'];
    }

    private function assets(): StaticAssets
    {
        return new StaticAssets($this->root . '/public');
    }

    /**
     * @param array<string, string> $server
     */
    private function respond(
        string $url,
        string $method = 'GET',
        array $server = [],
    ): BinaryFileResponse {
        $response = $this->assets()->respond($url, Request::create($url, $method, $server));
        self::assertInstanceOf(BinaryFileResponse::class, $response);

        return $response;
    }

    /**
     * Cache-Control directives, sorted: HttpFoundation may reorder them.
     *
     * @return list<string>
     */
    private function cacheControl(Response $response): array
    {
        $directives = array_map(
            trim(...),
            explode(',', (string) $response->headers->get('Cache-Control')),
        );
        sort($directives);

        return $directives;
    }

    private function body(BinaryFileResponse $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    private function hash(string $contents): string
    {
        return substr(hash('xxh128', $contents), 0, 12);
    }

    private function write(string $relativePath, string $contents): void
    {
        $path = $this->root . '/' . $relativePath;

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }

        file_put_contents($path, $contents);
    }
}
