<?php

declare(strict_types=1);

namespace Garner\Cli;

use Garner\Content\EntryFile;
use Garner\Support\ExactCase;

/**
 * Finds a page's entry file from a typed route, shared by the commands that
 * read or edit one. The route must be spelled as on disk, on every platform.
 */
trait FindsPageEntry
{
    private function findPageEntry(string $routesPath, string $route): ?string
    {
        return ExactCase::matches($routesPath, $route)
            ? EntryFile::find(rtrim($routesPath . '/' . $route, '/'))
            : null;
    }

    private function noPageMessage(string $routesPath, string $route): string
    {
        $route = trim($route, '/');
        $spelling = ExactCase::spelling($routesPath, $route);

        if (
            $spelling === null
            || $spelling === $route
            || EntryFile::find($routesPath . '/' . $spelling) === null
        ) {
            return sprintf('No page exists at "/%s".', $route);
        }

        return sprintf('No page exists at "/%s". Did you mean "/%s"?', $route, $spelling);
    }
}
