<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Exponential\MultiKernel\Edge\ConfigCheck;
use Exponential\MultiKernel\Edge\EdgeExporter;
use Exponential\MultiKernel\Edge\EdgeExportException;
use Exponential\MultiKernel\Edge\EdgeRoute;
use Exponential\MultiKernel\Routing\Route;
use Exponential\MultiKernel\Routing\RouteTable;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Generates web server configuration for the routes marked "edge" (decision 56, MKB-R09). Routes
 * are written in the matcher's order (priority, specificity, declaration), so the server picks the
 * same route the bundle would. Nothing is installed: --output writes a file, --check runs the
 * server's own config test on a throwaway copy.
 */
final class RouteExportCommand extends Command
{
    /** @var string */
    protected static $defaultName = 'exponential:kernel:route:export';

    /** @var string */
    protected static $defaultDescription = 'Generates Apache, nginx, Caddy or Velocity configuration for edge routes';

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
        $this->setHelp(Help::text('kernel:route:export'));
        $this
            ->addOption('server', null, InputOption::VALUE_REQUIRED, implode(', ', EdgeExporter::SERVERS), 'nginx')
            ->addOption('output', null, InputOption::VALUE_REQUIRED, 'Write to this file instead of printing')
            ->addOption('check', null, InputOption::VALUE_NONE, 'Run the server\'s config test on the result')
            ->addOption('plan-file', null, InputOption::VALUE_REQUIRED, 'Where to write the plan');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $server = (string) $input->getOption('server');
        $section = $this->config->read();
        $instances = $section['instances'] ?? [];
        try {
            $routes = self::edgeRoutes(RouteTable::fromConfig($section['routes'] ?? []), $instances);
            $text = (new EdgeExporter())->export($server, $routes);
        } catch (EdgeExportException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return ExitCode::REFUSED;
        }

        if (null !== $input->getOption('output')) {
            $file = (string) $input->getOption('output');
            (new Filesystem())->dumpFile($file, $text);
            $plan = $this->plans->write('route:export', $server, [['step' => 'write', 'file' => $file, 'routes' => \count($routes)]], 'ok', $input->getOption('plan-file'));
            $output->writeln(sprintf('Wrote %d edge route(s) for %s to %s. Plan: %s', \count($routes), $server, $file, $plan), OutputInterface::VERBOSITY_NORMAL);
        } elseif (!$input->getOption('check')) {
            $output->write($text);
        }

        if ($input->getOption('check')) {
            $result = (new ConfigCheck())->check($server, $routes);
            $output->writeln(sprintf('%s %s', $result['status'], $result['detail']));

            return 'FAIL' === $result['status'] ? ExitCode::ERROR : ('SKIP' === $result['status'] ? ExitCode::WARNINGS : ExitCode::OK);
        }

        return ExitCode::OK;
    }

    /**
     * The edge routes in match order.
     *
     * @param array<string, array<string, mixed>> $instances
     *
     * @return list<EdgeRoute>
     */
    public static function edgeRoutes(RouteTable $table, array $instances): array
    {
        $routes = $table->all();
        $order = array_keys($routes);
        usort($order, static fn (int $a, int $b): int => [$routes[$b]->priority, $routes[$b]->specificity(), $a] <=> [$routes[$a]->priority, $routes[$a]->specificity(), $b]);
        $out = [];
        foreach ($order as $i) {
            $route = $routes[$i];
            if (Route::ROUTING_EDGE !== $route->routing) {
                continue;
            }
            if (!isset($instances[$route->upstream])) {
                throw new EdgeExportException(sprintf('Route "%s": instance "%s" is not configured.', $route->name, $route->upstream));
            }
            $out[] = EdgeRoute::fromConfig($route, $instances[$route->upstream]);
        }

        return $out;
    }
}
