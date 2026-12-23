<?php

declare(strict_types=1);

namespace Garner\Tests;

use Garner\Cli\PageMoveCommand;
use Garner\Core\Application;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class PageMoveCommandTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/garner-page-move-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o777, true);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testMovesThePageWithEverythingBeneathItAndRebuildsTheIndex(): void
    {
        $this->writeEntry('pricing', ['id' => 'pricing-id']);
        $this->writeFile('routes/pricing/main.md', 'Prices');
        $this->writeEntry('pricing/teams', ['id' => 'teams-id', 'draft' => true]);
        $this->writeFile('routes/pricing/feed.xml/+controller.php', '<?php return fn() => null;');
        $this->writeEntry('pricing-old', ['id' => 'old-id']);
        $app = $this->app();

        $result = $this->json($app, 'pricing', 'products/pricing');

        self::assertSame(
            [
                'moved' => true,
                'dryRun' => false,
                'from' => '/pricing',
                'to' => '/products/pricing',
                'routes' => [
                    [
                        'from' => '/pricing',
                        'to' => '/products/pricing',
                        'id' => 'pricing-id',
                        'endpoint' => false,
                        'hidden' => false,
                        'wasHidden' => false,
                    ],
                    [
                        'from' => '/pricing/feed.xml',
                        'to' => '/products/pricing/feed.xml',
                        'id' => 'feed.xml',
                        'endpoint' => true,
                        'hidden' => false,
                        'wasHidden' => false,
                    ],
                    [
                        'from' => '/pricing/teams',
                        'to' => '/products/pricing/teams',
                        'id' => 'teams-id',
                        'endpoint' => false,
                        'hidden' => true,
                        'wasHidden' => true,
                    ],
                ],
                'idChange' => null,
            ],
            $result,
        );
        self::assertDirectoryDoesNotExist($this->root . '/routes/pricing');
        self::assertFileExists($this->root . '/routes/products/pricing/main.md');
        // The index is "locked", as in production: only the rebuild can show the move.
        self::assertSame('/products/pricing', $app->contentIndex()->pathForId('pricing-id'));
        self::assertSame('/pricing-old', $app->contentIndex()->pathForId('old-id'));
        self::assertNull($app->contentIndex()->dirForPath('/pricing'));
    }

    public function testDryRunReportsTheRoutesAndMovesNothing(): void
    {
        $this->writeEntry('pricing', ['id' => 'pricing-id']);
        $this->writeEntry('pricing/teams', ['id' => 'teams-id']);

        $tester = $this->move($this->app(), 'pricing', 'products/pricing', ['--dry-run' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Would move:', $tester->getDisplay());
        self::assertStringContainsString(
            '/pricing/teams -> /products/pricing/teams',
            $tester->getDisplay(),
        );
        self::assertStringNotContainsString('The id of', $tester->getDisplay());
        self::assertDirectoryExists($this->root . '/routes/pricing');
        self::assertDirectoryDoesNotExist($this->root . '/routes/products');
    }

    public function testADryRunOrRefusedMoveLeavesTheLiveIndexAlone(): void
    {
        $this->writeEntry('pricing', ['id' => 'a']);
        $this->writeEntry('secret', ['id' => 's', 'draft' => true]);
        $this->app()->contentIndex()->rebuild();
        $this->writeEntry('secret', ['id' => 's']);

        $this->move($this->app(), 'pricing', 'plans', ['--dry-run' => true]);
        $this->assertRefused('pricing', 'secret', 'already exists');

        self::assertNull($this->app()->contentIndex()->pathForId('s'));
    }

    public function testDoesNotTouchALinkedController(): void
    {
        $this->writeEntry('pricing', ['id' => 'a']);
        $shared = $this->root . '/shared.php';
        $this->writeFile('shared.php', '<?php return fn() => [];');
        touch($shared, 1_700_000_000);
        symlink($shared, $this->root . '/routes/pricing/+controller.php');

        $this->json($this->app(), 'pricing', 'plans');
        clearstatcache();

        self::assertSame(1_700_000_000, filemtime($shared));
    }

    public function testReportsAnIdTakenFromTheDirectoryNameThatChanges(): void
    {
        $this->writeEntry('pricing', ['title' => 'Pricing']);
        $app = $this->app();

        $result = $this->json($app, 'pricing', 'plans');

        self::assertSame(['from' => 'pricing', 'to' => 'plans'], $result['idChange']);
        self::assertSame('/plans', $app->contentIndex()->pathForId('plans'));
    }

    public function testRefusesANameWhoseIdAnotherPageUses(): void
    {
        $this->writeEntry('pricing', ['title' => 'Pricing']);
        $this->writeEntry('blog/plans', ['title' => 'Plans']);

        $this->assertRefused('pricing', 'plans', 'which "/blog/plans" already uses');
    }

    public function testMovesAGroupingDirectory(): void
    {
        $this->writeEntry('archive/2025', ['id' => 'a']);

        $result = $this->json($this->app(), 'archive', 'blog/archive');

        self::assertCount(1, (array) $result['routes']);
        self::assertFileExists($this->root . '/routes/blog/archive/2025/+page.json');
    }

    public function testChangesOnlyTheCaseOfARoute(): void
    {
        $this->writeEntry('Blog', ['id' => 'blog-id']);
        $app = $this->app();

        $this->json($app, 'Blog', 'blog');

        self::assertContains('blog', (array) scandir($this->root . '/routes'));
        self::assertSame('/blog', $app->contentIndex()->pathForId('blog-id'));
    }

    public function testReportsPagesThatADraftAncestorHidesOrReveals(): void
    {
        $this->writeEntry('drafts', ['id' => 'd', 'draft' => true]);
        $this->writeEntry('pricing', ['id' => 'a']);
        $this->writeEntry('pricing/teams', ['id' => 'b']);
        $app = $this->app();

        $hides = $this->move($app, 'pricing', 'drafts/group/pricing')->getDisplay();

        self::assertStringContainsString('/drafts/group/pricing becomes hidden', $hides);
        self::assertStringContainsString('/drafts/group/pricing/teams becomes hidden', $hides);
        self::assertNull($app->contentIndex()->pathForId('b'));

        $reveals = $this->move($app, 'drafts/group/pricing', 'pricing')->getDisplay();

        self::assertStringContainsString('/pricing/teams becomes public', $reveals);
        self::assertSame('/pricing/teams', $app->contentIndex()->pathForId('b'));
    }

    public function testGivesNoIdAdviceForAnEndpoint(): void
    {
        $this->writeFile('routes/feed.xml/+controller.php', '<?php return fn() => null;');

        $display = $this->move($this->app(), 'feed.xml', 'rss.xml')->getDisplay();
        $json = $this->json($this->app(), 'rss.xml', 'atom.xml');

        self::assertStringContainsString('/feed.xml -> /rss.xml', $display);
        self::assertStringNotContainsString('The id of', $display);
        self::assertNull($json['idChange']);
    }

    public function testAPageBeneathADraftHomePageStaysHidden(): void
    {
        $this->writeEntry('', ['draft' => true]);
        $this->writeEntry('pricing', ['id' => 'a']);

        $display = $this->move($this->app(), 'pricing', 'products/pricing')->getDisplay();

        self::assertStringNotContainsString('becomes', $display);
    }

    public function testAnEmptyDirectoryDoesNotBlockAMove(): void
    {
        $this->writeEntry('pricing', ['id' => 'a']);
        $this->json($this->app(), 'pricing', 'products/pricing');
        $this->json($this->app(), 'products/pricing', 'pricing');
        self::assertDirectoryExists($this->root . '/routes/products');

        $this->json($this->app(), 'pricing', 'products');

        self::assertFileExists($this->root . '/routes/products/+page.json');
    }

    public function testAFailedChangeOfCaseKeepsTheFiles(): void
    {
        $this->skipAsRoot();
        $this->writeEntry('Blog', ['id' => 'a']);
        $app = $this->app();
        $app->contentIndex()->rebuild();
        chmod($this->root . '/routes', 0o555);

        try {
            $tester = $this->move($app, 'Blog', 'blog');
        } finally {
            chmod($this->root . '/routes', 0o777);
        }

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertFileExists($this->root . '/routes/Blog/+page.json');
    }

    public function testUndoesTheMoveWhenTheIndexCannotBeRebuilt(): void
    {
        $this->skipAsRoot();
        $this->writeEntry('pricing', ['id' => 'a']);
        $app = $this->app();
        $app->contentIndex()->rebuild();
        chmod($this->root . '/runtime', 0o555);

        try {
            $tester = $this->move($app, 'pricing', 'plans');
        } finally {
            chmod($this->root . '/runtime', 0o777);
        }

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Nothing was moved', $tester->getDisplay());
        self::assertFileExists($this->root . '/routes/pricing/+page.json');
        self::assertDirectoryDoesNotExist($this->root . '/routes/plans');
        self::assertSame('/pricing', $app->contentIndex()->pathForId('a'));
    }

    public function testUndoesAMoveThatBreaksALinkFromElsewhere(): void
    {
        $this->writeFile('routes/feed/+controller.php', '<?php return fn() => [];');
        symlink('feed', $this->root . '/routes/rss');

        $tester = $this->move($this->app(), 'feed', 'atom');
        unlink($this->root . '/routes/rss');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('some routes would be lost', $tester->getDisplay());
        self::assertFileExists($this->root . '/routes/feed/+controller.php');
    }

    public function testRefusesAPageWithARelativeSymbolicLink(): void
    {
        $this->writeEntry('pricing', ['id' => 'a']);
        $this->writeFile('shared/+controller.php', '<?php return fn() => [];');
        symlink('../../shared/+controller.php', $this->root . '/routes/pricing/+controller.php');
        symlink('../../shared', $this->root . '/routes/pricing/teams');

        $this->assertRefused('pricing', 'products/pricing', 'is a relative symbolic link');
        unlink($this->root . '/routes/pricing/+controller.php');
        $this->assertRefused('pricing', 'products/pricing', 'teams" is a relative symbolic link');
        unlink($this->root . '/routes/pricing/teams');
    }

    public function testJsonSurvivesAnIdThatIsNotUtf8(): void
    {
        $this->writeFile('routes/pricing/+page.yaml', 'id: !!binary //8=');

        self::assertTrue($this->json($this->app(), 'pricing', 'plans')['moved']);
    }

    public function testForgetsCompiledTemplatesAndControllers(): void
    {
        $this->writeEntry('pricing', ['id' => 'a']);
        $this->writeFile('routes/pricing/+controller.php', '<?php return fn() => [];');
        $this->writeFile('runtime/cache/twig/ab/compiled.php', '<?php');
        $controller = $this->root . '/routes/pricing/+controller.php';
        touch($controller, 1_700_000_000);

        $this->json($this->app(), 'pricing', 'plans');

        self::assertDirectoryDoesNotExist($this->root . '/runtime/cache/twig');
        // OPcache compiles a file again when its time changes.
        self::assertGreaterThan(
            1_700_000_000,
            filemtime($this->root . '/routes/plans/+controller.php'),
        );
    }

    public function testRefusesATakenRoute(): void
    {
        $this->writeEntry('pricing', ['id' => 'a']);
        $this->writeEntry('products', ['id' => 'b']);
        $this->writeEntry('group/child', ['id' => 'c']);

        $this->assertRefused('pricing', 'products', 'full new route: "/products/pricing"');
        $this->assertRefused('pricing', 'group', 'routes/group" already exists');
    }

    public function testRefusesRoutesThatCannotMove(): void
    {
        $this->writeEntry('', ['title' => 'Home']);
        $this->writeEntry('pricing', ['id' => 'a']);

        $this->assertRefused('/', 'start', 'home page');
        $this->assertRefused('missing', 'plans', 'No page exists at "/missing".');
        $this->assertRefused('pricing', 'pricing/', 'already at that route');
        $this->assertRefused('pricing', 'pricing/plans', 'inside itself');
        $this->assertRefused('pricing', '../plans', 'Invalid new route');
        $this->assertRefused('pricing', '/', 'Invalid new route');
    }

    private function skipAsRoot(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Root ignores directory permissions.');
        }
    }

    private function assertRefused(string $from, string $to, string $message): void
    {
        $tester = $this->move($this->app(), $from, $to, ['--json' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        $decoded = json_decode($tester->getDisplay(), true);
        self::assertIsArray($decoded);
        self::assertIsString($decoded['error']);
        self::assertStringContainsString($message, $decoded['error']);
        self::assertFileExists($this->root . '/routes/pricing/+page.json');
    }

    /**
     * @return array<array-key, mixed>
     */
    private function json(Application $app, string $from, string $to): array
    {
        $tester = $this->move($app, $from, $to, ['--json' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $decoded = json_decode($tester->getDisplay(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param array<string, bool> $options
     */
    private function move(
        Application $app,
        string $from,
        string $to,
        array $options = [],
    ): CommandTester {
        $tester = new CommandTester(new PageMoveCommand($app));
        $tester->execute(['from' => $from, 'to' => $to, ...$options]);

        return $tester;
    }

    private function app(): Application
    {
        return new Application($this->root, $this->root, [
            'app' => ['debug' => false, 'name' => 'Test Site', 'index' => ['mode' => 'locked']],
        ]);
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

    private function writeFile(string $relativePath, string $contents): void
    {
        $path = $this->root . '/' . $relativePath;
        $directory = dirname($path);

        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }

        file_put_contents($path, $contents);
    }
}
