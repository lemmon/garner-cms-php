<?php

declare(strict_types=1);

namespace Garner\Support;

final class Url
{
    /**
     * An absolute URL: $base (scheme://host, no trailing slash) plus $path,
     * given a leading slash when it lacks one, plus $query encoded per
     * RFC 3986 (spaces as %20), before any #fragment in the path. The path is
     * used as given, not encoded. An empty path and query give $base itself.
     *
     * @param array<array-key, mixed> $query
     */
    public static function compose(string $base, string $path = '', array $query = []): string
    {
        if ($path !== '' && !str_starts_with($path, '/')) {
            $path = '/' . $path;
        }

        $queryString = http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        if ($queryString === '') {
            return $base . $path;
        }

        [$path, $fragment] = str_contains($path, '#') ? explode('#', $path, 2) : [$path, null];
        $url = $base . $path . (str_contains($path, '?') ? '&' : '?') . $queryString;

        return $fragment === null ? $url : $url . '#' . $fragment;
    }
}
