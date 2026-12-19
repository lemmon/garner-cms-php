<?php

declare(strict_types=1);

namespace Garner\Cli;

use Garner\Content\MediaCleaner;
use Garner\Core\Application;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'media:clean', description: 'Remove stale copies from public/media')]
final class MediaCleanCommand extends Command
{
    use WritesCliError;

    public function __construct(
        private readonly Application $app,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'dry-run',
            null,
            InputOption::VALUE_NONE,
            'List what would be removed, without removing it',
        );
        $this->addOption(
            'unrecorded',
            null,
            InputOption::VALUE_NONE,
            'Also remove copies with no record, which can\'t be made again (made before records existed)',
        );
        $this->addOption(
            'all',
            null,
            InputOption::VALUE_NONE,
            'Remove every copy and record (only safe when no HTML is cached outside PHP)',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = $input->getOption('dry-run') === true;
        $cleaner = new MediaCleaner(
            $this->app->mediaPublisher()->mediaRoot(),
            $this->app->mediaRecords(),
        );
        $result = $cleaner->clean(
            all: $input->getOption('all') === true,
            dryRun: $dryRun,
            unrecorded: $input->getOption('unrecorded') === true,
        );

        if ($dryRun) {
            foreach ($result['files'] as $file) {
                $output->writeln('  ' . $file);
            }
        }

        $output->writeln(sprintf(
            '%s %s (%s) and %s.',
            $dryRun ? 'Would remove' : 'Removed',
            self::quantity(count($result['files']), 'file'),
            Helper::formatMemory($result['bytes']),
            self::quantity($result['records'], 'record'),
        ));

        if ($result['failed'] === []) {
            return Command::SUCCESS;
        }

        $this->writeCliError($output, sprintf('Could not remove %s; check the permissions of public/media:', self::quantity(
            count($result['failed']),
            'file',
        )));

        foreach ($result['failed'] as $file) {
            $output->writeln('  ' . $file);
        }

        return Command::FAILURE;
    }

    private static function quantity(int $count, string $noun): string
    {
        return $count . ' ' . $noun . ($count === 1 ? '' : 's');
    }
}
