<?php

declare(strict_types=1);

namespace Garner\Cli;

use Garner\Core\Application;
use Garner\Core\MutesWarnings;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs PHP's built-in server with Garner's router script and the configured
 * public directory. Deliberately thin: anything beyond the port and the listen
 * address (worker count, ini settings) is a job for `php -S` itself.
 */
#[AsCommand(name: 'serve', description: 'Run the local development server')]
final class ServeCommand extends Command
{
    use MutesWarnings;
    use WritesCliError;

    private const int DEFAULT_PORT = 8000;

    private const int MAX_PORT = 65_535;

    /**
     * How many consecutive ports to try, the configured one included.
     */
    private const int PORT_ATTEMPTS = 10;

    /**
     * @param \Closure(list<string>): int|null $launcher Overrides how the server
     *        command is run. Tests inject a fake to inspect the command without
     *        starting a server; production always gets null.
     */
    public function __construct(
        private readonly Application $app,
        private readonly ?\Closure $launcher = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'port',
            null,
            InputOption::VALUE_REQUIRED,
            'Port to listen on; fails if it is taken (defaults to app.server.port, trying the next ones)',
        );
        $this->addOption(
            'host',
            null,
            InputOption::VALUE_OPTIONAL,
            'Accept connections from the local network: on every interface, or only on the given address',
            false,
        );
        $this->addOption('open', null, InputOption::VALUE_NONE, 'Open the site in the browser');
        $this->addOption(
            'preview-drafts',
            null,
            InputOption::VALUE_NONE,
            'Serve draft pages without a preview link (turns on app.preview.drafts for this run)',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $option = $input->getOption('port');
        $configured = $option ?? $this->app->config('app.server.port', self::DEFAULT_PORT);
        $port = $this->parsePort($configured);

        if ($port === null) {
            $this->writeCliError($output, sprintf(
                'Invalid %s: expected a port number from 1 to %d.',
                $option !== null ? '--port' : 'app.server.port',
                self::MAX_PORT,
            ));

            return Command::FAILURE;
        }

        $publicPath = $this->app->projectPath('public');

        if (!is_dir($publicPath)) {
            $this->writeCliError($output, sprintf(
                'Public directory "%s" does not exist. Run this command from the site root.',
                $publicPath,
            ));

            return Command::FAILURE;
        }

        // Someone who types a port wants that port, so --port is always strict.
        // The setting may come from .env as a string, where "false" must mean false.
        $strict =
            $option !== null
            || filter_var($this->app->config('app.server.strict_port'), FILTER_VALIDATE_BOOL);
        $last = $strict ? $port : min($port + self::PORT_ATTEMPTS - 1, self::MAX_PORT);
        $available = $this->firstAvailablePort($port, $last);

        if ($available === null) {
            $this->writeCliError(
                $output,
                $port === $last
                    ? sprintf('Port %d is in use.', $port)
                    : sprintf('Ports %d to %d are all in use.', $port, $last),
            );

            return Command::FAILURE;
        }

        if ($available !== $port) {
            $output->writeln(sprintf(
                '<comment>Port %d is in use, using %d instead.</comment>',
                $port,
                $available,
            ));
        }

        // Only for a person at a terminal: agents, CI and redirected output get
        // neither the hint nor the process behind it.
        $listen =
            $input->isInteractive()
            && stream_isatty(STDIN)
            && stream_isatty(STDOUT)
            && function_exists('pcntl_exec')
            && ServeHelper::isSupported();

        // false without --host, null for a bare --host (every interface), else
        // the address typed. An IPv6 address goes in brackets.
        $host = $input->getOption('host');
        $host = match (true) {
            $host === false => 'localhost',
            !is_string($host) || $host === '' => '0.0.0.0',
            str_contains($host, ':') && !str_starts_with($host, '[') => '[' . $host . ']',
            default => $host,
        };
        $url = sprintf('http://%s:%d', $host === '0.0.0.0' ? 'localhost' : $host, $available);

        $output->writeln(sprintf(
            'Serving <info>%s</info> (press %sCtrl+C to stop)',
            $url,
            $listen ? 'o + Enter to open, ' : '',
        ));

        if ($host === '0.0.0.0') {
            $ip = self::networkAddress();
            $output->writeln(
                $ip !== null
                    ? sprintf('On your network: <info>http://%s:%d</info>', $ip, $available)
                    : 'Other devices on your network can use this machine\'s address.',
            );
        }

        $previewDrafts = $input->getOption('preview-drafts') === true;

        if ($previewDrafts || $this->app->previewsDrafts()) {
            $output->writeln(
                $host === 'localhost'
                    ? '<comment>Draft pages are served without a preview link.</comment>'
                    : '<comment>Draft pages are served without a preview link, to anyone on your network.</comment>',
            );
        }

        $command = [
            PHP_BINARY,
            '-S',
            $host . ':' . $available,
            '-t',
            $publicPath,
            $this->app->corePath() . '/boot/server.php',
        ];

        return $this->launcher !== null
            ? ($this->launcher)($command)
            : $this->launch(
                $command,
                $output,
                $url,
                $available,
                open: $input->getOption('open') === true,
                listen: $listen,
                previewDrafts: $previewDrafts,
            );
    }

