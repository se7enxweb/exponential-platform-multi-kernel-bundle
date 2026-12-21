<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Exponential\MultiKernel\Routing\InvalidRouteTableException;
use Exponential\MultiKernel\Routing\RouteTable;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class RouteRemoveCommand extends Command
{
    /** @var string */
    protected static $defaultName = 'exponential:kernel:route:remove';

    /** @var string */
    protected static $defaultDescription = 'Removes a route from the multi-kernel route table';

    /**
     * @readonly
     */
    private ConfigFile $config;
    /**
     * @readonly
     */
    private PlanWriter $plans;

    public function __construct(
        ConfigFile $config,
        PlanWriter $plans
    ) {
        $this->config = $config;
        $this->plans = $plans;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(Help::text('kernel:route:remove'));
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'Route name')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the change, write nothing')
            ->addOption('plan-file', null, InputOption::VALUE_REQUIRED, 'Where to write the plan');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = (string) $input->getArgument('name');
        $section = $this->config->read();
        try {
            $table = RouteTable::fromConfig($section['routes'] ?? []);
            $removed = $table->get($name);
            $table->remove($name);
        } catch (InvalidRouteTableException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return ExitCode::REFUSED;
        }

        if ($input->getOption('dry-run')) {
            $output->writeln(sprintf('Dry run: route "%s" (upstream "%s") would be removed from %s.', $name, $removed->upstream, $this->config->path()));

            return ExitCode::OK;
        }

        $section['routes'] = $table->toConfig();
        $this->config->write($section);
        $plan = $this->plans->write('route:remove', $name, [['step' => 'config', 'file' => $this->config->path(), 'remove_route' => [$name => $removed->toArray()]]], 'ok', $input->getOption('plan-file'));
        $output->writeln(sprintf('Route "%s" removed. Plan: %s', $name, $plan));

        return ExitCode::OK;
    }
}
