<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Exponential\MultiKernel\Routing\InvalidRouteTableException;
use Exponential\MultiKernel\Routing\Route;
use Exponential\MultiKernel\Routing\RouteTable;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

final class RouteAddCommand extends Command
{
    use SiteaccessOptionTrait;
    /** @var string */
    protected static $defaultName = 'exponential:kernel:route:add';

    /** @var string */
    protected static $defaultDescription = 'Adds a route to the multi-kernel route table';

    /**
     * @readonly
     */
    private ConfigFile $config;
    /**
     * @readonly
     */
    private PlanWriter $plans;

    protected function siteaccessIsArray(): bool
    {
        return true;
    }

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
        $this->setHelp(Help::text('kernel:route:add'));
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'Route name (a-z, 0-9, "_", ".", "-")')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Path prefix, for example /blog')
            ->addOption('path-pattern', null, InputOption::VALUE_REQUIRED, 'Path regular expression, for example #^/shop/\d+#')
            ->addOption('host', null, InputOption::VALUE_REQUIRED, 'Host, or *.example.com')
            ->addOption('method', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'HTTP method (repeatable)')
            ->addOption('priority', null, InputOption::VALUE_REQUIRED, 'Higher wins', '0')
            ->addOption('upstream', null, InputOption::VALUE_REQUIRED, 'Kernel instance that serves the route')
            ->addOption('routing', null, InputOption::VALUE_REQUIRED, 'bundle or edge', 'bundle')
            ->addOption('strip-prefix', null, InputOption::VALUE_NONE, 'Remove the path prefix before forwarding')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the change, write nothing')
            ->addOption('plan-file', null, InputOption::VALUE_REQUIRED, 'Where to write the plan');
    }

    protected function interact(InputInterface $input, OutputInterface $output): void
    {
        /** @var \Symfony\Component\Console\Helper\QuestionHelper $helper */
        $helper = $this->getHelper('question');
        if (null === $input->getOption('upstream')) {
            $instances = array_keys($this->config->read()['instances'] ?? []);
            $q = new Question(sprintf('Upstream instance (%s): ', implode(', ', $instances) ?: 'none registered yet'));
            $input->setOption('upstream', $helper->ask($input, $output, $q));
        }
        if (null === $input->getOption('path') && null === $input->getOption('path-pattern') && null === $input->getOption('host')) {
            $input->setOption('path', $helper->ask($input, $output, new Question('Path prefix (for example /blog): ')));
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = (string) $input->getArgument('name');
        $section = $this->config->read();
        $instances = $section['instances'] ?? [];

        $route = new Route(
            $name,
            (string) $input->getOption('upstream'),
            $input->getOption('path') ?: null,
            $input->getOption('path-pattern') ?: null,
            $input->getOption('host') ? strtolower((string) $input->getOption('host')) : null,
            array_values(array_map('strtoupper', (array) $input->getOption('method'))),
            $this->siteaccessValues($input),
            (int) $input->getOption('priority'),
            (string) $input->getOption('routing'),
            (bool) $input->getOption('strip-prefix'),
        );

        try {
            $table = RouteTable::fromConfig($section['routes'] ?? []);
            $table->add($route);
            $known = array_merge(array_keys($instances), ['legacy']);
            $table->validate($known);
        } catch (InvalidRouteTableException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return ExitCode::REFUSED;
        }

        if (Route::ROUTING_EDGE === $route->routing) {
            $identity = $instances[$route->upstream]['identity']['mode'] ?? 'assertion';
            if ('none' !== $identity) {
                $output->writeln(sprintf('<error>Route "%s" cannot be routed at the edge: instance "%s" needs identity (%s). Use --routing=bundle.</error>', $name, $route->upstream, $identity));

                return ExitCode::REFUSED;
            }
        }

        $section['routes'] = $table->toConfig();
        $steps = [['step' => 'config', 'file' => $this->config->path(), 'add_route' => [$name => $route->toArray()]]];
        if ($input->getOption('dry-run')) {
            $output->writeln(sprintf('Dry run: route "%s" would be added to %s:', $name, $this->config->path()));
            $output->write($this->config->render(['routes' => [$name => $route->toArray()]]));

            return ExitCode::OK;
        }

        $this->config->write($section);
        $plan = $this->plans->write('route:add', $name, $steps, 'ok', $input->getOption('plan-file'));
        $output->writeln(sprintf('Route "%s" added. Plan: %s', $name, $plan));

        return ExitCode::OK;
    }
}
