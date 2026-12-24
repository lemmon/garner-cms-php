<?php

declare(strict_types=1);

namespace Garner\Tests;

use Garner\Cli\ServeCommand;
use Garner\Core\Application;
use Garner\Core\MutesWarnings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class ServeCommandTest extends TestCase
{
    use MutesWarnings;

    private string $root;

    /** @var list<string>|null */
    private ?array $launched = null;

    protected function setUp(): void
    {
        $root = sys_get_temp_dir() . '/garner-serve-' . bin2hex(random_bytes(6));
        mkdir($root . '/public', 0o777, true);
        $this->root = (string) realpath($root);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testServesThePublicDirectoryOnTheConfiguredPort(): void
    {
        $port = $this->freePort();
        $tester = $this->serve(['server' => ['port' => $port]]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('http://localhost:' . $port, $tester->getDisplay());
        self::assertStringNotContainsString('in use', $tester->getDisplay());
        self::assertSame(
            [
                PHP_BINARY,
                '-S',
                'localhost:' . $port,
                '-t',
                $this->root . '/public',
                dirname(__DIR__) . '/boot/server.php',
            ],
            $this->launched,
        );
    }

    #[DataProvider('loopbackAddresses')]
    public function testMovesToAnotherPortWhenTheConfiguredOneIsTaken(string $address): void
    {
        [$server, $port] = $this->occupyPort($address);
        $tester = $this->serve(['server' => ['port' => $port]]);
        fclose($server);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(1, preg_match(
            '/Port ' . $port . ' is in use, using (\d+) instead\./',
            $tester->getDisplay(),
            $matches,
        ));
        self::assertGreaterThan($port, (int) $matches[1]);
        self::assertContains('localhost:' . $matches[1], $this->launched ?? []);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function loopbackAddresses(): iterable
    {
        yield 'IPv4' => ['127.0.0.1'];
        yield 'IPv6' => ['[::1]'];
    }

    public function testBareHostListensOnEveryInterface(): void
    {
        $port = $this->freePort();
        $tester = $this->serve(['server' => ['port' => $port]], ['--host' => null]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame("0.0.0.0:{$port}", $this->launched[2] ?? null);
        self::assertStringContainsString("Serving http://localhost:{$port}", $tester->getDisplay());
        self::assertMatchesRegularExpression(
            "~On your network: http://[\\d.]+:{$port}|this machine's address~",
            $tester->getDisplay(),
        );
    }

    #[DataProvider('hostAddresses')]
    public function testHostAddressListensOnlyOnThatAddress(string $option, string $host): void
    {
        $port = $this->freePort();
        $tester = $this->serve(['server' => ['port' => $port]], ['--host' => $option]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame("{$host}:{$port}", $this->launched[2] ?? null);
        self::assertStringContainsString("Serving http://{$host}:{$port}", $tester->getDisplay());
        self::assertStringNotContainsString('On your network', $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function hostAddresses(): iterable
    {
        yield 'IPv4' => ['127.0.0.1', '127.0.0.1'];
        yield 'IPv6' => ['::1', '[::1]'];
        yield 'IPv6 in brackets' => ['[::1]', '[::1]'];
    }

    public function testWarnsThatDraftsAreVisibleOnTheNetwork(): void
    {
        $tester = $this->serve(['server' => ['port' => $this->freePort()]], [
            '--host' => null,
            '--preview-drafts' => true,
        ]);

        self::assertStringContainsString(
            'Draft pages are served without a preview link, to anyone on your network.',
            $tester->getDisplay(),
        );
    }

    /**
     * Listening on every interface makes PHP report the bind address as the
     * server name, which isn't a local host, so the server has to say it is
     * the development server or every request would run as production.
     */
    #[RequiresPhpExtension('pcntl')]
    public function testHostKeepsTheDevelopmentEnvironment(): void
    {
        $this->writeFile('app/templates/default.twig', '');
        $this->writeFile('routes/env/+controller.php', <<<'PHP'
            <?php

            use Garner\Content\Page;
            use Garner\Content\Site;
            use Garner\Core\Application;
            use Garner\Render\RenderedResponse;

            return static fn(?Page $page, Site $site, Application $app): RenderedResponse
                => RenderedResponse::json([
                    'environment' => $app->config('app.environment'),
                    'debug' => $app->config('app.debug'),
                ]);
            PHP);

        $port = $this->freePort();
        $log = $this->root . '/server.log';
        $process = $this->startServer(
            $port,
            ['--host'],
            [
                ['file', '/dev/null', 'r'],
                ['file', $log,        'a'],
                ['file', $log,        'a'],
            ],
            $pipes,
        );
        $url = "http://127.0.0.1:{$port}/env";

        try {
            self::assertTrue(
                $this->waitFor(
                    fn(): bool => $this->muted(static fn() => file_get_contents($url)) !== false,
                ),
                'Server did not start: ' . file_get_contents($log),
            );
            self::assertSame(
                ['environment' => 'development', 'debug' => true],
                json_decode((string) file_get_contents($url), true),
            );
        } finally {
            proc_terminate($process, SIGKILL);
            proc_close($process);
        }
    }

    public function testStrictPortFailsWhenTaken(): void
    {
        [$server, $port] = $this->occupyPort('127.0.0.1');
        $tester = $this->serve(['server' => ['port' => $port, 'strict_port' => true]]);
        fclose($server);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString("Port {$port} is in use.", $tester->getDisplay());
        self::assertNull($this->launched);
    }

    public function testStrictPortReadsAFalseStringFromTheEnvironmentAsFalse(): void
    {
        [$server, $port] = $this->occupyPort('127.0.0.1');
        $tester = $this->serve(['server' => ['port' => $port, 'strict_port' => 'false']]);
        fclose($server);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertNotNull($this->launched);
    }

    /**
     * The port comes from .env.development and is taken, so the command names it
     * in its error instead of starting a server.
     *
     * @param list<string> $arguments
     */
    #[DataProvider('serveInvocations')]
    public function testReadsTheDevelopmentEnvironmentHoweverItIsInvoked(array $arguments): void
    {
        [$server, $port] = $this->occupyPort('127.0.0.1');
        $this->writeFile('.env', "SITE_PORT=invalid\n");
        $this->writeFile('.env.development', "SITE_PORT={$port}\n");
        $this->writeFile(
            'config/app.php',
            "<?php return ['server' => ['port' => \$_ENV['SITE_PORT'], 'strict_port' => true]];",
        );

        $environment = getenv();
        unset($environment['APP_ENV'], $environment['GARNER_PROJECT_ROOT']);
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/garner', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            $environment,
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        proc_close($process);
        fclose($server);

        self::assertStringContainsString("Port {$port} is in use.", (string) $output);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function serveInvocations(): iterable
    {
        yield 'plain' => [['serve']];
        yield 'option first' => [['-n', 'serve']];
        yield 'abbreviated' => [['ser']];
    }

    public function testPortOptionOverridesConfigAndIsStrict(): void
    {
        [$server, $port] = $this->occupyPort('127.0.0.1');
        $tester = $this->serve(['server' => ['port' => $this->freePort()]], [
            '--port' => (string) $port,
        ]);
        fclose($server);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString("Port {$port} is in use.", $tester->getDisplay());
        self::assertNull($this->launched);
    }

    #[DataProvider('invalidPorts')]
    public function testRejectsAnInvalidPort(string $port): void
    {
        $tester = $this->serve([], ['--port' => $port]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Invalid --port', $tester->getDisplay());
        self::assertNull($this->launched);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidPorts(): iterable
    {
        yield 'not a number' => ['http'];
        yield 'zero' => ['0'];
        yield 'too large' => ['65536'];
    }

    public function testRejectsAnInvalidConfiguredPort(): void
    {
        $tester = $this->serve(['server' => ['port' => 'http']]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Invalid app.server.port', $tester->getDisplay());
    }

    public function testFailsWithoutAPublicDirectory(): void
    {
        $tester = $this->serve(['paths' => ['public' => 'missing']]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('does not exist', $tester->getDisplay());
        self::assertNull($this->launched);
    }

    /**
     * The real command end to end: a public directory the router can't infer the
     * root from, set only for development; a `.env` that must not turn the server
     * into a production one; and a SIGTERM that must take the server down with it.
     */
    #[RequiresPhpExtension('pcntl')]
    public function testRunsTheSiteAndStopsOnSigterm(): void
    {
        $this->writeFile('web/html/style.css', 'body{}');
        $this->writeFile('app/templates/default.twig', '');
        $this->writeFile('routes/+page.json', '{}');
        $this->writeFile('.env', "SITE_LABEL=from-dotenv\n");
        $this->writeFile('.env.development', "SITE_WEB_ROOT=web/html\n");
        $this->writeFile(
            'config/app.php',
            "<?php return ['paths' => ['public' => \$_ENV['SITE_WEB_ROOT'] ?? 'public'], 'label' => \$_ENV['SITE_LABEL'] ?? null];",
        );
        $this->writeFile('routes/env/+controller.php', <<<'PHP'
            <?php

            use Garner\Content\Page;
            use Garner\Content\Site;
            use Garner\Core\Application;
            use Garner\Render\RenderedResponse;

            return static fn(?Page $page, Site $site, Application $app): RenderedResponse
                => RenderedResponse::json([
                    'root' => $app->rootPath(),
                    'environment' => $app->config('app.environment'),
                    'label' => $app->config('app.label'),
                ]);
            PHP);

        $port = $this->freePort();
        $log = $this->root . '/server.log';
        $process = $this->startServer(
            $port,
            [],
            [
                ['file', '/dev/null', 'r'],
                ['file', $log,        'a'],
                ['file', $log,        'a'],
            ],
            $pipes,
        );

        try {
            self::assertTrue(
                $this->waitFor(fn(): bool => $this->isListening($port)),
                'Server did not start: ' . file_get_contents($log),
            );

            $url = 'http://localhost:' . $port;
            self::assertSame('body{}', file_get_contents($url . '/style.css'));
            self::assertStringContainsString(
                ' 404 ',
                get_headers($url . '/Style.css')[0] ?? '',
                'A wrong-case file must 404, as it does on Linux',
            );
            self::assertSame(
                ['root' => $this->root, 'environment' => 'development', 'label' => 'from-dotenv'],
                json_decode((string) file_get_contents($url . '/env'), true),
            );

            proc_terminate($process, SIGTERM);

            self::assertTrue(
                $this->waitFor(fn(): bool => !$this->isListening($port)),
                'Server kept running after SIGTERM',
            );
        } finally {
            proc_terminate($process, SIGKILL);
            proc_close($process);
        }
    }

    /**
     * The option has to reach the server process and win over the site's own
     * config there, or the startup message would be wrong.
     */
    #[RequiresPhpExtension('pcntl')]
    public function testPreviewDraftsOptionServesDrafts(): void
    {
        $this->writeFile('config/app.php', "<?php return ['preview' => ['drafts' => false]];");
        $this->writeFile('app/templates/default.twig', 'Draft: {{ page.title }}');
        $this->writeFile('routes/wip/+page.json', '{"title": "WIP", "draft": true}');

        $port = $this->freePort();
        $log = $this->root . '/server.log';
        $process = $this->startServer(
            $port,
            ['--preview-drafts'],
            [
                ['file', '/dev/null', 'r'],
                ['file', $log,        'a'],
                ['file', $log,        'a'],
            ],
            $pipes,
        );

        try {
            self::assertTrue($this->waitFor(fn(): bool => $this->isListening($port)));
            self::assertSame('Draft: WIP', file_get_contents("http://localhost:{$port}/wip"));
            self::assertStringContainsString(
                'Draft pages are served without a preview link.',
                (string) file_get_contents($log),
            );
        } finally {
            proc_terminate($process, SIGKILL);
            proc_close($process);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testOpenOptionOpensTheBrowserOnceTheServerAnswers(): void
    {
        $opened = $this->fakeBrowser();
        $port = $this->freePort();
        $log = $this->root . '/server.log';
        $process = $this->startServer(
            $port,
            ['--open'],
            [
                ['file', '/dev/null', 'r'],
                ['file', $log,        'a'],
                ['file', $log,        'a'],
            ],
            $pipes,
        );

        try {
            self::assertTrue(
                $this->waitFor(static fn(): bool => is_file($opened)),
                'Browser was not opened: ' . file_get_contents($log),
            );
            self::assertSame("http://localhost:{$port}\n", file_get_contents($opened));
            self::assertTrue($this->isListening($port));
            // Not a terminal, so no keyboard shortcut to advertise.
            self::assertStringNotContainsString('o + Enter', (string) file_get_contents($log));
        } finally {
            proc_terminate($process, SIGKILL);
            proc_close($process);
        }
    }

    /**
     * xdg-open can stay alive as long as the browser does. Whoever captures the
     * server's output must still see it end when the server stops.
     */
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testARunningBrowserDoesNotHoldTheServerOutputOpen(): void
    {
        $opened = $this->fakeBrowser('sleep 8');
        $port = $this->freePort();
        $process = $this->startServer(
            $port,
            ['--open'],
            [
                ['file', '/dev/null', 'r'],
                ['pipe', 'w'],
                ['pipe', 'w'],
            ],
            $pipes,
        );

        try {
            self::assertTrue($this->waitFor(static fn(): bool => is_file($opened)));

            $stopped = microtime(true);
            proc_terminate($process, SIGTERM);
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);

            self::assertLessThan(5.0, microtime(true) - $stopped);
        } finally {
            proc_terminate($process, SIGKILL);
            proc_close($process);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testTypingOAndEnterInATerminalOpensTheBrowser(): void
    {
        $opened = $this->fakeBrowser();
        $port = $this->freePort();
        $process = $this->startServer($port, [], [['pty'], ['pty'], ['pty']], $pipes);

        try {
            self::assertTrue($this->waitFor(fn(): bool => $this->isListening($port)));
            self::assertStringContainsString('o + Enter to open', (string) fgets($pipes[1]));

            fwrite($pipes[0], "x\n");
            fwrite($pipes[0], "o\n");
            self::assertTrue($this->waitFor(static fn(): bool => is_file($opened)));

            fwrite($pipes[0], "O\n");
            $line = "http://localhost:{$port}\n";
            self::assertTrue(
                $this->waitFor(static fn(): bool => file_get_contents($opened) === $line . $line),
                'Expected exactly two openings, got: ' . file_get_contents($opened),
            );
        } finally {
            proc_terminate($process, SIGKILL);
            proc_close($process);
        }
    }

    /**
     * Shadows the OS commands Browser runs with a script that records the URL.
     *
     * @return string The file the URLs are appended to.
     */
    private function fakeBrowser(string $then = ''): string
    {
        $log = $this->root . '/opened.log';

        foreach (['open', 'xdg-open'] as $name) {
            $this->writeFile('bin/' . $name, "#!/bin/sh\necho \"\$1\" >> '{$log}'\n{$then}\n");
            chmod($this->root . '/bin/' . $name, 0o755);
        }

        return $log;
    }

    /**
     * Runs the real `bin/garner serve` in the test site, free of the variables
     * that would change what it serves.
     *
     * @param list<string> $arguments
     * @param list<list<string>> $descriptors
     * @param array<int, resource>|null $pipes
     * @param-out array<int, resource> $pipes
     * @return resource
     */
    private function startServer(int $port, array $arguments, array $descriptors, ?array &$pipes)
    {
        $environment = getenv();
        unset(
            $environment['APP_ENV'],
            $environment['APP_DEBUG'],
            $environment['GARNER_PROJECT_ROOT'],
            $environment['PHP_CLI_SERVER_WORKERS'],
        );
        $environment['PATH'] = $this->root . '/bin:' . ($environment['PATH'] ?? '/usr/bin:/bin');

        $process = proc_open(
            [
                PHP_BINARY,
                dirname(__DIR__) . '/bin/garner',
                'serve',
                '--port',
                (string) $port,
                ...$arguments,
            ],
            $descriptors,
            $pipes,
            $this->root,
            $environment,
        );
        self::assertIsResource($process);

        return $process;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, string|bool|null> $input
     */
    private function serve(array $config, array $input = []): CommandTester
    {
        $app = new Application(dirname(__DIR__), $this->root, ['app' => $config]);
        $tester = new CommandTester(new ServeCommand($app, function (array $command): int {
            $this->launched = $command;

            return Command::SUCCESS;
        }));
        $tester->execute($input);

        return $tester;
    }

    /**
     * @return array{resource, int}
     */
    private function occupyPort(string $address): array
    {
        $server = $this->muted(static fn() => stream_socket_server('tcp://' . $address . ':0'));

        if ($server === false) {
            self::markTestSkipped($address . ' is not available');
        }

        $name = (string) stream_socket_get_name($server, false);

        return [$server, (int) substr($name, (int) strrpos($name, ':') + 1)];
    }

    private function freePort(): int
    {
        [$server, $port] = $this->occupyPort('127.0.0.1');
        fclose($server);

        return $port;
    }

    private function isListening(int $port): bool
    {
        $socket = $this->muted(static fn() => stream_socket_client(
            'tcp://localhost:' . $port,
            timeout: 1.0,
        ));

        if ($socket === false) {
            return false;
        }

        fclose($socket);

        return true;
    }

    /**
     * @param callable(): bool $condition
     */
    private function waitFor(callable $condition): bool
    {
        $deadline = microtime(true) + 10;

        while (microtime(true) < $deadline) {
            if ($condition()) {
                return true;
            }

            usleep(20_000);
        }

        return false;
    }

    private function writeFile(string $relativePath, string $contents): void
    {
        new Filesystem()->dumpFile($this->root . '/' . $relativePath, $contents);
    }
}
