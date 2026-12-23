<?php

declare(strict_types=1);

namespace Garner\Cli;

use Garner\Core\Application;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Formatter\OutputFormatterInterface;
use Symfony\Component\Console\Formatter\OutputFormatterStyle;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * Builds and runs the Garner CLI: registers the commands and applies the
 * blue-names / gray-headers theme over Symfony Console's default chrome.
 *
 * Lives in src/ (rather than the extensionless bin/garner) so static analysis
 * and the formatter cover the command wiring.
 */
final class Console
{
    public function __construct(
        private readonly Application $app,
    ) {}

    public function run(): int
    {
        $output = new ConsoleOutput();
        $this->theme($output->getFormatter());
        $this->theme($output->getErrorOutput()->getFormatter());

        $cli = new ConsoleApplication('Garner');
        $cli->setAutoExit(false);
        $cli->addCommand(new CacheClearCommand($this->app));
        $cli->addCommand(new MediaCleanCommand($this->app));
        $cli->addCommand(new ReindexCommand($this->app));
        $cli->addCommand(new ServeCommand($this->app));
        $cli->addCommand(new SessionGcCommand($this->app));
        $cli->addCommand(new StoreAddCommand($this->app));
        $cli->addCommand(new StoreCountCommand($this->app));
        $cli->addCommand(new StoreGetCommand($this->app));
        $cli->addCommand(new StoreListCommand($this->app));
        $cli->addCommand(new StoreRemoveCommand($this->app));
        $cli->addCommand(new StoreSetCommand($this->app));
        $cli->addCommand(new ValidateCommand($this->app));
        $cli->addCommand(new CreatePageCommand($this->app));
        $cli->addCommand(new PagePreviewCommand($this->app));
        $cli->addCommand(new PageListCommand($this->app));
        $cli->addCommand(new PageShowCommand($this->app));
        $cli->addCommand(new PageMoveCommand($this->app));
        $cli->addCommand(new PageDraftCommand($this->app));
        $cli->addCommand(new PagePublishCommand($this->app));
        $cli->addCommand(new IdGenerateCommand($this->app));

        return $cli->run(null, $output);
    }

    private function theme(OutputFormatterInterface $formatter): void
    {
        $formatter->setStyle('comment', new OutputFormatterStyle('gray'));
        $formatter->setStyle('info', new OutputFormatterStyle('blue'));
    }
}
