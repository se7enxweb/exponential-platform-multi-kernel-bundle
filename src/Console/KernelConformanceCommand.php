<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Exponential\MultiKernel\Conformance\ConformanceRunner;
use Exponential\MultiKernel\Kernel\InstanceRegistry;
use Exponential\MultiKernel\Profile\InvalidProfileException;
use Exponential\MultiKernel\Profile\ProfileLoader;
use Exponential\MultiKernel\Proxy\ProxyKernel;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * `exponential:kernel:conformance <name>`: the instance's profile probes, through the platform's own
 * proxy path. Exit 0 when every check passes, 1 otherwise; `--report` writes the JSON a profile's
 * weekly CI records as last_conformance. PHP 7.4 syntax: every branch.
 */
final class KernelConformanceCommand extends Command
{
    /** @var string */
    protected static $defaultName = 'exponential:kernel:conformance';

    /** @var string */
    protected static $defaultDescription = 'Runs a profile\'s conformance probes against a proxied instance';

    /** @var ConfigFile */
    private $config;

    /** @var InstanceRegistry */
    private $registry;

    /** @var string */
    private $projectDir;

    public function __construct(ConfigFile $config, InstanceRegistry $registry, string $projectDir)
    {
        $this->config = $config;
        $this->registry = $registry;
        $this->projectDir = $projectDir;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(Help::text('kernel:conformance'));
        $this
            ->setName((string) self::$defaultName)
            ->setDescription((string) self::$defaultDescription)
            ->addArgument('name', InputArgument::REQUIRED, 'A proxied instance')
            ->addOption('profile-file', null, InputOption::VALUE_REQUIRED, 'A profile.yaml (default: the installed profile package of the instance\'s kernel; --profile is the framework\'s profiler option)')
            ->addOption('samples', null, InputOption::VALUE_REQUIRED, 'Requests for the p95 check', '20')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'text or json', 'text')
            ->addOption('report', null, InputOption::VALUE_REQUIRED, 'Also write the JSON report to this file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = (string) $input->getArgument('name');
        $instance = $this->config->read()['instances'][$name] ?? null;
        if (null === $instance) {
            $output->writeln(sprintf('<error>Unknown instance "%s".</error>', $name));

            return ExitCode::REFUSED;
        }
        if ('proxy' !== ($instance['mode'] ?? null)) {
            $output->writeln('<error>Conformance runs against proxied instances (an in-process kernel serves one main request per process).</error>');

            return ExitCode::REFUSED;
        }
        $loader = new ProfileLoader();
        try {
            $profile = null !== $input->getOption('profile-file')
                ? $loader->load((string) $input->getOption('profile-file'))
                : ($loader->installed($this->projectDir)[(string) $instance['kernel']] ?? null);
        } catch (InvalidProfileException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return ExitCode::REFUSED;
        }
        if (null === $profile) {
            $output->writeln(sprintf('<error>No profile for %s: install se7enxweb/exponential-platform-multi-kernel-profile-%s or pass --profile-file.</error>', $instance['kernel'], $instance['kernel']));

            return ExitCode::REFUSED;
        }

        // The file holds the unresolved value (%env(...)% placeholders); the
        // running kernel holds the resolved one.
        $kernel = $this->registry->get($name);
        $publicBase = $kernel instanceof ProxyKernel ? $kernel->publicBaseUrl() : (string) ($instance['public_base_url'] ?? '');
        $report = (new ConformanceRunner())->run($kernel, $profile, '' !== $publicBase ? $publicBase : '/', max(1, (int) $input->getOption('samples')));
        $report['upstream_version'] = (string) ($instance['version'] ?? '*');
        $report['date'] = gmdate('Y-m-d\TH:i:s\Z');

        if (null !== $input->getOption('report')) {
            (new Filesystem())->dumpFile((string) $input->getOption('report'), (string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }
        if ('json' === $input->getOption('format')) {
            $output->writeln((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            foreach ($report['checks'] as $c) {
                $output->writeln(sprintf('%s %s: %s', $c['ok'] ? 'PASS' : 'FAIL', $c['check'], $c['detail']));
            }
            $output->writeln(sprintf('%s: profile %s against "%s"', strtoupper($report['result']), $report['profile'], $name));
        }

        return 'pass' === $report['result'] ? ExitCode::OK : ExitCode::ERROR;
    }
}
