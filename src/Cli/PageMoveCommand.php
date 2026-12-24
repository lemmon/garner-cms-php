<?php

declare(strict_types=1);

namespace Garner\Cli;

use FilesystemIterator;
use Garner\Content\ContentIndex;
use Garner\Content\EntryFile;
use Garner\Content\FormatParser;
use Garner\Content\PageMeta;
use Garner\Content\RoutePath;
use Garner\Core\Application;
use Garner\Core\MutesWarnings;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

/**
 * Moves a route directory, with everything beneath it, to a new route and
 * rebuilds the index. The move is checked first and undone if it can't be
 * finished, so a failed one leaves every page where it was.
 *
 * @phpstan-type RouteRow array{path: string, id: string, draft: bool, hidden: bool, endpoint: bool}
 * @phpstan-type MovedRoute array{from: string, to: string, id: string, endpoint: bool, hidden: bool, wasHidden: bool}
 * @phpstan-type IdChange array{from: string, to: string}
 */
#[AsCommand(name: 'page:move', description: 'Move a page and everything beneath it to a new route')]
final class PageMoveCommand extends Command
{
    use MutesWarnings;
    use FindsPageEntry;
    use WritesCliError;

    public function __construct(
        private readonly Application $app,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('from', InputArgument::REQUIRED, 'Current route path, e.g. pricing');
        $this->addArgument(
            'to',
            InputArgument::REQUIRED,
            'Full new route path, e.g. products/pricing',
        );
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would move');
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Output as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = $input->getOption('json') === true;
        $dryRun = $input->getOption('dry-run') === true;
        $from = $this->route($input->getArgument('from'));
        $to = $this->route($input->getArgument('to'));

        try {
            $this->assertMovable($from, $to);
            $rows = $this->currentRoutes();

            $routes = $this->plan($from, $to, $rows);

            if ($routes === []) {
                throw new RuntimeException($this->noPageMessage(
                    $this->app->projectPath('routes'),
                    $from,
                ));
            }

            $this->assertNoRelativeLinks($from);
            $this->assertFree($from, $to);
            $idChange = $this->idChange($from, $to, $rows);

            // The moved directory's own route sorts before those beneath it.
            if ($idChange !== null) {
                $routes[0]['id'] = $idChange['to'];

                // Endpoints can't be referenced by id, so theirs doesn't matter.
                $idChange = $routes[0]['endpoint'] ? null : $idChange;
            }

            if (!$dryRun) {
                $this->move($from, $to, count($rows));
            }
        } catch (RuntimeException $exception) {
            return $this->fail($output, $json, $exception->getMessage());
        }

        return $this->report($output, $json, $dryRun, $from, $to, $routes, $idChange);
    }

    /**
     * The routes as they are on disk, read through a temporary index: a dry run
     * or a refused move must not put other pending edits live, which refreshing
     * the site's own index would do.
     *
     * @return list<RouteRow>
     */
    private function currentRoutes(): array
    {
        $files = new Filesystem();
        // Its own directory, because the index lists drafts and /tmp is shared.
        $directory = sys_get_temp_dir() . '/garner-move-' . bin2hex(random_bytes(8));
        $files->mkdir($directory, 0o700);

        try {
            $index = new ContentIndex(
                $this->app->projectPath('routes'),
                $directory . '/index.sqlite',
                'locked',
            );
            $index->rebuild();

            return $index->routes();
        } finally {
            // Windows won't delete the file while the index has it open.
            unset($index);
            $files->remove($directory);
        }
    }

    /**
     * The routes that change, in path order, with whether each is hidden before
     * and after: a page beneath a draft is hidden too, so a move can hide or
     * publish pages.
     *
     * @param list<RouteRow> $rows
     * @return list<MovedRoute>
     */
    private function plan(string $from, string $to, array $rows): array
    {
        $routes = [];
        $hidden = [];

        foreach ($rows as $row) {
            if ($row['endpoint']) {
                continue;
            }

            $hidden[$row['path']] = $row['hidden'];
        }

        foreach ($rows as $row) {
            if ($row['path'] !== $from && !str_starts_with($row['path'], $from . '/')) {
                continue;
            }

            $path = $to . substr($row['path'], strlen($from));
            $isHidden = $row['draft'] || $this->isBeneathHidden($path, $hidden);

            // A page sorts before the ones beneath it, which look it up here.
            if (!$row['endpoint']) {
                $hidden[$path] = $isHidden;
            }

            $routes[] = [
                'from' => $row['path'],
                'to' => $path,
                'id' => $row['id'],
                'endpoint' => $row['endpoint'],
                'hidden' => $isHidden,
                'wasHidden' => $row['hidden'],
            ];
        }

        return $routes;
    }

    /**
     * Whether the nearest page above a route is hidden.
     *
     * @param array<string, bool> $hidden Pages by route.
     */
    private function isBeneathHidden(string $path, array $hidden): bool
    {
        do {
            // Not dirname(), which gives a backslash for a top route on Windows.
            $path = RoutePath::normalize(substr($path, 0, (int) strrpos($path, '/')));

            if (array_key_exists($path, $hidden)) {
                return $hidden[$path];
            }
        } while ($path !== '/');

        return false;
    }

