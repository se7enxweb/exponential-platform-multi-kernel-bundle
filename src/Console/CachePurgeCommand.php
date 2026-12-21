<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Exponential\MultiKernel\Cache\PurgeDispatcher;
use Exponential\MultiKernel\Proxy\ProxyKernel;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** `exponential:kernel:cache:purge <instance> --tag=...`: one purge on every configured layer (MKB-R23). */
final class CachePurgeCommand extends Command
{
    /**
     * @readonly
     */
    private PurgeDispatcher $purge;
    /** @var string */
    protected static $defaultName = 'exponential:kernel:cache:purge';

    /** @var string */
    protected static $defaultDescription = 'Purges an instance\'s cache tags on every configured cache layer';

    public function __construct(PurgeDispatcher $purge)
    {
        $this->purge = $purge;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(Help::text('kernel:cache:purge'));
        $this
            ->addArgument('instance', InputArgument::REQUIRED, 'Instance whose tags are purged (tags are namespaced <instance>.<tag>)')
            ->addOption('tag', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'A tag as the upstream sent it (repeatable)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'text or json', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $instance = (string) $input->getArgument('instance');
        $tags = array_values(array_map(static fn ($t): string => \Exponential\MultiKernel\Cache\TagNamespace::tag($instance, (string) $t), (array) $input->getOption('tag')));
        if ([] === $tags) {
            $output->writeln('<error>Name at least one --tag.</error>');

            return ExitCode::REFUSED;
        }
        $correlationId = ProxyKernel::newCorrelationId();
        $results = $this->purge->purge($tags, $correlationId);
        if ('json' === $input->getOption('format')) {
            $output->writeln((string) json_encode(['correlation_id' => $correlationId, 'layers' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            foreach ($results as $layer => $r) {
                $output->writeln(sprintf('%s %-10s %s', $r['ok'] ? 'PASS' : 'FAIL', $layer, $r['detail']));
            }
            if ([] === $results) {
                $output->writeln('No cache layer is configured (exponential_multi_kernel.purge).');
            }
            $output->writeln('Correlation id: ' . $correlationId);
        }

        return [] === array_filter($results, static fn (array $r): bool => !$r['ok']) ? ExitCode::OK : ExitCode::ERROR;
    }
}
