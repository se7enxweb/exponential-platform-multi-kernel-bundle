<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Exponential\MultiKernel\Add\AddStep;
use Exponential\MultiKernel\Add\StepRunner;
use Exponential\MultiKernel\System\FpmPoolGenerator;
use Exponential\MultiKernel\System\SystemApplier;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * Installs an existing instance's generated PHP-FPM pool into the system: the same step
 * `kernel:add --apply-system` runs. It changes system configuration only with --yes or an
 * interactive confirmation; --dry-run prints the files and commands.
 */
final class SystemApplyCommand extends Command
{
    /** @var string */
    protected static $defaultName = 'exponential:kernel:system:apply';

    /** @var string */
    protected static $defaultDescription = 'Installs an instance\'s generated PHP-FPM pool, tests the master config and reloads it';

    /**
     * @readonly
     */
    private ConfigFile $config;
    /**
     * @readonly
     */
    private PlanWriter $plans;
    /**
     * @readonly
     */
    private SystemApplier $system;
    /**
     * @readonly
     */
    private string $projectDir;

    public function __construct(
        ConfigFile $config,
        PlanWriter $plans,
        SystemApplier $system,
        string $projectDir
    ) {
        $this->config = $config;
        $this->plans = $plans;
        $this->system = $system;
        $this->projectDir = $projectDir;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(Help::text('kernel:system:apply'));
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'Instance name')
            ->addOption('pool-php', null, InputOption::VALUE_REQUIRED, 'PHP version of the FPM master that takes the pool', PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION)
            ->addOption('site', null, InputOption::VALUE_REQUIRED, 'Site name used in the pool name (default: the project directory name)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the plan and change nothing')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Do not ask for confirmation')
            ->addOption('plan-file', null, InputOption::VALUE_REQUIRED, 'Where to write the plan');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = (string) $input->getArgument('name');
        $instance = $this->config->read()['instances'][$name] ?? null;
        if (null === $instance) {
            $output->writeln(sprintf('<error>Unknown instance "%s".</error>', $name));

            return ExitCode::REFUSED;
        }
        if ('proxy' !== ($instance['mode'] ?? null) || 'fastcgi' !== ($instance['transport']['type'] ?? 'fastcgi')) {
            $output->writeln(sprintf('<error>Instance "%s" has no PHP-FPM pool to install (it is not a FastCGI proxy instance).</error>', $name));

            return ExitCode::REFUSED;
        }
        $socket = (string) preg_replace('#^unix:(//)?#', '', (string) ($instance['transport']['address'] ?? ''));
        $source = $this->projectDir . '/var/multi-kernel/system/' . $name . '/php-fpm-pool.conf';
        try {
            $steps = $this->system->poolSteps($source, FpmPoolGenerator::poolName((string) ($input->getOption('site') ?? basename($this->projectDir)), $name), $socket, (string) $input->getOption('pool-php'));
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return ExitCode::REFUSED;
        }
        foreach ($steps as $step) {
            $output->writeln(sprintf('%s: %s', $step->name, $step->summary));
        }
        if ($input->getOption('dry-run')) {
            $output->writeln('Dry run: nothing was changed.');

            return ExitCode::OK;
        }
        /** @var \Symfony\Component\Console\Helper\QuestionHelper $helper */
        $helper = $this->getHelper('question');
        if (!$input->getOption('yes') && (!$input->isInteractive() || !$helper->ask($input, $output, new ConfirmationQuestion('Change the system configuration? [y/N] ', false)))) {
            $output->writeln('Nothing changed. Pass --yes to apply.');

            return ExitCode::REFUSED;
        }
        $runner = new StepRunner();
        $result = $runner->run($steps);
        $plan = $this->plans->write('system:apply', $name, array_merge(array_map(static fn (AddStep $s): array => ['step' => $s->name] + $s->plan, $steps), [['step' => 'log', 'entries' => $runner->log]]), $result->ok ? 'applied' : 'rolled-back', $input->getOption('plan-file'));
        if (!$result->ok) {
            $output->writeln(sprintf('<error>%s</error>', $result->error));
            $output->writeln('Plan: ' . $plan);

            return $result->rollbackComplete ? ExitCode::ROLLED_BACK : ExitCode::ROLLBACK_INCOMPLETE;
        }
        $output->writeln('Installed and reloaded. Plan: ' . $plan);

        return ExitCode::OK;
    }
}
