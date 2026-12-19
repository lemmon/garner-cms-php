<?php

declare(strict_types=1);

namespace Garner\Cli;

use Garner\Content\GdImageEngine;
use Garner\Content\ImageTransform;
use Garner\Core\Application;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'validate', description: 'Check the content tree for problems')]
final class ValidateCommand extends Command
{
    public function __construct(
        private readonly Application $app,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Output results as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $issues = $this->app->treeValidator()->validate();
        $formats = $this->imageFormats();

        if ($input->getOption('json') === true) {
            $output->writeln((string) json_encode([
                'ok' => $issues === [],
                'issues' => array_map(static fn($issue): array => $issue->toArray(), $issues),
                'image_formats' => $formats,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $issues === [] ? Command::SUCCESS : Command::FAILURE;
        }

        foreach ($issues as $issue) {
            $output->writeln(sprintf('%s: %s', $issue->path, $issue->message));
        }

        // Informational: a missing format falls back rather than failing.
        $output->writeln(match (true) {
            $formats !== [] => 'Image formats this PHP can write: ' . implode(', ', $formats) . '.',
            extension_loaded('gd')
                => 'Image formats this PHP can write: none; GD is loaded but its functions are disabled.',
            default => 'Image formats this PHP can write: none; install the GD extension to resize images.',
        });

        if ($issues === []) {
            $output->writeln('No problems found.');

            return Command::SUCCESS;
        }

        $output->writeln(sprintf('Found %d problem(s).', count($issues)));

        return Command::FAILURE;
    }

    /**
     * The formats image transforms can be written in on this host.
     *
     * @return list<string>
     */
    private function imageFormats(): array
    {
        // Asked of the engine directly: the application's publisher would also
        // validate app.media, and a bad setting must not hide content issues.
        $engine = new GdImageEngine();

        return array_values(array_filter(
            array_keys(ImageTransform::FORMATS),
            $engine->supports(...),
        ));
    }
}
