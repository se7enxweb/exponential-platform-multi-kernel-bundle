<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Exponential\MultiKernel\Remove\RemoveContext;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `exponential:kernel:status`: what each instance does right now (MKB-R19): its routes and how they
 * treat responses (prefix stripped, body rewritten or passed through as it is), and whether a
 * proxied upstream answers a connection. PHP 7.4 syntax apart from the attribute: every branch.
 */
final class KernelStatusCommand extends Command
{
    /**
     * @readonly
     */
    private ConfigFile $config;
    /** @var string */
    protected static $defaultName = 'exponential:kernel:status';

    /** @var string */
    protected static $defaultDescription = 'Shows the instances, how their routes treat responses and whether proxied upstreams answer';

    public function __construct(ConfigFile $config)
    {
        $this->config = $config;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(Help::text('kernel:status'));
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'table or json', 'table');
        $this->addOption('timeout', null, InputOption::VALUE_REQUIRED, 'Seconds to wait for each upstream', '2');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $section = $this->config->read();
        $timeout = max(0.1, (float) $input->getOption('timeout'));
        $rows = [];
        $down = 0;
        foreach ($section['instances'] ?? [] as $name => $i) {
            $routes = [];
            foreach ($section['routes'] ?? [] as $routeName => $r) {
                if (($r['upstream'] ?? null) !== $name) {
                    continue;
                }
                $treat = [];
                if (!empty($r['strip_prefix'])) {
                    $treat[] = 'prefix stripped';
                }
                $treat[] = !empty($r['rewrite_body']) ? 'body rewritten' : 'body as is';
                $routes[] = sprintf('%s %s%s [%s]', $routeName, $r['host'] ?? '', $r['path'] ?? ($r['path_pattern'] ?? ''), implode(', ', $treat));
            }
            $upstream = '-';
            if ('proxy' === ($i['mode'] ?? null)) {
                $address = RemoveContext::resolve((string) ($i['transport']['address'] ?? ''));
                $upstream = null === $address ? 'no address' : (self::reachable($address, $timeout) ? 'up' : 'down');
                if ('up' !== $upstream) {
                    ++$down;
                }
            }
            $rows[] = [
                'name' => (string) $name,
                'kernel' => ($i['kernel'] ?? '?') . ' ' . ($i['version'] ?? '*'),
                'mode' => (string) ($i['mode'] ?? '?'),
                'upstream' => $upstream,
                'assets' => (string) \count((array) ($i['asset_prefixes'] ?? [])),
                'routes' => [] === $routes ? '-' : implode("\n", $routes),
            ];
        }
        if ('json' === $input->getOption('format')) {
            $output->writeln((string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } elseif ([] === $rows) {
            $output->writeln('No kernel instances. Add one with exponential:kernel:add <kernel>.');
        } else {
            (new Table($output))->setHeaders(array_keys($rows[0]))->setRows(array_map('array_values', $rows))->render();
        }

        return 0 === $down ? ExitCode::OK : ExitCode::WARNINGS;
    }

    /** A connection to the transport address: unix:///path, tcp://host:port or http(s)://host[:port]. */
    public static function reachable(string $address, float $timeout): bool
    {
        $target = $address;
        if (0 === strpos($address, 'http://') || 0 === strpos($address, 'https://')) {
            $u = parse_url($address);
            $tls = 'https' === ($u['scheme'] ?? '');
            $target = ($tls ? 'tls://' : 'tcp://') . ($u['host'] ?? '127.0.0.1') . ':' . ($u['port'] ?? ($tls ? 443 : 80));
        } elseif (0 === strpos($address, 'unix://')) {
            $target = 'unix://' . substr($address, \strlen('unix://'));
        }
        $socket = @stream_socket_client($target, $errno, $error, $timeout);
        if (false === $socket) {
            return false;
        }
        fclose($socket);

        return true;
    }
}
