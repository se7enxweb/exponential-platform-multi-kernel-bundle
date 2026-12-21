<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Exponential\MultiKernel\Routing\RouteTable;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;

final class RouteListCommand extends Command
{
    /** @var string */
    protected static $defaultName = 'exponential:kernel:route:list';

    /** @var string */
    protected static $defaultDescription = 'Lists the multi-kernel routes in match order';

    /**
     * @readonly
     */
    private ConfigFile $config;
    /**
     * @readonly
     */
    private bool $legacy;

    public function __construct(ConfigFile $config, bool $legacy = false)
    {
        $this->config = $config;
        $this->legacy = $legacy;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(Help::text('kernel:route:list'));
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'table, json or yaml', 'table');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $section = $this->config->read();
        $table = RouteTable::fromConfig($section['routes'] ?? []);
        $instances = $section['instances'] ?? [];

        $rows = [];
        $routes = $table->all();
        $order = array_keys($routes);
        usort($order, static fn (int $a, int $b): int => [$routes[$b]->priority, $routes[$b]->specificity(), $a] <=> [$routes[$a]->priority, $routes[$a]->specificity(), $b]);
        foreach ($order as $i) {
            $r = $routes[$i];
            $match = array_filter([
                null !== $r->host ? 'host=' . $r->host : null,
                null !== $r->path ? 'path=' . $r->path : null,
                null !== $r->pathPattern ? 'pattern=' . $r->pathPattern : null,
                [] !== $r->methods ? 'methods=' . implode('|', $r->methods) : null,
                [] !== $r->siteaccess ? 'siteaccess=' . implode('|', $r->siteaccess) : null,
            ]);
            $instance = $instances[$r->upstream] ?? [];
            $rows[] = [
                'name' => $r->name,
                'priority' => $r->priority,
                'match' => implode(' ', $match),
                'upstream' => $r->upstream,
                'kernel' => $instance['kernel'] ?? ('legacy' === $r->upstream ? 'legacy' : '?'),
                'mode' => $instance['mode'] ?? ('legacy' === $r->upstream ? 'in-process' : '?'),
                'routing' => $r->routing,
            ];
        }
        if ($this->legacy) {
            // Legacy answers through the legacy bridge's fallback router, after every route here.
            $rows[] = ['name' => '(legacy fallback)', 'priority' => -255, 'match' => '* (catch-all of the platform router)', 'upstream' => 'legacy', 'kernel' => 'legacy', 'mode' => 'in-process', 'routing' => 'platform'];
        }

        switch ($input->getOption('format')) {
            case 'json':
                $output->writeln((string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                break;
            case 'yaml':
                $output->write(Yaml::dump($rows, 3, 4));
                break;
            default:
                if ([] === $rows) {
                    $output->writeln('No multi-kernel routes. Add one with exponential:kernel:route:add.');
                    break;
                }
                (new Table($output))->setHeaders(array_keys($rows[0]))->setRows(array_map('array_values', $rows))->render();
        }

        return ExitCode::OK;
    }
}
