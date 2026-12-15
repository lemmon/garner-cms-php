<?php

declare(strict_types=1);

namespace Garner\Tests;

use Garner\Core\Application;
use Garner\Core\Request;
use Garner\Support\Url;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class SiteUrlTest extends TestCase
{
    public function testSiteUrlPrefersConfigOverrideAndStripsTrailingSlash(): void
    {
        $app = new Application('/tmp', '/tmp', [
            'app' => ['url' => 'https://www.example.com/'],
        ]);

        self::assertSame('https://www.example.com', $app->siteUrl());
    }

    public function testSiteUrlFallsBackToRequestWhenConfigAbsent(): void
    {
        $app = new Application(
            '/tmp',
            '/tmp',
            ['app' => []],
            Request::create('http://localhost:8000/'),
        );

        self::assertSame('http://localhost:8000', $app->siteUrl());
    }

    public function testSiteModelExposesResolvedUrl(): void
    {
        $app = new Application('/tmp', '/tmp', [
            'app' => ['url' => 'https://example.com'],
        ]);

        self::assertSame('https://example.com', $app->siteLoader()->load()->url());
    }

    public function testPageUrlIsAbsoluteWhilePathStaysTheRoute(): void
    {
        $root = sys_get_temp_dir() . '/garner-page-url-' . bin2hex(random_bytes(6));
        mkdir($root . '/routes/about', 0o777, true);
        file_put_contents($root . '/routes/+page.json', '{"title": "Home"}');
        file_put_contents($root . '/routes/about/+page.json', '{"title": "About"}');

        try {
            $app = new Application($root, $root, [
                'app' => ['debug' => true, 'url' => 'https://example.com'],
            ]);

            $home = $app->pages()->home();
            $about = $app->pages()->find('/about');

            self::assertNotNull($home);
            self::assertNotNull($about);
            self::assertSame('/', $home->path());
            self::assertSame('https://example.com/', $home->url());
            self::assertSame('/about', $about->path());
            self::assertSame('https://example.com/about', $about->url());
        } finally {
            $this->removeDirectory($root);
        }
    }

    /**
     * @return iterable<string, array{string, array<array-key, mixed>, string}>
     */
    public static function composedUrls(): iterable
    {
        yield 'base only' => ['', [], 'https://example.com'];
        yield 'root' => ['/', [], 'https://example.com/'];
        yield 'path' => ['/sitemap.txt', [], 'https://example.com/sitemap.txt'];
        yield 'path without leading slash' => [
            'sitemap.txt',
            [],
            'https://example.com/sitemap.txt',
        ];
        yield 'query per RFC 3986' => [
            '/confirm',
            ['uuid' => 'a1', 'ref' => 'x y+z/='],
            'https://example.com/confirm?uuid=a1&ref=x%20y%2Bz%2F%3D',
        ];
        yield 'empty query adds nothing' => ['/confirm', [], 'https://example.com/confirm'];
        yield 'null values are left out' => [
            '/search',
            ['q' => null],
            'https://example.com/search',
        ];
        yield 'query goes before the fragment' => [
            '/confirm#done',
            ['ref' => 'a'],
            'https://example.com/confirm?ref=a#done',
        ];
        yield 'fragment after an existing query' => [
            '/search?page=2#results',
            ['q' => 'a'],
            'https://example.com/search?page=2&q=a#results',
        ];
        yield 'path with a query already' => [
            '/search?page=2',
            ['q' => 'a b'],
            'https://example.com/search?page=2&q=a%20b',
        ];
    }

    /**
     * @param array<array-key, mixed> $query
     */
    #[DataProvider('composedUrls')]
    public function testComposesAbsoluteUrls(string $path, array $query, string $expected): void
    {
        self::assertSame($expected, Url::compose('https://example.com', $path, $query));
    }

    public function testApplicationUrlComposesOnTheSiteUrl(): void
    {
        $app = new Application('/tmp', '/tmp', [
            'app' => ['url' => 'https://example.com/'],
        ]);

        self::assertSame('https://example.com', $app->url());
        self::assertSame('https://example.com/confirm?ref=a%20b', $app->url('/confirm', [
            'ref' => 'a b',
        ]));
    }

    public function testSiteUrlTakesAPathAndQueryInTemplates(): void
    {
        $app = new Application('/tmp', '/tmp', [
            'app' => ['url' => 'https://example.com'],
        ]);
        $twig = new Environment(new ArrayLoader([
            'page' => "{{ site.url }}|{{ site.url('/sitemap.txt') }}|{{ site.url('/confirm', {ref: 'a b'}) }}",
        ]));

        self::assertSame('https://example.com|https://example.com/sitemap.txt|https://example.com/confirm?ref=a%20b', $twig->render('page', [
            'site' => $app->siteLoader()->load(),
        ]));
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $items = scandir($directory);

        foreach ($items === false ? [] : $items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $directory . '/' . $item;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }

        rmdir($directory);
    }
}