    private function route(mixed $argument): string
    {
        return RoutePath::normalize(is_string($argument) ? $argument : '');
    }

    private function directory(string $route): string
    {
        return $this->app->projectPath('routes') . $route;
    }

    private function assertMovable(string $from, string $to): void
    {
        if ($from === '/') {
            throw new RuntimeException('The home page can\'t be moved.');
        }

        // The same segments page:create accepts.
        if (preg_match('#^(/(?![.+])[A-Za-z0-9._-]+)+$#D', $to) !== 1) {
            throw new RuntimeException('Invalid new route. Use segments like "blog/hello".');
        }

        if ($to === $from) {
            throw new RuntimeException(sprintf('"%s" is already at that route.', $from));
        }

        if (str_starts_with($to, $from . '/')) {
            throw new RuntimeException(sprintf('"%s" can\'t be moved inside itself.', $from));
        }
    }

    /**
     * A relative link can point at nothing once its directory moves, and a page
     * that loses its entry file or controller that way could go public.
     */
    private function assertNoRelativeLinks(string $from): void
    {
        $directory = $this->directory($from);
        $paths = [$directory];

        foreach ($this->filesIn($directory) as $file) {
            $paths[] = $file->getPathname();
        }

        foreach ($paths as $path) {
            if (!is_link($path) || new Filesystem()->isAbsolutePath((string) readlink($path))) {
                continue;
            }

            throw new RuntimeException(sprintf(
                '"%s" is a relative symbolic link, which the move could break. Move it by hand.',
                $this->app->displayPath($path),
            ));
        }
    }

