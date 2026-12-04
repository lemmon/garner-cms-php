<?php

declare(strict_types=1);

namespace Garner\Cli;

use Garner\Core\MutesWarnings;

/**
 * The small process beside `garner serve` that opens the browser: once the
 * server answers (`--open`), and whenever `o` + Enter is typed.
 *
 * `garner serve` becomes `php -S`, which ignores the keyboard, so something else
 * has to read it. Making that the child, rather than keeping Garner around as
 * the server's parent, leaves the server in charge of its own signals and exit
 * code. The helper is expendable: it goes away when the server does.
 */
final class ServeHelper
{
    use MutesWarnings;

    /**
     * @param \Closure(): bool $isServerUp
     * @param \Closure(): void $onOpenFailure
     */
    public function __construct(
        private readonly string $url,
        private readonly \Closure $isServerUp,
        private readonly \Closure $onOpenFailure,
    ) {}

    public static function isSupported(): bool
    {
        return (
            function_exists('pcntl_fork')
            && function_exists('pcntl_signal')
            && function_exists('pcntl_waitpid')
            && function_exists('posix_getppid')
            && function_exists('posix_setsid')
        );
    }

    /**
     * Forks the helper. Call it from the process that is about to become the
     * server: that one's pid is what the helper watches.
     *
     * @param bool $open Open the browser as soon as the server answers.
     * @param bool $listen Read `o` + Enter from the terminal.
     */
    public function start(bool $open, bool $listen): bool
    {
        $serverPid = getmypid();
        $pid = pcntl_fork();

        if ($pid !== 0) {
            return $pid > 0;
        }

        if ($open && $this->waitForServer($serverPid)) {
            $this->openBrowser();
        }

        $this->attend($serverPid, $listen);

        exit(0);
    }

    private function waitForServer(int|false $serverPid): bool
    {
        while (posix_getppid() === $serverPid) {
            if (($this->isServerUp)()) {
                return true;
            }

            usleep(50_000);
        }

        return false;
    }

    /**
     * Runs until the server is gone, or there is nothing left to do: no keyboard
     * to read and no opener to wait for.
     */
    private function attend(int|false $serverPid, bool $listen): void
    {
        // Reading the terminal from a background job (`garner serve &`) raises
        // SIGTTIN, which would suspend the server along with this process.
        // Ignored, the read merely fails.
        pcntl_signal(SIGTTIN, SIG_IGN);

        while (posix_getppid() === $serverPid) {
            $opening = $this->reapOpeners();

            if (!$listen) {
                if (!$opening) {
                    return;
                }

                usleep(100_000);

                continue;
            }

            $read = [STDIN];
            $write = null;
            $except = null;

            // The timeout is how long this process can outlive the server.
            $ready = $this->muted(static function () use (&$read, &$write, &$except): int|false {
                return stream_select($read, $write, $except, 1);
            });

            if ($ready === false || $ready === 0) {
                continue;
            }

            $line = $this->muted(static fn(): string|false => fgets(STDIN));

            if ($line === false) {
                $listen = false;

                continue;
            }

            if (strtolower(trim($line)) === 'o') {
                $this->openBrowser();
            }
        }
    }

    /**
     * Opens the browser from a detached process, which reports back through its
     * exit code (see reapOpeners()). xdg-open may run the browser as its child
     * for as long as it stays open: in the terminal's process group, the Ctrl+C
     * that stops the server would close it, and holding on to the server's output
     * would keep whoever captures it waiting long after the server stopped.
     */
    private function openBrowser(): void
    {
        if (pcntl_fork() !== 0) {
            return;
        }

        posix_setsid();

        foreach (get_resources('stream') as $stream) {
            $this->muted(static fn(): bool => fclose($stream));
        }

        // Take over the freed descriptors 0, 1 and 2, so nothing else lands there.
        $standard = [
            fopen('/dev/null', 'r'),
            fopen('/dev/null', 'w'),
            fopen('/dev/null', 'w'),
        ];

        exit(Browser::open($this->url) ? 0 : 1);
    }

    /**
     * Collects finished openBrowser() processes and reports the failed ones.
     *
     * @return bool Whether any are still running.
     */
    private function reapOpeners(): bool
    {
        while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
            if (pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0) {
                continue;
            }

            ($this->onOpenFailure)();
        }

        return $pid === 0;
    }
}
