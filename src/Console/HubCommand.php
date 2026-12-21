<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Exponential\MultiKernel\Hub\FeedImporter;
use Exponential\MultiKernel\Hub\SummaryStore;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `exponential:kernel:hub install` creates the summary table; `exponential:kernel:hub import
 * <instance> --feed=<url or file>` reads an Atom or JSON Feed into it (MKB-R25).
 * PHP 7.4 syntax: every branch.
 */
final class HubCommand extends Command
{
    /** @var SummaryStore */
    private $store;

    public function __construct(SummaryStore $store)
    {
        $this->store = $store;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('exponential:kernel:hub')
            ->setDescription('The shared layer: install the summary table, import a feed')
            ->setHelp(Help::text('kernel:hub'))
            ->addArgument('action', InputArgument::REQUIRED, 'install or import')
            ->addArgument('instance', InputArgument::OPTIONAL, 'import: the instance the summaries belong to')
            ->addOption('feed', null, InputOption::VALUE_REQUIRED, 'import: an Atom or JSON Feed URL or file')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'import: the summary type', 'article')
            ->addOption('visibility', null, InputOption::VALUE_REQUIRED, 'import: public, members, editors or private', 'public')
            ->addOption('prune', null, InputOption::VALUE_NONE, 'import: remove the instance\'s summaries that left the feed');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = (string) $input->getArgument('action');
        if ('install' === $action) {
            $this->store->install();
            $output->writeln(sprintf('PASS table %s is there.', SummaryStore::TABLE));

            return ExitCode::OK;
        }
        $instance = (string) $input->getArgument('instance');
        $feed = (string) $input->getOption('feed');
        if ('import' !== $action || '' === $instance || '' === $feed) {
            $output->writeln('<error>Use install, or import <instance> --feed=<url or file>.</error>');

            return ExitCode::REFUSED;
        }
        $content = @file_get_contents($feed, false, stream_context_create(['http' => ['timeout' => 20]]));
        if (false === $content) {
            $output->writeln(sprintf('<error>Cannot read %s.</error>', $feed));

            return ExitCode::REFUSED;
        }
        try {
            $result = (new FeedImporter($this->store))->import($instance, $content, (string) $input->getOption('type'), (string) $input->getOption('visibility'), (bool) $input->getOption('prune'));
        } catch (\InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return ExitCode::REFUSED;
        }
        $output->writeln(sprintf('PASS %d imported, %d removed, %d skipped.', $result['imported'], $result['removed'], \count($result['skipped'])));
        foreach ($result['skipped'] as $line) {
            $output->writeln('  skipped ' . $line);
        }

        return [] === $result['skipped'] ? ExitCode::OK : ExitCode::WARNINGS;
    }
}
