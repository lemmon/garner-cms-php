<?php

declare(strict_types=1);

namespace Garner\Tests;

use Garner\Core\Application;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ApplicationPathsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/garner-app-paths-test-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/project', 0o777, true);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testPathsResolveAgainstTheProjectRootByDefault(): void
    {
        $app = $this->app([]);

        self::assertSame($this->root . '/project/storage', $app->projectPath('storage'));
        self::assertSame($this->root . '/project/routes', $app->projectPath('routes'));
    }

    public function testARelativePathResolvesAgainstTheProjectRoot(): void
    {
        $app = $this->app(['paths' => ['storage' => 'var/storage']]);

        self::assertSame($this->root . '/project/var/storage', $app->projectPath('storage'));
    }

    public function testARelativePathCanLeaveTheProject(): void
    {
        $app = $this->app(['paths' => ['storage' => '../shared/storage']]);

        $app->store()->set('key', 'value');

        self::assertFileExists($this->root . '/shared/storage/store.sqlite');
    }

    public function testAnAbsolutePathIsUsedAsIs(): void
    {
        $storage = $this->root . '/shared/storage';
        $app = $this->app(['paths' => ['storage' => $storage]]);

        self::assertSame($storage, $app->projectPath('storage'));
    }

    public function testWhatLivesUnderStorageAndRuntimeFollowsAnAbsolutePath(): void
    {
        $storage = $this->root . '/shared/storage';
        $runtime = $this->root . '/shared/runtime';
        $app = $this->app(['paths' => ['storage' => $storage, 'runtime' => $runtime]]);

        $app->store()->set('key', 'value');

        self::assertFileExists($storage . '/store.sqlite');
        self::assertSame($runtime . '/cache/data.sqlite', $app->cachePath());
        self::assertSame($runtime . '/cache/twig', $app->twigCachePath());
    }

    public function testBootResolvesASymlinkedProjectRoot(): void
    {
        // A `current -> releases/r1` docroot: `..` must count from the real
        // release, or mkdir() and fopen() disagree on where it points.
        mkdir($this->root . '/app/releases/r1/config', 0o777, true);
        file_put_contents(
            $this->root . '/app/releases/r1/config/app.php',
            "<?php return ['paths' => ['storage' => '../../shared/storage']];",
        );
        symlink('releases/r1', $this->root . '/app/current');

        $factory = require dirname(__DIR__) . '/boot/app.php';
        $app = $factory($this->root . '/app/current', dirname(__DIR__));
        $app->store()->set('key', 'value');

        self::assertSame(realpath($this->root . '/app/releases/r1'), $app->rootPath());
        self::assertFileExists($this->root . '/app/shared/storage/store.sqlite');
    }

    public function testDisplayPathIsRelativeInsideTheProjectAndAbsoluteOutside(): void
    {
        $app = $this->app([]);

        self::assertSame(
            'routes/about/+page.json',
            $app->displayPath($this->root . '/project/routes/about/+page.json'),
        );
        self::assertSame(
            $this->root . '/shared/routes/+page.json',
            $app->displayPath($this->root . '/shared/routes/+page.json'),
        );
        // A sibling directory sharing the root's name as a prefix is outside.
        self::assertSame(
            $this->root . '/project-old/routes',
            $app->displayPath($this->root . '/project-old/routes'),
        );
    }

    /**
     * @param array<string, mixed> $appConfig
     */
    private function app(array $appConfig): Application
    {
        return new Application($this->root . '/project', $this->root . '/project', [
            'app' => $appConfig,
        ]);
    }
}
