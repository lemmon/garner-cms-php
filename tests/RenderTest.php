<?php

declare(strict_types=1);

namespace Garner\Tests;

use Garner\Content\InvalidEntryException;
use Garner\Content\Page;
use Garner\Content\PageCollection;
use Garner\Content\PublicSite;
use Garner\Core\Application;
use Garner\Core\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RenderTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/garner-test-' . bin2hex(random_bytes(6));
        $this->writeTemplates();
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testRendersHomePage(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeFile('routes/main.md', '# Hello world');

        $response = $this->app()->publicSite()->respond('/');

        self::assertSame(200, $response->status());
        self::assertStringContainsString('<h1>Home</h1>', $response->body());
        self::assertStringContainsString('Hello world', $response->body());
    }

    public function testRendersNestedPage(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('blog/post', [
            'template' => 'default',
            'created' => '2026-06-19',
            'title' => 'A post',
        ]);

        $response = $this->app()->publicSite()->respond('/blog/post');

        self::assertSame(200, $response->status());
        self::assertStringContainsString('A post', $response->body());
    }

    public function testUnknownPathReturns404(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);

        $response = $this->app()->publicSite()->respond('/missing');

        self::assertSame(404, $response->status());
    }

    public function testControllerNotFoundExceptionRendersSite404(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('boom', ['template' => 'default', 'created' => '2026-06-19']);
        $this->writeFile(
            'routes/boom/+controller.php',
            "<?php\nuse Garner\\Core\\NotFoundException;\n"
            . "return static function (\$page, \$site, \$app) { throw new NotFoundException('no such thing'); };\n",
        );

        $response = $this->app()->publicSite()->respond('/boom');

        self::assertSame(404, $response->status());
        self::assertSame('Not found: /boom', $response->body());
    }

    public function testCustomRouteNotFoundExceptionRendersSite404(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeFile(
            'app/routes.php',
            "<?php\nuse Garner\\Core\\NotFoundException;\n"
            . "return ['/custom' => static function (\$app) { throw new NotFoundException(); }];\n",
        );
        $app = $this->app();

        $response = $app->customRoutes()->respond('/custom', $app);

        self::assertNotNull($response);
        self::assertSame(404, $response->status());
        self::assertSame('Not found: /custom', $response->body());
    }

    public function testCustomRouteTrailingSlashRedirectsToRegisteredPath(): void
    {
        $this->writeFile(
            'app/routes.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return ['/custom' => static fn(\$app) => RenderedResponse::text('custom')];\n",
        );
        $app = $this->app();

        $response = $app->customRoutes()->respond('/custom/', $app, 'a=1&b=2', '/blog');

        self::assertNotNull($response);
        self::assertSame(308, $response->status());
        self::assertSame('/blog/custom?a=1&b=2', $response->header('Location'));

        $plain = $app->customRoutes()->respond('//custom', $app);

        self::assertNotNull($plain);
        self::assertSame(308, $plain->status());
        self::assertSame('/custom', $plain->header('Location'));
    }

    public function testCustomRouteRegisteredWithTrailingSlashStillMatchesExactly(): void
    {
        $this->writeFile(
            'app/routes.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return [\n"
            . "    '/custom' => static fn(\$app) => RenderedResponse::text('bare'),\n"
            . "    '/custom/' => static fn(\$app) => RenderedResponse::text('slashed'),\n"
            . "];\n",
        );
        $app = $this->app();

        self::assertSame('slashed', $app->customRoutes()->respond('/custom/', $app)?->body());
        self::assertSame('bare', $app->customRoutes()->respond('/custom', $app)?->body());
    }

    public function testCustomRouteTrailingSlashWithoutARegisteredRouteFallsThrough(): void
    {
        $this->writeFile(
            'app/routes.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return ['/custom' => static fn(\$app) => RenderedResponse::text('custom')];\n",
        );
        $app = $this->app();

        // Not a custom route: left to filesystem routing, which owns its own
        // canonical redirect.
        self::assertNull($app->customRoutes()->respond('/other/', $app));
    }

    public function testNullCustomRouteIsAbsentForTheRedirectToo(): void
    {
        $this->writeFile('app/routes.php', "<?php\nreturn ['/x' => null];\n");
        $app = $this->app();

        self::assertNull($app->customRoutes()->respond('/x', $app));
        self::assertNull($app->customRoutes()->respond('/x/', $app));
    }

    public function testCustomRouteHandlerReceivesTheSite(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeFile(
            'app/routes.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return ['/custom' => static fn(\$app, \$site) => RenderedResponse::text(\n"
            . "    \$site->title() . ' / ' . \$site->home()?->title(),\n"
            . ")];\n",
        );
        $app = $this->app();

        self::assertSame(
            'Test Site / Home',
            $app->customRoutes()->respond('/custom', $app)?->body(),
        );
    }

    public function testOneArgumentCustomRouteHandlerDoesNotLoadTheSite(): void
    {
        // Unparseable site metadata: loading the Site would throw, so a
        // successful response shows a handler that only takes $app never
        // triggers the load.
        $this->writeFile('routes/+site.json', '{');
        $this->writeFile(
            'app/routes.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return ['/hook' => static fn(\$app) => RenderedResponse::json(['ok' => true])];\n",
        );
        $app = $this->app();

        $response = $app->customRoutes()->respond('/hook', $app);

        self::assertNotNull($response);
        self::assertSame(200, $response->status());
    }

    public function testInvokableCustomRouteHandlerReceivesTheSite(): void
    {
        $this->writeFile(
            'app/routes.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return ['/custom' => new class {\n"
            . "    public function __invoke(\$app, \$site): RenderedResponse\n"
            . "    {\n"
            . "        return RenderedResponse::text(\$site->title());\n"
            . "    }\n"
            . "}];\n",
        );
        $app = $this->app();

        self::assertSame('Test Site', $app->customRoutes()->respond('/custom', $app)?->body());
    }

    public function testVariadicCustomRouteHandlerReceivesTheSite(): void
    {
        $this->writeFile(
            'app/routes.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return ['/custom' => static fn(...\$args) => RenderedResponse::text(\n"
            . "    \$args[1]->title(),\n"
            . ")];\n",
        );
        $app = $this->app();

        self::assertSame('Test Site', $app->customRoutes()->respond('/custom', $app)?->body());
    }

    public function testTypedSiteParameterReceivesTheSite(): void
    {
        $this->writeFile(
            'app/routes.php',
            "<?php\nuse Garner\\Content\\Site;\nuse Garner\\Core\\Application;\n"
            . "use Garner\\Render\\RenderedResponse;\n"
            . "return ['/custom' => static fn(Application \$app, ?Site \$site) => "
            . "RenderedResponse::text(\$site?->title() ?? '')];\n",
        );
        $app = $this->app();

        self::assertSame('Test Site', $app->customRoutes()->respond('/custom', $app)?->body());
    }

    public function testSecondParameterThatCannotTakeTheSiteNamesTheContract(): void
    {
        $this->writeFile(
            'app/routes.php',
            "<?php\nuse Garner\\Core\\Application;\nuse Garner\\Core\\Request;\n"
            . "use Garner\\Render\\RenderedResponse;\n"
            . "return ['/custom' => static fn(Application \$app, Request \$request) => "
            . "RenderedResponse::text('never')];\n",
        );
        $app = $this->app();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('handlers are called as ($app) or ($app, $site)');

        $app->customRoutes()->respond('/custom', $app);
    }

    public function testTwoArgumentCustomRouteNotFoundExceptionRendersSite404(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeFile(
            'app/routes.php',
            "<?php\nuse Garner\\Core\\NotFoundException;\n"
            . "return ['/custom' => static function (\$app, \$site) { throw new NotFoundException(); }];\n",
        );
        $app = $this->app();

        $response = $app->customRoutes()->respond('/custom', $app);

        self::assertNotNull($response);
        self::assertSame(404, $response->status());
        self::assertSame('Not found: /custom', $response->body());
    }

    public function testContainerDirectoryWithoutEntryIsNotRoutable(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('blog/post', ['template' => 'default', 'created' => '2026-06-19']);

        // /blog has no entry file of its own, only /blog/post does.
        self::assertSame(404, $this->app()->publicSite()->respond('/blog')->status());
    }

    public function testIdIsInheritedFromDirectoryName(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19']);
        $this->writeEntry('products/widget', ['template' => 'default', 'created' => '2026-06-19']);

        $app = $this->app();
        self::assertSame(200, $app->publicSite()->respond('/products/widget')->status());
        self::assertSame('widget', $this->indexedId($app, '/products/widget'));
    }

    public function testRootIdFallsBackToHomeRatherThanTheContentDirectoryName(): void
    {
        // The root's directory is the content root ("routes"), an internal name
        // no site chose for its home page.
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19']);

        $app = $this->app();
        self::assertSame('home', $this->indexedId($app, '/'));
        self::assertSame('home', $app->pages()->home()?->id());
        self::assertSame('/', $app->pages()->findById('home')?->path());
    }

    public function testExplicitRootIdWinsOverTheHomeFallback(): void
    {
        $this->writeEntry('', ['id' => 'start', 'template' => 'home', 'created' => '2026-06-19']);

        self::assertSame('start', $this->indexedId($this->app(), '/'));
    }

    public function testDuplicateIdsAcrossDirectoriesAreRejected(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19']);
        $this->writeEntry('products/clash', ['template' => 'default', 'created' => '2026-06-19']);
        $this->writeEntry('categories/clash', ['template' => 'default', 'created' => '2026-06-19']);

        $this->expectException(InvalidEntryException::class);
        $this->app()->publicSite()->respond('/products/clash');
    }

    public function testExplicitIdWinsOverDirectoryName(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19']);
        $this->writeEntry('products/widget', [
            'id' => 'explicit-id',
            'template' => 'default',
            'created' => '2026-06-19',
        ]);

        self::assertSame('explicit-id', $this->indexedId($this->app(), '/products/widget'));
    }

    public function testColocatedTemplateOverridesTemplateField(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('custom', [
            'template' => 'default',
            'created' => '2026-06-19',
            'title' => 'Custom',
        ]);
        $this->writeFile('routes/custom/+template.twig', 'CO-LOCATED: {{ page.title }}');

        $response = $this->app()->publicSite()->respond('/custom');

        self::assertSame(200, $response->status());
        self::assertStringContainsString('CO-LOCATED: Custom', $response->body());
    }

    public function testColocatedTemplateCanExtendSiteTemplate(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('about', [
            'template' => 'default',
            'created' => '2026-06-19',
            'title' => 'About',
        ]);
        $this->writeFile(
            'routes/about/+template.twig',
            '{% extends "base.twig" %}{% block content %}OVERRIDDEN {{ page.title }}{% endblock %}',
        );

        $body = $this->app()->publicSite()->respond('/about')->body();

        self::assertStringContainsString('<title>About</title>', $body);
        self::assertStringContainsString('OVERRIDDEN About', $body);
    }

    public function testColocatedTemplatesDoNotCollideInOneProcess(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('one', [
            'template' => 'default',
            'created' => '2026-06-19',
            'title' => 'One',
        ]);
        $this->writeFile('routes/one/+template.twig', 'PAGE ONE: {{ page.title }}');
        $this->writeEntry('two', [
            'template' => 'default',
            'created' => '2026-06-19',
            'title' => 'Two',
        ]);
        $this->writeFile('routes/two/+template.twig', 'PAGE TWO: {{ page.title }}');

        $app = $this->app();

        self::assertStringContainsString(
            'PAGE ONE: One',
            $app->publicSite()->respond('/one')->body(),
        );
        self::assertStringContainsString(
            'PAGE TWO: Two',
            $app->publicSite()->respond('/two')->body(),
        );
    }

    public function testColocatedControllerReturningResponseBypassesTwig(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('api', [
            'template' => 'default',
            'created' => '2026-06-19',
            'title' => 'Api',
        ]);
        $this->writeFile(
            'routes/api/+controller.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return static fn(\$page, \$site, \$app) => RenderedResponse::json(['ok' => true]);\n",
        );

        $response = $this->app()->publicSite()->respond('/api');

        self::assertSame(200, $response->status());
        self::assertStringContainsString('application/json', $response->contentType());
        self::assertStringContainsString('"ok"', $response->body());
    }

    public function testControllerFileVariablesDoNotLeakIntoDispatch(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('api', [
            'template' => 'default',
            'created' => '2026-06-19',
            'title' => 'Api',
        ]);
        // Top-level names matching the dispatcher's own locals must not
        // replace the page and site it passes to the controller.
        $this->writeFile(
            'routes/api/+controller.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "\$page = 'clobbered';\n\$site = null;\n"
            . "return static fn(\$page, \$site, \$app) => RenderedResponse::text(\$page->path());\n",
        );

        $response = $this->app()->publicSite()->respond('/api');

        self::assertSame(200, $response->status());
        self::assertSame('/api', $response->body());
    }

    public function testCustomRoutesFileVariablesDoNotChangeMatchedPath(): void
    {
        // A routes file that loops over `$path` at the top level must not
        // overwrite the requested path the route lookup uses.
        $this->writeFile(
            'app/routes.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "foreach (['/one', '/two', '/three'] as \$path) {}\n"
            . "return ['/three' => static fn(\$app) => RenderedResponse::text('three')];\n",
        );
        $app = $this->app();

        self::assertNull($app->customRoutes()->respond('/unrelated', $app));
        self::assertSame('three', $app->customRoutes()->respond('/three', $app)?->body());
    }

    public function testControllerOnlyDirectoryRoutesAsEndpoint(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeFile(
            'routes/sitemap.txt/+controller.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return static fn(\$page, \$site, \$app) => RenderedResponse::text('sitemap-body');\n",
        );

        // No +page.json — a controller-only directory is a routable endpoint.
        $response = $this->app()->publicSite()->respond('/sitemap.txt');

        self::assertSame(200, $response->status());
        self::assertStringContainsString('text/plain', $response->contentType());
        self::assertStringContainsString('sitemap-body', $response->body());
    }

    public function testNonCanonicalPathRedirectsToCanonical(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('about', ['created' => '2026-06-19', 'title' => 'About']);

        $response = $this->app()->publicSite()->respond('/about/');

        self::assertSame(308, $response->status());
        self::assertSame('/about', $response->location());
        self::assertSame('', $response->body());

        // Any number of trailing slashes collapses to the same canonical target.
        self::assertSame('/about', $this->app()->publicSite()->respond('/about////')->location());

        // Slash-only spellings of the root redirect to "/".
        self::assertSame('/', $this->app()->publicSite()->respond('///')->location());
    }

    public function testCanonicalRedirectPreservesTheQueryString(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('about', ['created' => '2026-06-19', 'title' => 'About']);

        $response = $this->app()->publicSite()->respond('/about/', 'foo=bar&baz=1');

        self::assertSame(308, $response->status());
        self::assertSame('/about?foo=bar&baz=1', $response->location());
    }

    public function testCanonicalRedirectPreservesTheBasePath(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('about', ['created' => '2026-06-19', 'title' => 'About']);

        $response = $this->app()->publicSite()->respond('/about/', 'x=1', '/blog');

        self::assertSame(308, $response->status());
        self::assertSame('/blog/about?x=1', $response->location());
    }

    public function testControllerRedirectLocationIsEmittedVerbatim(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeFile(
            'routes/old/+controller.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return static fn(\$page, \$site, \$app) => RenderedResponse::redirect('/search?q=php');\n",
        );

        // The request's own query must not be appended to a controller's target.
        $response = $this->app()->publicSite()->respond('/old', 'utm=1');

        self::assertSame(308, $response->status());
        self::assertSame('/search?q=php', $response->location());
    }

    public function testCanonicalPathServesWithoutRedirect(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);

        $response = $this->app()->publicSite()->respond('/');

        self::assertSame(200, $response->status());
        self::assertNull($response->location());
    }

    public function testNonCanonicalEndpointPathRedirects(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeFile(
            'routes/sitemap.txt/+controller.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return static fn(\$page, \$site, \$app) => RenderedResponse::text('sitemap-body');\n",
        );

        $response = $this->app()->publicSite()->respond('/sitemap.txt/////');

        self::assertSame(308, $response->status());
        self::assertSame('/sitemap.txt', $response->location());
    }

    public function testNonCanonicalUnroutablePathIs404NotRedirect(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('wip', ['created' => '2026-06-19', 'title' => 'WIP', 'draft' => true]);

        // A missing page 404s directly — no redirect into a 404.
        $missing = $this->app()->publicSite()->respond('/nope/');
        self::assertSame(404, $missing->status());
        self::assertNull($missing->location());

        // A draft behaves like a missing page: redirecting would reveal it exists.
        $draft = $this->app()->publicSite()->respond('/wip/');
        self::assertSame(404, $draft->status());
        self::assertNull($draft->location());
    }

    public function testEndpointIsExcludedFromThePageTree(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('about', ['created' => '2026-06-19', 'title' => 'About']);
        $this->writeFile(
            'routes/feed.xml/+controller.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return static fn(\$page, \$site, \$app) => RenderedResponse::text('feed');\n",
        );

        $app = $this->app();

        // The endpoint routes...
        self::assertSame(200, $app->publicSite()->respond('/feed.xml')->status());

        // ...but never appears in traversal (site.index / children).
        $site = $app->siteLoader()->load($app->pages());
        self::assertSame(['/', '/about'], $this->paths($site->index()));
        self::assertSame(['/about'], $this->paths($app->pages()->home()?->children()));
    }

    public function testRootEndpointRoutesButIsNotHome(): void
    {
        $this->writeFile(
            'routes/+controller.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return static fn(\$page, \$site, \$app) => RenderedResponse::text('root-endpoint');\n",
        );
        $this->writeEntry('about', ['created' => '2026-06-19', 'title' => 'About']);
        $this->writeEntry('about/team', ['created' => '2026-06-19', 'title' => 'Team']);

        $app = $this->app();

        // The root endpoint routes and dispatches...
        $response = $app->publicSite()->respond('/');
        self::assertSame(200, $response->status());
        self::assertStringContainsString('root-endpoint', $response->body());

        // ...but it is not the home page, so it is left out of the site-level
        // listings while the pages beneath it still appear.
        self::assertNull($app->pages()->home());
        $site = $app->siteLoader()->load($app->pages());
        self::assertSame(['/about'], $this->paths($site->children()));
        self::assertSame(['/about', '/about/team'], $this->paths($site->index()));

        // Sibling content pages still route normally.
        self::assertSame(200, $app->publicSite()->respond('/about')->status());
    }

    public function testSiteListingsIncludeADraftHomeOnlyWhenDraftsAreRequested(): void
    {
        $this->writeEntry('', ['created' => '2026-06-19', 'title' => 'Home', 'draft' => true]);
        $this->writeEntry('about', ['created' => '2026-06-19', 'title' => 'About']);
        $this->writeEntry('about/team', ['created' => '2026-06-19', 'title' => 'Team']);

        $app = $this->app();
        $site = $app->siteLoader()->load($app->pages());

        // Published only: the draft home hides itself and, by cascade, its pages.
        self::assertNull($site->home());
        self::assertSame([], $this->paths($site->children()));
        self::assertSame([], $this->paths($site->index()));

        self::assertSame(['/', '/about'], $this->paths($site->children(drafts: true)));
        self::assertSame(['/', '/about', '/about/team'], $this->paths($site->index(drafts: true)));
    }

    public function testSiteListingsWithoutAnyRootEntryStillListTopLevelPages(): void
    {
        // routes/ as a plain container: no page entry, no endpoint at the root.
        $this->writeEntry('about', ['created' => '2026-06-19', 'title' => 'About']);
        $this->writeEntry('about/team', ['created' => '2026-06-19', 'title' => 'Team']);

        $app = $this->app();
        $site = $app->siteLoader()->load($app->pages());

        self::assertSame(['/about'], $this->paths($site->children()));
        self::assertSame(['/about', '/about/team'], $this->paths($site->index()));
    }

    public function testEndpointIsNotResolvedByFindById(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeFile(
            'routes/robots.txt/+controller.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return static fn(\$page, \$site, \$app) => RenderedResponse::text('robots');\n",
        );

        // The endpoint's id is its directory name, but it is not a content reference.
        self::assertNull($this->app()->pages()->findById('robots.txt'));
    }

    public function testSiteControllerProvidesSharedContextToEveryPage(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeFile('app/templates/home.twig', '<p>{{ shared }}</p>');
        $this->writeFile(
            'app/controllers/site.php',
            "<?php\nreturn static fn(\$page, \$site, \$app) => ['shared' => 'site-wide'];\n",
        );

        self::assertStringContainsString(
            'site-wide',
            $this->app()->publicSite()->respond('/')->body(),
        );
    }

    public function testPageControllerOverridesSiteControllerKeys(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeFile('app/templates/home.twig', '<p>{{ greeting }}</p>');
        $this->writeFile(
            'app/controllers/site.php',
            "<?php\nreturn static fn(\$page, \$site, \$app) => ['greeting' => 'from-site'];\n",
        );
        $this->writeFile(
            'routes/+controller.php',
            "<?php\nreturn static fn(\$page, \$site, \$app) => ['greeting' => 'from-page'];\n",
        );

        $body = $this->app()->publicSite()->respond('/')->body();

        self::assertStringContainsString('from-page', $body);
        self::assertStringNotContainsString('from-site', $body);
    }

    public function testSiteControllerMustNotReturnAResponse(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeFile(
            'app/controllers/site.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return static fn(\$page, \$site, \$app) => RenderedResponse::text('nope');\n",
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/must return an array of shared context/');

        $this->app()->publicSite()->respond('/');
    }

    public function testTwigExtensionsHookRegistersFunctionsAndSeesTheApp(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeFile('app/templates/home.twig', '{{ shout(page.title) }} on {{ app_name }}');
        $this->writeFile(
            'app/twig.php',
            "<?php\nuse Twig\\TwigFunction;\n"
            . "return static function (\$twig, \$app): void {\n"
            . "    \$twig->addFunction(new TwigFunction('shout', strtoupper(...)));\n"
            . "    \$twig->addGlobal('app_name', \$app->config('app.name'));\n"
            . "};\n",
        );

        $body = $this->app()->publicSite()->respond('/')->body();

        self::assertStringContainsString('HOME', $body);
        self::assertStringContainsString('Test Site', $body);
    }

    public function testExcerptFiltersRenderListingCardsAndDescriptions(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('posts', [
            'template' => 'list',
            'created' => '2026-06-19',
            'title' => 'Posts',
        ]);
        $this->writeEntry('posts/one', [
            'template' => 'default',
            'created' => '2026-06-19',
            'title' => 'One',
            'summary' => 'Kids <12 eat free & more',
        ]);
        $this->writeFile(
            'routes/posts/one/main.md',
            "# One\n\nWe **ship** fast & [well][x].\n\nSecond paragraph.\n\n[x]: /x",
        );
        $this->writeFile(
            'app/templates/list.twig',
            "{% for child in page.children %}\n"
            . "{{ child.content.main|first_paragraph }}\n"
            . '<meta content="{{ child.content.main|first_paragraph|excerpt(20) }}">'
            . "\n<meta content=\"{{ child.summary|excerpt(160) }}\">"
            . "\n{% endfor %}"
            . "\n<i>{{ '<b>Raw</b> &amp; safe'|raw|excerpt }}</i>"
            . "\n{% set note %}<p>Set</p>\n<p>block</p>{% endset %}<i>{{ note|excerpt }}</i>",
        );

        $body = $this->app()->publicSite()->respond('/posts')->body();

        self::assertStringContainsString(
            '<p>We <strong>ship</strong> fast &amp; <a href="/x">well</a>.</p>',
            $body,
        );
        self::assertStringNotContainsString('Second paragraph', $body);
        // Plain text, escaped once: no Markdown syntax, no double-encoding.
        self::assertStringContainsString('<meta content="We ship fast &amp; well.">', $body);
        // A plain string is not read as HTML: `<12` survives.
        self::assertStringContainsString('<meta content="Kids &lt;12 eat free &amp; more">', $body);
        // HTML Twig knows to be safe is read as HTML, however it got there.
        self::assertStringContainsString('<i>Raw &amp; safe</i>', $body);
        self::assertStringContainsString('<i>Set block</i>', $body);
    }

    public function testSiteFilterReplacesABuiltInOfTheSameName(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeFile('app/templates/home.twig', '{{ page.title|excerpt }}');
        $this->writeFile(
            'app/twig.php',
            "<?php\nuse Twig\\TwigFilter;\n"
            . "return static function (\$twig): void {\n"
            . "    \$twig->addFilter(new TwigFilter('excerpt', static fn(\$value) => 'site: ' . \$value));\n"
            . "};\n",
        );

        self::assertStringContainsString(
            'site: Home',
            $this->app()->publicSite()->respond('/')->body(),
        );
    }

    public function testAssetFunctionVersionsFilesUnderPublic(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeFile('public/assets/main.css', 'body { color: red }');
        $this->writeFile(
            'app/templates/home.twig',
            '<link href="{{ asset(\'assets/main.css\') }}">'
            . '<link href="{{ asset(\'assets/missing.css\') }}">',
        );

        $body = $this->app()->publicSite()->respond('/')->body();
        $version = substr(hash('xxh128', 'body { color: red }'), 0, 12);

        self::assertStringContainsString('<link href="/assets/main.' . $version . '.css">', $body);
        self::assertStringContainsString('<link href="/assets/missing.css">', $body);
    }

    public function testSiteAssetFunctionReplacesTheBuiltIn(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeFile('app/templates/home.twig', '{{ asset("main.css") }}');
        $this->writeFile(
            'app/twig.php',
            "<?php\nuse Twig\\TwigFunction;\n"
            . "return static function (\$twig): void {\n"
            . "    \$twig->addFunction(new TwigFunction('asset', static fn(\$path) => 'site: ' . \$path));\n"
            . "};\n",
        );

        self::assertStringContainsString(
            'site: main.css',
            $this->app()->publicSite()->respond('/')->body(),
        );
    }

    public function testTwigExtensionsHookMustReturnACallable(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeFile('app/twig.php', "<?php\nreturn 'not-a-callable';\n");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/must return a callable/');

        $this->app()->publicSite()->respond('/');
    }

    public function testColocatedControllerDataIsMergedIntoTemplate(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('greet', [
            'template' => 'default',
            'created' => '2026-06-19',
            'title' => 'Greet',
        ]);
        $this->writeFile(
            'routes/greet/+controller.php',
            "<?php\nreturn static fn(\$page, \$site, \$app) => ['greeting' => 'Hello there'];\n",
        );
        $this->writeFile('routes/greet/+template.twig', '{{ greeting }}');

        self::assertStringContainsString(
            'Hello there',
            $this->app()->publicSite()->respond('/greet')->body(),
        );
    }

    public function testTemplateFieldMatchesItsFileByExactCase(): void
    {
        $this->writeFile('app/templates/article.twig', 'Article template');
        $this->writeFile('app/templates/default.twig', 'Default template');
        $this->writeEntry('right', ['template' => 'article']);
        $this->writeEntry('wrong', ['template' => 'Article']);
        $site = $this->app()->publicSite();

        self::assertSame('Article template', $site->respond('/right')->body());
        self::assertSame('Default template', $site->respond('/wrong')->body());
    }

    public function testTemplateFieldMatchesItsControllerByExactCase(): void
    {
        $this->writeFile('app/templates/default.twig', '{{ from|default("no controller") }}');
        $this->writeFile(
            'app/controllers/article.php',
            "<?php return static fn(): array => ['from' => 'controller'];",
        );
        $this->writeEntry('right', ['template' => 'article']);
        $this->writeEntry('wrong', ['template' => 'Article']);
        $site = $this->app()->publicSite();

        self::assertSame('controller', $site->respond('/right')->body());
        self::assertSame('no controller', $site->respond('/wrong')->body());
    }

    public function testTemplateReferencesMatchByExactCase(): void
    {
        $this->writeEntry('about', []);
        $this->writeFile('app/templates/partials/nav.twig', 'Nav');
        $this->writeFile(
            'routes/about/+template.twig',
            "{{ include('partials/nav.twig') }} {{ include('partials/Nav.twig', ignore_missing: true) }}|"
            . "{{ include('Partials/nav.twig') }}",
        );

        $this->expectException(\Twig\Error\LoaderError::class);
        $this->expectExceptionMessage('Unable to find template "Partials/nav.twig"');

        $this->app()->publicSite()->respond('/about');
    }

    public function testTemplateFallsBackToDefaultWhenAbsent(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('plain', ['created' => '2026-06-19', 'title' => 'Plain']);
        $this->writeFile('routes/plain/main.md', 'plain body');

        $response = $this->app()->publicSite()->respond('/plain');

        self::assertSame(200, $response->status());
        self::assertStringContainsString('<h1>Plain</h1>', $response->body());
        self::assertStringContainsString('plain body', $response->body());
    }

    public function testControllerEndpointNeedsNoTemplate(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('ping', ['created' => '2026-06-19']);
        $this->writeFile(
            'routes/ping/+controller.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return static fn(\$page, \$site, \$app) => RenderedResponse::json(['pong' => true]);\n",
        );

        $response = $this->app()->publicSite()->respond('/ping');

        self::assertSame(200, $response->status());
        self::assertStringContainsString('application/json', $response->contentType());
        self::assertStringContainsString('"pong"', $response->body());
    }

    public function testSiteHomeTargetsHomePage(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);

        $app = $this->app();
        $home = $app->siteLoader()->load($app->pages())->home();

        self::assertNotNull($home);
        self::assertSame('/', $home->path());
        self::assertSame('Home', $home->title());
    }

    public function testSiteChildrenListsHomeAndImmediateChildren(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('about', ['created' => '2026-06-19', 'title' => 'About']);
        $this->writeEntry('contact', ['created' => '2026-06-19', 'title' => 'Contact']);

        $app = $this->app();
        $site = $app->siteLoader()->load($app->pages());

        self::assertSame(['/', '/about', '/contact'], $this->paths($site->children()));
    }

    public function testPageChildrenExcludesSelfAndListsImmediate(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('about', ['created' => '2026-06-19', 'title' => 'About']);
        $this->writeEntry('contact', ['created' => '2026-06-19', 'title' => 'Contact']);

        $home = $this->app()->pages()->home();

        // Home's own children, without home itself.
        self::assertSame(['/about', '/contact'], $this->paths($home?->children()));
    }

    public function testChildrenAreDirectOnly(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('blog', ['created' => '2026-06-19', 'title' => 'Blog']);
        $this->writeEntry('blog/post', ['created' => '2026-06-19', 'title' => 'Post']);

        $app = $this->app();

        self::assertSame(['/blog'], $this->paths($app->pages()->home()?->children()));
        self::assertSame(['/blog/post'], $this->paths($app->pages()->find('/blog')?->children()));
    }

    public function testHomeHasNoParentOrAncestors(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);

        $home = $this->app()->pages()->home();

        self::assertNull($home?->parent());
        self::assertSame([], $this->paths($home?->ancestors()));
    }

    public function testParentReturnsTheImmediateAncestorPage(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('blog', ['created' => '2026-06-19', 'title' => 'Blog']);
        $this->writeEntry('blog/post', ['created' => '2026-06-19', 'title' => 'Post']);

        $post = $this->app()->pages()->find('/blog/post');

        self::assertSame('/blog', $post?->parent()?->path());
    }

    public function testAncestorsListsTheFullChainRootFirst(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('blog', ['created' => '2026-06-19', 'title' => 'Blog']);
        $this->writeEntry('blog/post', ['created' => '2026-06-19', 'title' => 'Post']);

        $post = $this->app()->pages()->find('/blog/post');

        self::assertSame(['/', '/blog'], $this->paths($post?->ancestors()));
    }

    public function testParentSkipsNonPageIntermediateDirectories(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        // "work" is a plain grouping directory: no +page.json of its own.
        $this->writeEntry('work/case-study', ['created' => '2026-06-19', 'title' => 'Case Study']);

        $caseStudy = $this->app()->pages()->find('/work/case-study');

        self::assertSame('/', $caseStudy?->parent()?->path());
        self::assertSame(['/'], $this->paths($caseStudy->ancestors()));
    }

    public function testAncestorsDegradesInsteadOfFailingOnAStaleLockedIndex(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('blog', ['created' => '2026-06-19', 'title' => 'Blog']);
        $this->writeFile(
            'app/templates/breadcrumb.twig',
            '{% for ancestor in page.ancestors %}{{ ancestor.title }} / {% endfor %}{{ page.title }}',
        );
        $this->writeEntry('blog/post', [
            'template' => 'breadcrumb',
            'created' => '2026-06-19',
            'title' => 'Post',
        ]);

        $locked = fn(): Application => new Application($this->root, $this->root, [
            'app' => ['debug' => true, 'name' => 'Test Site', 'index' => ['mode' => 'locked']],
        ]);

        // Build the index once while /blog is still valid.
        $locked()->contentIndex()->rebuild();

        // Delete /blog's entry file without triggering a reindex — the exact
        // "trust the existing index" drift 'locked' mode (production) allows,
        // since it never rescans the filesystem on its own.
        unlink($this->root . '/routes/blog/+page.json');

        // A fresh Application/Pages per call, matching a fresh request hitting
        // the now-stale index.
        $post = $locked()->pages()->find('/blog/post');
        self::assertNotNull($post);

        // /blog/post's own content is completely valid; a corrupted ancestor
        // must degrade the chain, not 500 the whole render.
        self::assertSame(['/'], $this->paths($post->ancestors()));
        self::assertNull($post->parent());

        $response = $locked()->publicSite()->respond('/blog/post');
        self::assertSame(200, $response->status());
        self::assertStringContainsString('Post', $response->body());
    }

    public function testAncestorsExcludesAnAncestorThatBecameAnEndpointOnAStaleLockedIndex(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('blog', ['created' => '2026-06-19', 'title' => 'Blog']);
        $this->writeEntry('blog/post', [
            'template' => 'default',
            'created' => '2026-06-19',
            'title' => 'Post',
        ]);

        $locked = fn(): Application => new Application($this->root, $this->root, [
            'app' => ['debug' => true, 'name' => 'Test Site', 'index' => ['mode' => 'locked']],
        ]);

        // Build the index once while /blog is still a normal page.
        $locked()->contentIndex()->rebuild();

        // Turn /blog into a route endpoint on disk, without a reindex: the
        // stale index still has it recorded as endpoint = 0.
        unlink($this->root . '/routes/blog/+page.json');
        $this->writeFile(
            'routes/blog/+controller.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return static fn(\$page, \$site, \$app) => RenderedResponse::text('ok');\n",
        );

        $post = $locked()->pages()->find('/blog/post');
        self::assertNotNull($post);

        // /blog hydrates successfully now — as an endpoint, not a hydration
        // failure — but an endpoint is never a valid tree ancestor, matching
        // children()/descendants(). It must still be excluded, not exposed.
        self::assertSame(['/'], $this->paths($post->ancestors()));
        self::assertNull($post->parent());
    }

    public function testPagesCacheIsInvalidatedAfterAnExplicitReindex(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('about', ['created' => '2026-06-19', 'title' => 'Original']);

        $app = $this->app();
        $pages = $app->pages();

        $about = $pages->find('/about');
        self::assertNotNull($about);
        self::assertSame('Original', $about->title());

        // Edit content on disk, then rebuild the SAME ContentIndex instance
        // explicitly — the way the `reindex` CLI command does — rather than
        // relying on the automatic scan-mode freshness check, which only runs
        // once per instance. Pages must not keep serving what it hydrated and
        // cached before that rebuild.
        $this->writeEntry('about', ['created' => '2026-06-19', 'title' => 'Updated']);
        $app->contentIndex()->rebuild();

        $updated = $pages->find('/about');
        self::assertNotNull($updated);
        self::assertSame('Updated', $updated->title());
    }

    public function testParentIsReturnedEvenWhenItIsADraft(): void
    {
        $this->writeDraftCascadeFixture();

        // case-study is itself unrouted now (hidden cascades down from its draft
        // parent — see testDraftParentCascadesHiddenStatusToPublishedChild), so
        // fetch it the way an admin/preview listing would: explicitly bypassing
        // the hidden filter rather than through find().
        $caseStudy = $this->app()->pages()->children('/projects', drafts: true)->first();
        $parent = $caseStudy?->parent();

        self::assertSame('/projects', $parent?->path());
        self::assertTrue($parent->isDraft());
    }

    public function testEndpointHasNoExposedParent(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeFile(
            'routes/api/+controller.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return static fn(\$page, \$site, \$app) => RenderedResponse::text('ok');\n",
        );

        $endpoint = $this->app()->pages()->find('/api');

        self::assertNotNull($endpoint);
        self::assertTrue($endpoint->isEndpoint());
        self::assertNull($endpoint->parent());
        self::assertSame([], $this->paths($endpoint->ancestors()));
    }

    public function testDraftPageIsNotRoutable(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('wip', [
            'created' => '2026-06-19',
            'title' => 'WIP',
            'draft' => true,
        ]);

        self::assertSame(404, $this->app()->publicSite()->respond('/wip')->status());
    }

    public function testPreviewMergesRatherThanReplacesExistingResponseHeaders(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('wip', [
            'created' => '2026-06-19',
            'title' => 'WIP',
            'draft' => true,
            'draft_preview' => 'letmein',
        ]);
        $this->writeFile(
            'routes/wip/+controller.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return static fn(\$page, \$site, \$app) => RenderedResponse::html('wip')\n"
            . "    ->withHeader('X-Robots-Tag', 'nofollow, noarchive')\n"
            . "    ->withHeader('Cache-Control', 'no-transform');\n",
        );

        $response = $this->appWithQuery('/wip?preview=letmein')->publicSite()->respond('/wip');

        self::assertSame(200, $response->status());
        self::assertSame('nofollow, noarchive, noindex', $response->header('X-Robots-Tag'));
        self::assertSame('no-transform, private, no-store', $response->header('Cache-Control'));
    }

    public function testDraftPreviewGrantsAccessWithMatchingToken(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('wip', [
            'created' => '2026-06-19',
            'title' => 'WIP',
            'draft' => true,
            'draft_preview' => 'letmein',
        ]);

        $response = $this->appWithQuery('/wip?preview=letmein')->publicSite()->respond('/wip');

        self::assertSame(200, $response->status());
        self::assertStringContainsString('WIP', $response->body());
        self::assertSame('noindex', $response->header('X-Robots-Tag'));
        self::assertSame('private, no-store', $response->header('Cache-Control'));
    }

    public function testDraftPreviewRejectsWrongToken(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('wip', [
            'created' => '2026-06-19',
            'title' => 'WIP',
            'draft' => true,
            'draft_preview' => 'letmein',
        ]);

        $response = $this->appWithQuery('/wip?preview=nope')->publicSite()->respond('/wip');

        self::assertSame(404, $response->status());
    }

    public function testDraftPreviewWithNoTokenStill404s(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('wip', [
            'created' => '2026-06-19',
            'title' => 'WIP',
            'draft' => true,
            'draft_preview' => 'letmein',
        ]);

        self::assertSame(404, $this->app()->publicSite()->respond('/wip')->status());
    }

    public function testDraftPreviewDoesNotUnlockAnUnrelatedDraftPage(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('wip-a', [
            'created' => '2026-06-19',
            'title' => 'WIP A',
            'draft' => true,
            'draft_preview' => 'secret-a',
        ]);
        $this->writeEntry('wip-b', [
            'created' => '2026-06-19',
            'title' => 'WIP B',
            'draft' => true,
            'draft_preview' => 'secret-b',
        ]);

        $response = $this->appWithQuery('/wip-b?preview=secret-a')->publicSite()->respond('/wip-b');

        self::assertSame(404, $response->status());
    }

    public function testOrdinaryPageResponseHasNoNoindexHeader(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);

        $response = $this->app()->publicSite()->respond('/');

        self::assertSame(200, $response->status());
        self::assertNull($response->header('X-Robots-Tag'));
        self::assertNull($response->header('Cache-Control'));
    }

    public function testDraftPreviewMustBeANonEmptyString(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('bad', ['created' => '2026-06-19', 'draft_preview' => '']);

        $this->expectException(InvalidEntryException::class);
        $this->app()->publicSite()->respond('/');
    }

    public function testEphemeralPreviewTokenGrantsOneTimeAccess(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('wip', ['created' => '2026-06-19', 'title' => 'WIP', 'draft' => true]);

        $app = $this->appWithQuery('/wip?preview=onetime');
        $app->cache()->set(PublicSite::EPHEMERAL_PREVIEW_CACHE_PREFIX . '/wip', 'onetime', 300);

        $first = $app->publicSite()->respond('/wip');
        self::assertSame(200, $first->status());
        self::assertSame('noindex', $first->header('X-Robots-Tag'));

        // One-time: the same token is consumed on first use.
        $second = $app->publicSite()->respond('/wip');
        self::assertSame(404, $second->status());
    }

    public function testEphemeralPreviewRejectsAWrongToken(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('wip', ['created' => '2026-06-19', 'title' => 'WIP', 'draft' => true]);

        $app = $this->appWithQuery('/wip?preview=wrong-guess');
        $app->cache()->set(PublicSite::EPHEMERAL_PREVIEW_CACHE_PREFIX . '/wip', 'onetime', 300);

        self::assertSame(404, $app->publicSite()->respond('/wip')->status());
    }

    public function testEphemeralPreviewTokenSurvivesTheCanonicalRedirect(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('wip', ['created' => '2026-06-19', 'title' => 'WIP', 'draft' => true]);

        $app = $this->appWithQuery('/wip/?preview=onetime');
        $app->cache()->set(PublicSite::EPHEMERAL_PREVIEW_CACHE_PREFIX . '/wip', 'onetime', 300);

        // Non-canonical (trailing slash): must redirect, not consume the token.
        $redirect = $app->publicSite()->respond('/wip/', 'preview=onetime');
        self::assertSame(308, $redirect->status());
        self::assertSame('/wip?preview=onetime', $redirect->location());

        // The redirect's own destination must still be able to redeem it.
        $second = $app->publicSite()->respond('/wip');
        self::assertSame(200, $second->status());

        // And now it really is spent.
        self::assertSame(404, $app->publicSite()->respond('/wip')->status());
    }

    public function testPreviewDraftsServesEveryDraftWithoutAToken(): void
    {
        $this->writeDraftCascadeFixture();
        $site = $this->appPreviewingDrafts(true)->publicSite();

        // The draft itself, and a page hidden only by that draft ancestor.
        foreach (['/projects', '/projects/case-study'] as $path) {
            $response = $site->respond($path);

            self::assertSame(200, $response->status(), $path);
            self::assertSame('noindex', $response->header('X-Robots-Tag'), $path);
            self::assertSame('private, no-store', $response->header('Cache-Control'), $path);
        }

        self::assertSame('/projects', $site->respond('/projects/')->location());
        self::assertSame(404, $site->respond('/missing')->status());
    }

    public function testPreviewDraftsLeavesPublishedPagesAndListingsAlone(): void
    {
        $this->writeDraftCascadeFixture();
        $app = $this->appPreviewingDrafts(true);

        self::assertNull($app->publicSite()->respond('/')->header('X-Robots-Tag'));
        self::assertNotContains('/projects', $this->paths($app->pages()->children('/')));
    }

    /**
     * Debug mode and a localhost request must not be enough, and neither must a
     * string that merely isn't empty.
     */
    #[DataProvider('disabledPreviewDrafts')]
    public function testPreviewDraftsStaysOffUnlessExplicitlyEnabled(mixed $value): void
    {
        $this->writeDraftCascadeFixture();
        $app = $this->appPreviewingDrafts($value);

        self::assertSame(404, $app->publicSite()->respond('/projects')->status());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function disabledPreviewDrafts(): iterable
    {
        yield 'unset' => [null];
        yield 'false' => [false];
        yield 'false from .env' => ['false'];
        yield 'zero from .env' => ['0'];
        yield 'not a boolean' => ['maybe'];
    }

    public function testDraftParentCascadesHiddenStatusToPublishedChild(): void
    {
        $this->writeDraftCascadeFixture();

        // /projects/case-study never declares draft itself, but its parent does —
        // it must be just as unpublished, not independently routable or listed.
        self::assertSame(
            404,
            $this->app()->publicSite()->respond('/projects/case-study')->status(),
        );

        $home = $this->app()->pages()->home();
        self::assertNotNull($home);
        self::assertSame([], $this->paths($home->index()));
    }

    public function testCascadedHiddenDescendantsAreIncludedWithDraftsFlag(): void
    {
        $this->writeDraftCascadeFixture();

        $home = $this->app()->pages()->home();
        self::assertNotNull($home);

        self::assertSame(
            ['/projects', '/projects/case-study'],
            $this->paths($home->index(drafts: true)),
        );
    }

    public function testAncestorsAndParentStayStructuralForACascadedHiddenPage(): void
    {
        $this->writeDraftCascadeFixture();

        $caseStudy = $this->app()->pages()->children('/projects', drafts: true)->first();
        self::assertNotNull($caseStudy);

        self::assertSame('/projects', $caseStudy->parent()?->path());
        self::assertSame(['/', '/projects'], $this->paths($caseStudy->ancestors()));
    }

    public function testEndpointNestedUnderADraftDirectoryIsAlsoHidden(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('projects', [
            'created' => '2026-06-19',
            'title' => 'Projects',
            'draft' => true,
        ]);
        $this->writeFile(
            'routes/projects/api/+controller.php',
            "<?php\nuse Garner\\Render\\RenderedResponse;\n"
            . "return static fn(\$page, \$site, \$app) => RenderedResponse::text('ok');\n",
        );

        self::assertSame(404, $this->app()->publicSite()->respond('/projects/api')->status());
    }

    public function testPublishedExcludesACascadedHiddenGrandchildEvenWithDraftsFlag(): void
    {
        $this->writeDraftCascadeFixture();

        // The exact idiom the README pairs together: bypass the hidden filter to
        // see everything, then use the collection API to separate published from
        // hidden. case-study never declares draft itself — it's only hidden
        // because its parent "projects" is — so published() must still exclude
        // it, and drafts() must still include it.
        $descendants = $this->app()->pages()->index('/', drafts: true);

        $caseStudy = $descendants->first(
            static fn(Page $page): bool => $page->path() === '/projects/case-study',
        );
        self::assertNotNull($caseStudy);
        self::assertFalse($caseStudy->isDraft());

        self::assertSame(
            ['/projects', '/projects/case-study'],
            $this->paths($descendants->drafts()),
        );
        self::assertSame([], $this->paths($descendants->published()));
    }

    public function testPublishedChildrenCanBeFilteredByUserField(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('shown', ['created' => '2026-06-19', 'title' => 'Shown']);
        $this->writeEntry('hidden', [
            'created' => '2026-06-19',
            'title' => 'Hidden',
            'nav' => false,
        ]);

        $home = $this->app()->pages()->home();
        self::assertNotNull($home);

        // Both published pages are children, regardless of freeform fields.
        self::assertSame(['/hidden', '/shown'], $this->paths($home->children()));

        // Authors hide pages from a listing with the collection API + their own field.
        $nav = $home->children()->reject(
            static fn(Page $page): bool => $page->get('nav') === false,
        );
        self::assertSame(['/shown'], $this->paths($nav));
    }

    public function testTemplatesSortChildrenByStringKeyAndReadMetadataAsAttributes(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('sorted', [
            'template' => 'list',
            'created' => '2026-06-19',
            'title' => 'List',
        ]);
        $this->writeEntry('sorted/a', ['created' => '2024-03-01', 'title' => 'A']);
        $this->writeEntry('sorted/b', ['created' => '2023-01-01', 'title' => 'B', 'nav' => false]);
        $this->writeEntry('sorted/c', ['created' => '2025-01-01', 'title' => 'C', 'draft' => true]);
        // The README's own example, a freeform key read as an attribute, and
        // accessors (`draft` -> isDraft()) resolving exactly as before.
        $this->writeFile(
            'app/templates/list.twig',
            "{% for p in page.children(drafts=true).sortBy('created').reverse %}"
            . "{{ p.title }}:{{ p.nav is same as(false) ? 'off' : 'on' }}:{{ p.draft ? 'draft' : 'live' }} "
            . '{% endfor %}',
        );

        $response = $this->app()->publicSite()->respond('/sorted');

        self::assertSame('C:on:draft A:on:live B:off:live ', $response->body());
    }

    public function testTwigStillCallsParameterizedMethodsWithTheirArguments(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        // A freeform `children` key must not stand in for children().
        $this->writeEntry('list', [
            'template' => 'list',
            'created' => '2026-06-19',
            'children' => 'from-meta',
        ]);
        $this->writeEntry('list/live', ['created' => '2026-06-19']);
        $this->writeEntry('list/wip', ['created' => '2026-06-19', 'draft' => true]);
        $this->writeFile(
            'app/templates/list.twig',
            "{{ attribute(page, 'children', [true])|length }}:{{ page.children|length }}",
        );

        $response = $this->app()->publicSite()->respond('/list');

        self::assertSame('2:1', $response->body());
    }

    public function testDraftIsExcludedFromListingsButIncludableWithFlag(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('live', ['created' => '2026-06-19', 'title' => 'Live']);
        $this->writeEntry('wip', ['created' => '2026-06-19', 'title' => 'WIP', 'draft' => true]);

        $home = $this->app()->pages()->home();
        self::assertNotNull($home);

        self::assertSame(['/live'], $this->paths($home->children()));
        self::assertSame(['/live', '/wip'], $this->paths($home->children(drafts: true)));
    }

    public function testDraftsCollectionFilterPartitionsChildren(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('live', ['created' => '2026-06-19', 'title' => 'Live']);
        $this->writeEntry('wip', ['created' => '2026-06-19', 'title' => 'WIP', 'draft' => true]);

        $home = $this->app()->pages()->home();
        self::assertNotNull($home);

        $all = $home->children(drafts: true);
        self::assertSame(['/wip'], $this->paths($all->drafts()));
        self::assertSame(['/live'], $this->paths($all->published()));
    }

    public function testMissingDraftDefaultsToPublished(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('plain', ['created' => '2026-06-19', 'title' => 'Plain']);

        $plain = $this->app()->pages()->find('/plain');

        self::assertNotNull($plain);
        self::assertFalse($plain->isDraft());
    }

    public function testDraftMustBeBoolean(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('bad', ['created' => '2026-06-19', 'draft' => 'yes']);

        $this->expectException(InvalidEntryException::class);
        $this->app()->publicSite()->respond('/');
    }

    public function testChildrenAreOrderedBySort(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('alpha', ['created' => '2026-06-19', 'title' => 'Alpha', 'sort' => 30]);
        $this->writeEntry('bravo', ['created' => '2026-06-19', 'title' => 'Bravo', 'sort' => 10]);
        $this->writeEntry('charlie', [
            'created' => '2026-06-19',
            'title' => 'Charlie',
            'sort' => 20,
        ]);

        $urls = $this->paths($this->app()->pages()->home()?->children());

        // sort order wins over alphabetical path order.
        self::assertSame(['/bravo', '/charlie', '/alpha'], $urls);
    }

    public function testNegativeSortPinsAboveUnsetAndPositiveSinks(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('top', ['created' => '2026-06-19', 'sort' => -20]);
        $this->writeEntry('second', ['created' => '2026-06-19', 'sort' => -10]);
        $this->writeEntry('apple', ['created' => '2026-06-19']);
        $this->writeEntry('mango', ['created' => '2026-06-19']);
        $this->writeEntry('last', ['created' => '2026-06-19', 'sort' => 100]);

        $urls = $this->paths($this->app()->pages()->home()?->children());

        // Negatives pin to the top; unset (= 0) sit in the middle by path; positives sink.
        self::assertSame(['/top', '/second', '/apple', '/mango', '/last'], $urls);
    }

    public function testMissingSortDefaultsToZero(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('plain', ['created' => '2026-06-19', 'title' => 'Plain']);

        $plain = $this->app()->pages()->find('/plain');

        self::assertNotNull($plain);
        self::assertSame(0, $plain->sort());
    }

    public function testSortMustBeAnInteger(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('bad', ['created' => '2026-06-19', 'sort' => 'high']);

        $this->expectException(InvalidEntryException::class);
        $this->app()->publicSite()->respond('/');
    }

    public function testEntryNeedsNoRequiredFields(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('bare', ['title' => 'Bare']);

        $app = $this->app();

        self::assertSame(200, $app->publicSite()->respond('/bare')->status());

        $bare = $app->pages()->find('/bare');
        self::assertNotNull($bare);
        self::assertNull($bare->created());
        self::assertSame('bare', $bare->id());
        self::assertFalse($bare->isDraft());
    }

    public function testCreatedMustBeAStringWhenPresent(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('bad', ['created' => 123]);

        $this->expectException(InvalidEntryException::class);
        $this->app()->publicSite()->respond('/');
    }

    public function testErrorTemplateSelectionIsStatusAware(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);

        $app = $this->app();
        $site = $app->siteLoader()->load($app->pages());
        $renderer = $app->siteRenderer();

        // A 404 still renders the 404-specific template.
        $notFound = $renderer->renderError($site, 404, 'not_found', ['path' => '/missing']);
        self::assertStringContainsString('Not found: /missing', $notFound);

        // A 500 must NOT reuse the 404 template; it falls back to generic markup.
        $appError = $renderer->renderError($site, 500, 'application_error', ['path' => '/boom']);
        self::assertStringNotContainsString('Not found:', $appError);
        self::assertStringContainsString('could not be completed', $appError);
    }

    public function testIndexListsEachParentBeforeItsDescendants(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('x', ['created' => '2026-06-19', 'sort' => 1]);
        $this->writeEntry('y', ['created' => '2026-06-19', 'sort' => 2]);
        $this->writeEntry('y/child', ['created' => '2026-06-19', 'sort' => 1]);
        $this->writeEntry('y/child/deep', ['created' => '2026-06-19']);
        $this->writeEntry('y/a-sibling', ['created' => '2026-06-19', 'sort' => 2]);
        $app = $this->app();
        $site = $app->siteLoader()->load($app->pages());

        // `sort` orders siblings only; it never lifts a child above its parent.
        $tree = ['/', '/x', '/y', '/y/child', '/y/child/deep', '/y/a-sibling'];
        self::assertSame($tree, $this->paths($site->index()));
        self::assertSame(array_slice($tree, 3), $this->paths($app->pages()->find('/y')?->index()));
        // page:list reads the same order through the lightweight listing rows.
        self::assertSame(
            array_slice($tree, 1),
            array_column($app->contentIndex()->listingDescendants('/'), 'path'),
        );
    }

    public function testIndexOrdersPagesUnderGroupingDirectoriesAsSiblingsOfTheirParentPage(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('b', ['created' => '2026-06-19', 'sort' => 2]);
        // No entry at /work: its pages belong to home, ordered among home's children.
        $this->writeEntry('work/a', ['created' => '2026-06-19', 'sort' => 1]);
        $this->writeEntry('work/a/detail', ['created' => '2026-06-19']);
        $this->writeEntry('work/c', ['created' => '2026-06-19', 'sort' => 3, 'draft' => true]);
        $this->writeEntry('work/c/inner', ['created' => '2026-06-19']);
        $app = $this->app();

        self::assertSame(
            ['/work/a', '/work/a/detail', '/b'],
            $this->paths($app->pages()->index('/')),
        );
        self::assertSame(
            ['/work/a', '/work/a/detail', '/b', '/work/c', '/work/c/inner'],
            $this->paths($app->pages()->index('/', drafts: true)),
        );
        // Scoped to the grouping directory itself: its pages head their own branches.
        self::assertSame(
            ['/work/a', '/work/a/detail', '/work/c', '/work/c/inner'],
            $this->paths($app->pages()->index('/work', drafts: true)),
        );
    }

    public function testIndexTreatsUnderscoreInPathLiterally(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('foo_bar', ['created' => '2026-06-19', 'title' => 'Foo bar']);
        $this->writeEntry('foo_bar/real', ['created' => '2026-06-19', 'title' => 'Real child']);
        $this->writeEntry('fooxbar', ['created' => '2026-06-19', 'title' => 'Decoy']);
        $this->writeEntry('fooxbar/decoy', ['created' => '2026-06-19', 'title' => 'Decoy child']);

        $page = $this->app()->pages()->find('/foo_bar');
        self::assertNotNull($page);

        // "_" must be a literal, not a SQL single-char wildcard that also matches /fooxbar.
        self::assertSame(['/foo_bar/real'], $this->paths($page->index()));
    }

    public function testFindByIdResolvesIndependentOfRoute(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('deep/nested/widget', [
            'id' => 'widget-id',
            'created' => '2026-06-19',
            'title' => 'Widget',
        ]);

        $page = $this->app()->pages()->findById('widget-id');

        self::assertNotNull($page);
        self::assertSame('/deep/nested/widget', $page->path());
        self::assertSame('Widget', $page->title());
    }

    public function testFindByIdReturnsNullForUnknownId(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);

        self::assertNull($this->app()->pages()->findById('does-not-exist'));
    }

    public function testFindByIdSkipsDraftPages(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('wip', [
            'id' => 'wip-id',
            'created' => '2026-06-19',
            'draft' => true,
        ]);

        self::assertNull($this->app()->pages()->findById('wip-id'));
    }

    public function testFindByIdResolvesDraftPagesWhenAsked(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('wip', [
            'id' => 'wip-id',
            'created' => '2026-06-19',
            'draft' => true,
        ]);
        $this->writeEntry('wip/nested', [
            'id' => 'nested-id',
            'created' => '2026-06-19',
        ]);

        $pages = $this->app()->pages();

        $draft = $pages->findById('wip-id', drafts: true);
        self::assertNotNull($draft);
        self::assertSame('/wip', $draft->path());
        self::assertTrue($draft->isDraft());
        self::assertSame('/wip/nested', $pages->findById('nested-id', drafts: true)?->path());
        self::assertNull($pages->findById('nested-id'));
        self::assertNull($pages->findById('does-not-exist', drafts: true));
    }

    public function testSiteFindByIdResolvesReference(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('about', [
            'id' => 'about-id',
            'created' => '2026-06-19',
            'title' => 'About',
        ]);

        $app = $this->app();
        $site = $app->siteLoader()->load($app->pages());

        self::assertSame('/about', $site->findById('about-id')?->path());
    }

    private function app(): Application
    {
        return new Application($this->root, $this->root, [
            'app' => ['debug' => true, 'name' => 'Test Site'],
        ]);
    }

    private function appPreviewingDrafts(mixed $value): Application
    {
        return new Application(
            $this->root,
            $this->root,
            ['app' => ['debug' => true, 'name' => 'Test Site', 'preview' => ['drafts' => $value]]],
            Request::create('http://localhost/'),
        );
    }

    /**
     * An Application whose request() carries the given URI's query string —
     * respond() itself takes path/query as plain arguments (mirroring how
     * Router assembles them), but the preview check reads the query through
     * Application::request(), the same way the rest of PublicSite does.
     */
    private function appWithQuery(string $uri): Application
    {
        return new Application(
            $this->root,
            $this->root,
            [
                'app' => ['debug' => true, 'name' => 'Test Site'],
            ],
            Request::create($uri),
        );
    }

    /**
     * @return list<string>
     */
    private function paths(?PageCollection $pages): array
    {
        if ($pages === null) {
            return [];
        }

        $paths = [];

        foreach ($pages as $page) {
            $paths[] = $page->path();
        }

        return $paths;
    }

    private function indexedId(Application $app, string $path): ?string
    {
        // Force a build, then read the stored id back from the derived index.
        $app->contentIndex()->dirForPath($path);
        $pdo = new \PDO('sqlite:' . $this->root . '/runtime/index.sqlite');
        $statement = $pdo->prepare('SELECT id FROM pages WHERE path = :path');
        $statement->execute([':path' => $path]);
        $id = $statement->fetchColumn();

        return is_string($id) ? $id : null;
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function writeEntry(string $route, array $meta): void
    {
        $directory = $route === '' ? 'routes' : 'routes/' . $route;
        $json = json_encode($meta, JSON_PRETTY_PRINT);
        $this->writeFile($directory . '/+page.json', $json !== false ? $json : '{}');
    }

    /**
     * Home, a draft "projects" directory, and a "case-study" child nested under
     * it that never declares draft itself — shared by every test asserting how
     * a draft ancestor's hidden state cascades to a non-draft descendant.
     */
    private function writeDraftCascadeFixture(): void
    {
        $this->writeEntry('', ['template' => 'home', 'created' => '2026-06-19', 'title' => 'Home']);
        $this->writeEntry('projects', [
            'created' => '2026-06-19',
            'title' => 'Projects',
            'draft' => true,
        ]);
        $this->writeEntry('projects/case-study', [
            'created' => '2026-06-19',
            'title' => 'Case Study',
        ]);
    }

    private function writeTemplates(): void
    {
        $page = "<h1>{{ page.title }}</h1>\n{{ content.main|markdown }}";
        $this->writeFile('app/templates/home.twig', $page);
        $this->writeFile('app/templates/default.twig', $page);
        $this->writeFile('app/templates/404.twig', 'Not found: {{ error.path }}');
        $this->writeFile(
            'app/templates/base.twig',
            '<title>{% block title %}{{ page.title }}{% endblock %}</title>'
            . '<body>{% block content %}{{ content.main|markdown }}{% endblock %}</body>',
        );
    }

    private function writeFile(string $relativePath, string $contents): void
    {
        $path = $this->root . '/' . $relativePath;
        $directory = dirname($path);

        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }

        file_put_contents($path, $contents);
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
