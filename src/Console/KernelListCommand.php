<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;

final class KernelListCommand extends Command
{
    /** @var string */
    protected static $defaultName = 'exponential:kernel:list';

    /** @var string */
    protected static $defaultDescription = 'Lists the kernel instances of this site';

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
        $this->setHelp(Help::text('kernel:list'));
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'table, json or yaml', 'table');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $section = $this->config->read();
        $rows = [];
        foreach ($section['instances'] ?? [] as $name => $i) {
            $mounts = [];
            foreach ($section['routes'] ?? [] as $routeName => $r) {
                if (($r['upstream'] ?? null) === $name) {
                    $mounts[] = ($r['host'] ?? '') . ($r['path'] ?? ($r['path_pattern'] ?? ''));
                }
            }
            $fallback = array_search($name, $section['routing']['fallback'] ?? [], true);
            $rows[] = [
                'name' => (string) $name,
                'kernel' => $i['kernel'] ?? '?',
                'version' => (string) ($i['version'] ?? '*'),
                'mode' => ($i['mode'] ?? '?') . (isset($i['mode_reason']) ? ' (' . $i['mode_reason'] . ')' : ''),
                'mounts' => implode(' ', $mounts) ?: '-',
                'fallback' => false === $fallback ? '-' : (string) ((int) $fallback + 1),
                'transport' => 'proxy' === ($i['mode'] ?? null) ? ($i['transport']['type'] ?? 'fastcgi') : '-',
                'identity' => $i['identity']['mode'] ?? 'assertion',
            ];
        }
        if ($this->legacy) {
            $rows[] = ['name' => 'legacy', 'kernel' => 'legacy', 'version' => '-', 'mode' => 'in-process (legacy bridge)', 'mounts' => '-', 'fallback' => 'last', 'transport' => '-', 'identity' => 'shared session'];
        }

        switch ($input->getOption('format')) {
            case 'json':
                $output->writeln((string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                break;
            case 'yaml':
                $output->write(Yaml::dump($rows, 3, 4));
                break;
            default:
                [] === $rows
                    ? $output->writeln('No kernel instances. Add one with exponential:kernel:add <kernel>.')
                    : (new Table($output))->setHeaders(array_keys($rows[0]))->setRows(array_map('array_values', $rows))->render();
                break;
        }

        return ExitCode::OK;
    }
}