    /**
     * Files and linked directories beneath a directory; links aren't followed.
     *
     * @return iterable<SplFileInfo>
     */
    private function filesIn(string $directory): iterable
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $directory,
            FilesystemIterator::SKIP_DOTS,
        ));

        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo) {
                continue;
            }

            yield $file;
        }
    }

    /**
     * The new directory must not exist, not even as a plain grouping directory:
     * merging two directories could overwrite files. The exceptions are an empty
     * one, which an earlier move can leave behind and Git doesn't keep, and a
     * change of case on a case-insensitive filesystem, where the "existing"
     * directory is the one being moved.
     */
    private function assertFree(string $from, string $to): void
    {
        $parent = $this->app->projectPath('routes');

        // On such a filesystem "Products/pricing" lands in an existing
        // "products", so the route would differ from the one reported.
        foreach (array_slice(explode('/', $to), 1, -1) as $segment) {
            if (!is_dir($parent . '/' . $segment)) {
                break;
            }

            if (!in_array($segment, (array) scandir($parent), true)) {
                throw new RuntimeException(sprintf(
                    'A directory named like "%s" already exists in a different case. Use its spelling.',
                    $segment,
                ));
            }

            $parent .= '/' . $segment;
        }

        $target = $this->directory($to);

        if (
            !file_exists($target)
            || $this->isEmptyDirectory($target)
            || $this->isCaseChange($from, $to)
        ) {
            return;
        }

        if (EntryFile::find($target) !== null || EntryFile::hasEndpointFiles($target)) {
            throw new RuntimeException(sprintf(
                'A page already exists at "%s". To move beneath it, give the full new route: "%s".',
                $to,
                $to . '/' . basename($from),
            ));
        }

        throw new RuntimeException(sprintf(
            '"%s" already exists.',
            $this->app->displayPath($target),
        ));
    }

    private function isEmptyDirectory(string $path): bool
    {
        return !is_link($path) && is_dir($path) && scandir($path) === ['.', '..'];
    }

    private function isCaseChange(string $from, string $to): bool
    {
        return (
            strcasecmp($from, $to) === 0
            && file_exists($this->directory($to))
            && fileinode($this->directory($from)) === fileinode($this->directory($to))
        );
    }

    /**
     * A page without its own `id` takes the directory's name, so renaming the
     * directory changes it. Only the moved directory can be affected: the ones
     * beneath it keep their names.
     *
     * @param list<RouteRow> $rows
     * @return IdChange|null
     */
    private function idChange(string $from, string $to, array $rows): ?array
    {
        $owners = array_column($rows, 'path', 'id');
        $old = array_search($from, $owners, true);

        // A grouping directory has no id.
        if ($old === false) {
            return null;
        }

        $old = (string) $old;
        $entry = EntryFile::find($this->directory($from));
        $meta = $entry === null ? [] : FormatParser::parse($entry);
        $new = PageMeta::resolveId(
            is_array($meta) ? $meta : [],
            $this->directory($to),
            root: false,
        );

        if ($new === $old) {
            return null;
        }

        if (array_key_exists($new, $owners)) {
            throw new RuntimeException(sprintf(
                '"%s" has no id of its own, so it would take "%s" from its new directory name,'
                . ' which "%s" already uses. %s',
                $from,
                $new,
                $owners[$new],
                $entry === null
                    ? 'Choose another name.'
                    : sprintf('Set "id" in its %s first.', basename($entry)),
            ));
        }

        return ['from' => $old, 'to' => $new];
    }

    /**
     * PHP's own rename(), not Symfony's: when a directory can't be renamed that
     * one copies it and deletes the source, which after a failed change of case
     * is the same directory.
     */
    private function move(string $from, string $to, int $routeCount): void
    {
        $source = $this->directory($from);
        $target = $this->directory($to);
        new Filesystem()->mkdir(dirname($target));

        if ($this->isEmptyDirectory($target)) {
            $this->muted(static fn(): bool => rmdir($target));
        }

        if (!$this->muted(static fn(): bool => rename($source, $target))) {
            throw new RuntimeException(sprintf('Unable to move "%s" to "%s".', $from, $to));
        }

        $index = $this->app->contentIndex();

        try {
            $this->forgetCompiledCode($target);
            $count = $index->rebuild()['count'];
        } catch (Throwable $exception) {
            $this->undo($source, $target, $exception->getMessage());

            throw new RuntimeException(
                sprintf('Nothing was moved: %s', $exception->getMessage()),
                0,
                $exception,
            );
        }

        // Every route is still there after a move, unless a symbolic link
        // elsewhere pointed into the directory.
        if ($count !== $routeCount) {
            $reason = 'some routes would be lost. Look for symbolic links into the directory.';
            $this->undo($source, $target, $reason);
            $index->rebuild();

            throw new RuntimeException('Nothing was moved: ' . $reason);
        }
    }

    private function undo(string $source, string $target, string $reason): void
    {
        if ($this->muted(static fn(): bool => rename($target, $source))) {
            return;
        }

        throw new RuntimeException(sprintf(
            'The page was moved, but the move could not be finished or undone: %s'
            . ' Fix that and run "garner reindex".',
            $reason,
        ));
    }

    /**
     * Twig and OPcache both know a file by its path and modification time, and
     * a move keeps the time. A page moved to a route another page used to have
     * would run that page's template, controller or action.
     */
    private function forgetCompiledCode(string $directory): void
    {
        new Filesystem()->remove($this->app->twigCachePath());

        foreach ($this->filesIn($directory) as $file) {
            // touch() would follow a link to a file outside the page.
            if ($file->isLink() || $file->getExtension() !== 'php') {
                continue;
            }

            $path = $file->getPathname();
            $this->muted(static fn(): bool => touch($path));
        }
    }

    /**
     * @param list<MovedRoute> $routes
     * @param IdChange|null $idChange
     */
    private function report(
        OutputInterface $output,
        bool $json,
        bool $dryRun,
        string $from,
        string $to,
        array $routes,
        ?array $idChange,
    ): int {
        if ($json) {
            $output->writeln(
                (string) json_encode(
                    [
                        'moved' => !$dryRun,
                        'dryRun' => $dryRun,
                        'from' => $from,
                        'to' => $to,
                        'routes' => $routes,
                        'idChange' => $idChange,
                    ],
                    JSON_PRETTY_PRINT
                    | JSON_UNESCAPED_SLASHES
                    | JSON_UNESCAPED_UNICODE
                    | JSON_INVALID_UTF8_SUBSTITUTE,
                ),
                OutputInterface::OUTPUT_RAW,
            );

            return Command::SUCCESS;
        }

        $lines = [$dryRun ? 'Would move:' : 'Moved:'];

        foreach ($routes as $route) {
            $lines[] = sprintf('  %s -> %s', $route['from'], $route['to']);
        }

        foreach ($routes as $route) {
            if ($route['hidden'] === $route['wasHidden']) {
                continue;
            }

            $lines[] = sprintf(
                $route['hidden']
                    ? '%s becomes hidden: it is now beneath a draft.'
                    : '%s becomes public: it is no longer beneath a draft.',
                $route['to'],
            );
        }

        if ($idChange !== null) {
            $lines[] = sprintf(
                'The id of %s changes from "%s" to "%s": it has no id of its own and takes the'
                . ' directory name. Update references to it, or set "id" to "%s" to keep them.',
                $to,
                $idChange['from'],
                $idChange['to'],
                $idChange['from'],
            );
        }

        $lines[] = 'Links written as paths are not updated, and the old routes are not redirected.';

        $output->writeln(array_map(OutputFormatter::escape(...), $lines));

        return Command::SUCCESS;
    }

    private function fail(OutputInterface $output, bool $json, string $message): int
    {
        if ($json) {
            $output->writeln(
                (string) json_encode(
                    [
                        'error' => $message,
                    ],
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
                ),
                OutputInterface::OUTPUT_RAW,
            );

            return Command::FAILURE;
        }

        $this->writeCliError($output, $message);

        return Command::FAILURE;
    }
}
