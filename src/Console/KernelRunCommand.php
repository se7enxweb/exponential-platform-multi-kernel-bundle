<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Exponential\MultiKernel\Kernel\InstanceConfig;
use Exponential\MultiKernel\Run\PhpBinary;
use Exponential\MultiKernel\Run\ProcessExecutorInterface;
use Exponential\MultiKernel\Run\RunContext;
use Exponential\MultiKernel\Run\RunProviderInterface;
use Exponential\MultiKernel\Run\TimerUnits;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `exponential:kernel:run <name> -- <args>`: the instance's own CLI (wp-cli, artisan, drush) with the
 * instance's environment. In-process instances run in a child PHP process; proxied ones with their
 * pool's PHP and, when this runs as root, their pool's user. The foreign exit code is returned
 * unchanged. Commands that would install or update code outside Composer are refused (exit 2).
 */
final class KernelRunCommand extends Command
{
    /** @var string */
    protected static $defaultName = 'exponential:kernel:run';

    /** @var string */
    protected static $defaultDescription = 'Runs the instance\'s own command line (wp-cli, artisan, drush) with its environment';

    /**
     * @readonly
     */
    private ConfigFile $config;
    /**
     * @readonly
     */
    private ContainerInterface $configs;
    /**
     * @var iterable<RunProviderInterface>
     *
     * @readonly
     */
    private iterable $providers;
    /**
     * @readonly
     */
    private ProcessExecutorInterface $executor;
    /**
     * @readonly
     */
    private string $projectDir;

    /** @param iterable<RunProviderInterface> $providers */
    public function __construct(
        ConfigFile $config,
        ContainerInterface $configs,
        iterable $providers,
        ProcessExecutorInterface $executor,
        string $projectDir
    ) {
        $this->config = $config;
        $this->configs = $configs;
        $this->providers = $providers;
        $this->executor = $executor;
        $this->projectDir = $projectDir;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(Help::text('kernel:run'));
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'Instance name')
            ->addArgument('args', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'Arguments for the foreign CLI, after --')
            ->addOption('cron', null, InputOption::VALUE_NONE, 'Run the instance\'s due cron jobs (wp cron, artisan schedule:run, drush cron)')
            ->addOption('print-timer', null, InputOption::VALUE_NONE, 'With --cron: print systemd units that run it every 5 minutes, and nothing else')
            ->addOption('site', null, InputOption::VALUE_REQUIRED, 'Site name for the timer units (default: the project directory name)')
            ->addOption('print', null, InputOption::VALUE_NONE, 'Print the command line instead of running it');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = (string) $input->getArgument('name');
        $raw = $this->config->read()['instances'][$name] ?? null;
        if (null === $raw) {
            $output->writeln(sprintf('<error>Unknown instance "%s".</error>', $name));

            return ExitCode::REFUSED;
        }
        $kernel = (string) $raw['kernel'];
        $provider = null;
        foreach ($this->providers as $p) {
            if ($p->supports($kernel)) {
                $provider = $p;
                break;
            }
        }
        if (null === $provider) {
            $output->writeln(sprintf('<error>No command line is known for %s: install its bridge.</error>', $kernel));

            return ExitCode::REFUSED;
        }

        if ($input->getOption('print-timer')) {
            $console = $this->projectDir . '/bin/console';
            $user = (string) ($raw['options']['pool_user'] ?? (\function_exists('posix_getpwuid') ? (posix_getpwuid((int) @fileowner($this->projectDir))['name'] ?? 'www-data') : 'www-data'));
            $units = TimerUnits::generate((string) ($input->getOption('site') ?? basename($this->projectDir)), $name, $this->projectDir, $console, $user);
            $output->writeln(sprintf("# /etc/systemd/system/%s.service\n%s\n# /etc/systemd/system/%s.timer\n%s", $units['name'], $units['service'], $units['name'], $units['timer']));
            $output->writeln(sprintf('# then: systemctl daemon-reload && systemctl enable --now %s.timer', $units['name']));

            return ExitCode::OK;
        }

        $args = $input->getOption('cron') ? $provider->cronArguments() : array_values(array_map('strval', (array) $input->getArgument('args')));
        $reason = $provider->refuse($args);
        if (null !== $reason) {
            $output->writeln('<error>' . $reason . '</error>');

            return ExitCode::REFUSED;
        }

        try {
            $resolved = $this->configs->has($name) ? $this->configs->get($name) : null;
            $instance = $resolved instanceof InstanceConfig ? $resolved->config : $raw;
            $spec = $provider->spec(new RunContext($name, $kernel, $instance, $this->projectDir, $args, (bool) $input->getOption('cron')));
            $php = 'proxy' === ($instance['mode'] ?? null) ? PhpBinary::find(isset($instance['options']['pool_php']) ? (string) $instance['options']['pool_php'] : null) : PHP_BINARY;
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return ExitCode::ERROR;
        }

        $command = array_merge([$php], $spec->script);
        $poolUser = 'proxy' === ($instance['mode'] ?? null) ? ($instance['options']['pool_user'] ?? null) : null;
        if (null !== $poolUser && \function_exists('posix_geteuid') && 0 === posix_geteuid()) {
            $command = array_merge(['runuser', '-u', (string) $poolUser, '--'], $command);
        }

        if ($input->getOption('print')) {
            $output->writeln(implode(' ', array_map('escapeshellarg', $command)));
            $output->writeln(sprintf('cwd: %s; environment: %s', $spec->cwd, implode(', ', array_keys($spec->env)) ?: 'inherited'));

            return ExitCode::OK;
        }

        return $this->executor->execute($command, $spec->cwd, $spec->env, static function (string $type, string $chunk) use ($output): void {
            $output->write($chunk, false, OutputInterface::OUTPUT_RAW);
        });
    }
}
