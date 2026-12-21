<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Exponential\MultiKernel\Routing\RequestContext;
use Exponential\MultiKernel\Routing\RouteMatcher;
use Exponential\MultiKernel\Routing\RouteTable;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;

final class RouteMatchCommand extends Command
{
    use SiteaccessOptionTrait;
    /** @var string */
    protected static $defaultName = 'exponential:kernel:route:match';

    /** @var string */
    protected static $defaultDescription = 'Shows which route and upstream would serve a URL (no side effects)';

    /**
     * @readonly
     */
    private ConfigFile $config;

    public function __construct(ConfigFile $config)
    {
        $this->config = $config;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(Help::text('kernel:route:match'));
        $this
            ->addArgument('url', InputArgument::REQUIRED, 'A URL or a path')
            ->addOption('method', null, InputOption::VALUE_REQUIRED, 'HTTP method', 'GET')
            ->addOption('host', null, InputOption::VALUE_REQUIRED, 'Host (defaults to the URL host)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'text, json or yaml', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $table = RouteTable::fromConfig($this->config->read()['routes'] ?? []);
        $context = RequestContext::fromUrl(
            (string) $input->getArgument('url'),
            (string) $input->getOption('method'),
            $input->getOption('host'),
            $this->siteaccessValues($input)[0] ?? null,
        );
        $result = (new RouteMatcher($table))->match($context);

        switch ($input->getOption('format')) {
            case 'json':
                $output->writeln((string) json_encode($result->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                break;
            case 'yaml':
                $output->write(Yaml::dump($result->toArray(), 4, 4));
                break;
            default:
                $output->writeln(sprintf('%s %s%s', $context->method, $context->host, $context->path));
                if ($result->isMatch() && null !== $result->winner) {
                    $output->writeln(sprintf('  winner:   %s -> %s (%s routing)', $result->winner->name, $result->winner->upstream, $result->winner->routing));
                } else {
                    $output->writeln('  winner:   none (the platform serves it)');
                }
                foreach ($result->losers as $loser) {
                    $output->writeln(sprintf('  lost:     %s: %s', $loser->route->name, $loser->reason));
                }
        }

        return ExitCode::OK;
    }
}