    private function parsePort(mixed $value): ?int
    {
        $port = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => self::MAX_PORT],
        ]);

        return is_int($port) ? $port : null;
    }

    private function firstAvailablePort(int $first, int $last): ?int
    {
        for ($port = $first; $port <= $last; $port++) {
            if (!$this->isPortInUse($port)) {
                return $port;
            }
        }

        return null;
    }

    /**
     * Whether anything answers on the port, over IPv4 or IPv6. Starting the
     * server and watching for a failure would miss half of it: `localhost` names
     * both addresses, and `php -S` is content with whichever one is free, leaving
     * two sites on one URL. Connecting rather than binding also finds servers
     * listening on all interfaces, which macOS allows a second, more specific
     * bind to shadow.
     */
    private function isPortInUse(int $port): bool
    {
        foreach (['127.0.0.1', '[::1]'] as $host) {
            $socket = $this->muted(static fn() => stream_socket_client(
                sprintf('tcp://%s:%d', $host, $port),
                timeout: 1.0,
            ));

            if ($socket !== false) {
                fclose($socket);

                return true;
            }
        }

        return false;
    }

    /**
     * This machine's first IPv4 address other devices can use: not loopback,
     * not link-local.
     */
    private static function networkAddress(): ?string
    {
        $interfaces = net_get_interfaces();

        foreach ($interfaces === false ? [] : $interfaces as $interface) {
            foreach ($interface['unicast'] ?? [] as $unicast) {
                $ip = $unicast['address'] ?? '';

                if (
                    filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
                    && !str_starts_with($ip, '127.')
                    && !str_starts_with($ip, '169.254.')
                ) {
                    return $ip;
                }
            }
        }

        return null;
    }

    /**
     * Hands the terminal over to the server. With pcntl, the server replaces this
     * process, so Ctrl+C, SIGTERM and the exit code are all its own and nothing
     * can be orphaned. Without it (Windows, some minimal builds) it runs as a
     * child.
     *
     * Either way it inherits the real process environment only. The `.env` values
     * this process loaded live in $_ENV and must not be passed on: boot/app.php
     * defaults APP_ENV to production in the CLI, which would win over the
     * server's own localhost default.
     *
     * @param non-empty-list<string> $command
     */
    private function launch(
        array $command,
        OutputInterface $output,
        string $url,
        int $port,
        bool $open,
        bool $listen,
        bool $previewDrafts,
    ): int {
        $onOpenFailure = function () use ($output, $url): void {
            $this->writeCliError($output, sprintf('Unable to open a browser. Visit %s', $url));
        };
        $root = $this->app->rootPath();

        // boot/server.php can only infer the root from a directory named public/.
        putenv('GARNER_PROJECT_ROOT=' . $root);
        // Requests count as local whatever their host; see Env::isLocalhost().
        putenv('GARNER_DEV_SERVER=1');

        if ($previewDrafts) {
            putenv('GARNER_PREVIEW_DRAFTS=1');
        }

        chdir($root);

        if (function_exists('pcntl_exec')) {
            if (($open || $listen) && ServeHelper::isSupported()) {
                $helper = new ServeHelper(
                    $url,
                    fn(): bool => $this->isPortInUse($port),
                    $onOpenFailure,
                );

                if ($helper->start($open, $listen)) {
                    $open = false;
                }
            }

            if ($open) {
                $onOpenFailure();
            }

            // Returns only on failure, in which case a child process still works.
            $this->muted(static fn() => pcntl_exec($command[0], array_slice($command, 1)));
        }

        if (!function_exists('proc_open')) {
            $this->writeCliError($output, 'Unable to start the server: proc_open() is disabled.');

            return Command::FAILURE;
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            $output->writeln(
                '<comment>Without the pcntl extension, only Ctrl+C stops the server;'
                . ' killing this process leaves it running.</comment>',
            );
        }

        // No descriptors: the child inherits the standard streams as they are.
        // Passing STDOUT would rewind a redirected log file over the lines above.
        $process = proc_open($command, [], $pipes);

        if (!is_resource($process)) {
            return Command::FAILURE;
        }

        if ($open) {
            while (proc_get_status($process)['running']) {
                if ($this->isPortInUse($port)) {
                    if (!Browser::open($url)) {
                        $onOpenFailure();
                    }

                    break;
                }

                usleep(50_000);
            }
        }

        return proc_close($process);
    }
}
