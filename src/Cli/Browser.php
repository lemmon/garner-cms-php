<?php

declare(strict_types=1);

namespace Garner\Cli;

/**
 * Opens URLs in the OS default browser.
 */
final class Browser
{
    /**
     * Best-effort: an argv-array subprocess call (no shell interpolation of
     * $url). Returns false rather than throwing when launching fails, so
     * callers must also print the link: this is convenience, not the only way
     * to reach it.
     */
    public static function open(string $url): bool
    {
        // A disabled proc_open() isn't merely undefined-and-warns — PHP raises
        // an uncaught Error for it, which would break the never-crash contract
        // this method promises. function_exists() avoids the call entirely; the
        // catch is defense in depth for any other unexpected failure to launch.
        if (!function_exists('proc_open')) {
            return false;
        }

        $command = match (PHP_OS_FAMILY) {
            'Darwin' => ['open', $url],
            'Windows' => ['cmd', '/c', 'start', '', $url],
            default => ['xdg-open', $url],
        };

        set_error_handler(static fn(): bool => true);

        try {
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        } catch (\Throwable) {
            return false;
        } finally {
            restore_error_handler();
        }

        if (!is_resource($process)) {
            return false;
        }

        foreach ($pipes as $pipe) {
            fclose($pipe);
        }

        return proc_close($process) === 0;
    }
}
