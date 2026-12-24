<?php

declare(strict_types=1);

namespace Garner\Support;

use Normalizer;

/**
 * Checks names against the case they have on disk. macOS and Windows find
 * "Logo.svg" when asked for "logo.svg" and Linux doesn't, so a plain is_file()
 * would let a site work in development and break in production.
 *
 * boot/server.php loads this file before the autoloader; keep it free of
 * dependencies.
 */
final class ExactCase
{
    /**
     * is_file() that also requires every segment of $path, below $root, to be
     * spelled as it is on disk.
     */
    public static function isFile(string $root, string $path): bool
    {
        return is_file($root . '/' . $path) && self::matches($root, $path);
    }

    public static function matches(string $root, string $path): bool
    {
        return self::spelling($root, $path) === implode('/', self::segments($path));
    }

    /**
     * $path as spelled on disk below $root, or null when nothing there matches
     * it in any case. An exact match wins over one that differs by case.
     */
    public static function spelling(string $root, string $path): ?string
    {
        $real = [];

        foreach (self::segments($path) as $segment) {
            $dir = implode('/', [$root, ...$real]);

            if (!is_dir($dir)) {
                return null;
            }

            // A directory that can be entered but not listed can't be checked.
            $names = self::names($dir);
            $match = $names === false ? $segment : self::match($names, $segment);

            if ($match === null) {
                return null;
            }

            $real[] = $match;
        }

        return implode('/', $real);
    }

    /**
     * scandir() without its warning, which Garner's error handler would turn
     * into an exception: a deploy may be replacing the directory right now.
     *
     * @return list<string>|false
     */
    private static function names(string $dir): array|false
    {
        set_error_handler(static fn(): bool => true);

        try {
            return scandir($dir);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param list<string> $names
     */
    private static function match(array $names, string $segment): ?string
    {
        if (in_array($segment, $names, true)) {
            return $segment;
        }

        foreach ($names as $name) {
            if (strcasecmp($name, $segment) === 0) {
                return $name;
            }
        }

        // macOS finds "é" whether it is stored as one character or as "e" plus
        // an accent. Git commits the first form, so this is no mistake to report.
        if (preg_match('/[^\x00-\x7F]/', $segment) !== 1 || !class_exists(Normalizer::class)) {
            return null;
        }

        $normalized = Normalizer::normalize($segment);

        foreach ($names as $name) {
            if ($normalized !== false && Normalizer::normalize($name) === $normalized) {
                return $segment;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function segments(string $path): array
    {
        return array_values(array_filter(
            explode('/', $path),
            static fn(string $segment): bool => $segment !== '',
        ));
    }
}
