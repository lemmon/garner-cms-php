<?php

declare(strict_types=1);

namespace Garner\Testing;

use Garner\Core\Application;
use Garner\Core\Request;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Boots a site's real Application for its tests: the project's own routes/,
 * app/, config/ and .env, through the same boot file as a live request.
 *
 * What a test writes stays out of the project. storage/ and runtime/ point at
 * a temporary directory, new for each factory and removed when the process
 * ends, so a test never sees the site's real sessions and store, or another
 * test's. The one exception is public/media/, where rendering a page
 * publishes its images as usual.
 *
 * Works with any test framework; nothing here depends on PHPUnit.
 */
final class AppFactory
{
    /**
     * `MAILER_DSN` is Symfony Mailer's variable; its null transport sends nothing.
     */
    private const array ENV = [
        'APP_ENV' => 'test',
        'MAILER_DSN' => 'null://null',
    ];

    /**
     * @var list<string>
     */
    private static array $temporary = [];

    /**
     * @param array<string, mixed> $config
     */
    private function __construct(
        private readonly string $corePath,
        private readonly string $projectPath,
        private readonly array $config,
    ) {}

    /**
     * A factory for the site at $projectPath.
     *
     * $config is merged over the site's own, keyed like the config directory:
     * `['app' => ['url' => 'https://example.test']]`; a list replaces the
     * site's whole list, and `[]` empties a list or section. $env sets environment
     * variables before the config files read them, winning over .env and the
     * shell. They stay set for the rest of the process. By default `APP_ENV`
     * is `test` (so `.env.local` is skipped and `.env.test` is read) and
     * `MAILER_DSN` is `null://null`. A site that reads its mail settings from
     * another variable has to switch that one off itself, through $env: a
     * value assigned to `$_ENV` beforehand gives way to the one in .env.
     *
     * @param array<string, mixed> $config
     * @param array<string, string> $env
     */
    public static function forProject(
        string $projectPath,
        array $config = [],
        array $env = [],
    ): self {
        if (!is_dir($projectPath)) {
            throw new RuntimeException(sprintf('Project directory "%s" not found', $projectPath));
        }

        self::setEnv([...self::ENV, ...$env]);

        $corePath = dirname(__DIR__, 2);
        /** @var callable(string, string): Application $boot */
        $boot = require $corePath . '/boot/app.php';
        $app = $boot($projectPath, $corePath);

        // Isolation goes in after the overrides, so emptying a section can't
        // bring back the project's own storage/. The second pass of $config
        // only puts back a location the test names itself.
        return new self(
            $corePath,
            $app->rootPath(),
            array_replace_recursive(
                self::override($app->config()->all(), $config),
                self::isolation(self::temporaryDirectory()),
                $config,
            ),
        );
    }

    /**
     * A new Application, answering $request when given. Like PHP itself, use
     * one per request: an Application remembers its session and site URL.
     * All of a factory's applications share the same storage, so
     * `$apps->create()->store()` reads what an earlier request stored.
     */
    public function create(?Request $request = null): Application
    {
        return new Application(
            corePath: $this->corePath,
            projectRootPath: $this->projectPath,
            config: $this->config,
            request: $request ?? Request::create('http://localhost/'),
        );
    }

    /**
     * Set $values, after removing what Dotenv has put in the environment. A
     * test bootstrap may have loaded .env already, with .env.local and its real
     * keys; without those, the boot file reads the files again for `test`.
     *
     * @param array<string, string> $values
     */
    private static function setEnv(array $values): void
    {
        $loaded = $_SERVER['SYMFONY_DOTENV_VARS'] ?? $_ENV['SYMFONY_DOTENV_VARS'] ?? null;

        foreach (is_string($loaded) && $loaded !== '' ? explode(',', $loaded) : [] as $name) {
            // Another value here is one the bootstrap set with putenv() itself.
            if (getenv($name) === ($_ENV[$name] ?? null)) {
                putenv($name);
            }

            unset($_ENV[$name], $_SERVER[$name]);
        }

        unset($_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);

        foreach ($values as $name => $value) {
            putenv($name . '=' . $value);
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }

    /**
     * $config with $overrides merged in by key. A list replaces the whole
     * value, so a test can shorten one, or empty any section with `[]`.
     *
     * @template TKey of array-key
     * @param array<TKey, mixed> $config
     * @param array<TKey, mixed> $overrides
     * @return array<TKey, mixed>
     */
    private static function override(array $config, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            $current = $config[$key] ?? null;
            $merge =
                is_array($value)
                && is_array($current)
                && !array_is_list($current)
                && !array_is_list($value);

            $config[$key] = $merge ? self::override($current, $value) : $value;
        }

        return $config;
    }

    /**
     * Config that keeps writes in $directory. The null entries undo a site's
     * own location or backend for the same data, which would win over the
     * directories otherwise.
     *
     * @return array<string, mixed>
     */
    private static function isolation(string $directory): array
    {
        return [
            'app' => [
                'paths' => [
                    'runtime' => $directory . '/runtime',
                    'storage' => $directory . '/storage',
                ],
                'session' => ['store' => null, 'path' => null],
                'store' => ['path' => null],
                'cache' => ['path' => null],
                'twig' => ['cache' => null],
            ],
        ];
    }

    private static function temporaryDirectory(): string
    {
        if (self::$temporary === []) {
            register_shutdown_function(static function (): void {
                new Filesystem()->remove(self::$temporary);
            });
        }

        $directory = sys_get_temp_dir() . '/garner-testing-' . bin2hex(random_bytes(8));
        new Filesystem()->mkdir([$directory . '/runtime', $directory . '/storage'], 0o700);

        return self::$temporary[] = $directory;
    }
}
