<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Exponential\MultiKernel\Add\AddRefusedException;
use Exponential\MultiKernel\Add\AddStep;
use Exponential\MultiKernel\Add\StepRunner;
use Exponential\MultiKernel\Remove\InstanceData;
use Exponential\MultiKernel\Remove\MoveIntoBackup;
use Exponential\MultiKernel\Remove\RemoveContext;
use Exponential\MultiKernel\Remove\RemoveStepProviderInterface;
use Exponential\MultiKernel\Routing\InvalidRouteTableException;
use Exponential\MultiKernel\Routing\RouteTable;
use Exponential\MultiKernel\System\FpmPoolGenerator;
use Exponential\MultiKernel\System\SystemApplier;
use Exponential\MultiKernel\System\TableStoreInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Filesystem\Filesystem;

/**
 * `exponential:kernel:remove <name>`: takes an instance out of the platform.
 *
 * By default (--keep-data) only the registration goes: the instance, its routes and its place in
 * the fallback chain. Files, tables, the PHP-FPM pool and Composer packages stay.
 *
 * --purge also takes the data, and always backs it up first into
 * var/multi-kernel/backup/<time>-<name>/: the configuration file, a dump of the instance's tables,
 * then its directories are moved there, and with --apply-system its installed pool file. Nothing
 * is deleted outright, every step is undone if a later one fails, and the name has to be typed
 * back (or given with --confirm-name next to --yes).
 */
final class KernelRemoveCommand extends Command
{
    /** @var string */
    protected static $defaultName = 'exponential:kernel:remove';

    /** @var string */
    protected static $defaultDescription = 'Removes a foreign kernel instance (keeps its data unless --purge)';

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
    private string $projectDir;
    /**
     * @readonly
     */
    private ?TableStoreInterface $tables = null;
    /**
     * @readonly
     */
    private ?SystemApplier $system = null;
    /**
     * @readonly
     */
    private ?\Closure $clock = null;
    /**
     * @var iterable<RemoveStepProviderInterface>
     *
     * @readonly
     */
    private iterable $providers = [];

    /**
     * @param iterable<RemoveStepProviderInterface> $providers
     */
    public function __construct(
        ConfigFile $config,
        PlanWriter $plans,
        string $projectDir,
        ?TableStoreInterface $tables = null,
        ?SystemApplier $system = null,
        ?\Closure $clock = null,
        iterable $providers = []
    ) {
        $this->config = $config;
        $this->plans = $plans;
        $this->projectDir = $projectDir;
        $this->tables = $tables;
        $this->system = $system;
        $this->clock = $clock;
        $this->providers = $providers;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(Help::text('kernel:remove'));
        $this
            ->setName((string) self::$defaultName)
            ->setDescription((string) self::$defaultDescription)
            ->addArgument('name', InputArgument::REQUIRED, 'Instance name')
            ->addOption('keep-data', null, InputOption::VALUE_NONE, 'Remove the registration only (the default)')
            ->addOption('purge', null, InputOption::VALUE_NONE, 'Also remove the instance\'s directories and tables, after backing them up')
            ->addOption('refuse-if-data', null, InputOption::VALUE_NONE, 'Change nothing and exit 2 when the instance still has directories or tables')
            ->addOption('apply-system', null, InputOption::VALUE_NONE, 'With --purge: also take the installed PHP-FPM pool out and reload PHP-FPM')
            ->addOption('db-dsn', null, InputOption::VALUE_REQUIRED, 'Database URL of the instance\'s tables, or env:<VAR>', 'env:DATABASE_URL')
            ->addOption('site', null, InputOption::VALUE_REQUIRED, 'Site name used in the pool name (default: the project directory name)')
            ->addOption('confirm-name', null, InputOption::VALUE_REQUIRED, 'With --purge --yes: the instance name again')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the plan and change nothing')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Do not ask for confirmation')
            ->addOption('plan-file', null, InputOption::VALUE_REQUIRED, 'Where to write the plan');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = (string) $input->getArgument('name');
        $purge = (bool) $input->getOption('purge');
        if ($purge && $input->getOption('keep-data')) {
            $output->writeln('<error>--purge and --keep-data exclude each other.</error>');

            return ExitCode::REFUSED;
        }
        if ($input->getOption('apply-system') && !$purge) {
            $output->writeln('<error>--apply-system takes the pool out, which is data: use it with --purge.</error>');

            return ExitCode::REFUSED;
        }
        $section = $this->config->read();
        $instances = $section['instances'] ?? [];
        if ('legacy' === $name) {
            $output->writeln('<error>Legacy is not an added instance; it leaves the chain when the legacy bridge is uninstalled or `legacy: false` is set.</error>');

            return ExitCode::REFUSED;
        }
        if (!isset($instances[$name])) {
            $output->writeln(sprintf('<error>Unknown instance "%s".</error>', $name));

            return ExitCode::REFUSED;
        }
        $instance = $instances[$name];
        $kernel = (string) ($instance['kernel'] ?? '');
        $others = $instances;
        unset($others[$name]);

        // 1. What the instance has (read only).
        $data = InstanceData::paths($kernel, $name, $instance, $this->projectDir, $others);
        $prefix = (string) ($instance['options']['table_prefix'] ?? '');
        $dsn = self::resolveDsn((string) $input->getOption('db-dsn'));
        $tables = [];
        $found = null;
        $tablesNote = 'none with a prefix (a database of its own is never dropped)';
        if ('' !== $prefix) {
            $found = null !== $dsn && null !== $this->tables ? $this->tables->tablesWithPrefix($dsn, $prefix) : null;
            if (null === $found) {
                $tablesNote = sprintf('unknown: prefix "%s", the database could not be reached', $prefix);
            } else {
                $tables = $found;
                $tablesNote = sprintf('%d with prefix "%s"', \count($tables), $prefix);
            }
        }
        $now = null !== $this->clock ? ($this->clock)() : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $backup = sprintf('%s/var/multi-kernel/backup/%s-%s', rtrim($this->projectDir, '/'), $now->format('Ymd\THis\Z'), preg_replace('/[^a-z0-9_.-]+/i', '-', $name));
        $context = new RemoveContext($name, $kernel, $instance, $this->projectDir, $backup, self::resolveDsn('env:DATABASE_URL'), $this->tables);
        $bridgeData = [];
        $bridges = [];
        foreach ($this->providers as $provider) {
            if ($provider->supports($kernel)) {
                $bridges[] = $provider;
                $bridgeData = array_merge($bridgeData, $provider->describe($context));
            }
        }
        if ($context->tablesHandled) {
            // The bridge knows where the tables live (a database of the instance's own).
            $tables = [];
            $found = [];
            $tablesNote = 'with the bridge (below)';
        }
        $hasData = [] !== $data['inside'] || [] !== $tables || [] !== $bridgeData;
        // --refuse-if-data also counts what a purge would leave alone.
        $anyData = $hasData || [] !== $data['outside'] || [] !== $data['shared'];

        $output->writeln(sprintf('Instance:    %s (%s %s, %s)', $name, $kernel, $instance['version'] ?? '*', $instance['mode'] ?? '?'));
        foreach ($data['inside'] as $p) {
            $output->writeln('Directory:   ' . $p);
        }
        foreach ($data['outside'] as $p) {
            $output->writeln('Outside:     ' . $p . ' (outside the project: the directory stays; only what a bridge lists below is taken)');
        }
        foreach ($data['shared'] as $p) {
            $output->writeln('Shared:      ' . $p . ' (holds another instance: left alone)');
        }
        $output->writeln('Tables:      ' . $tablesNote);
        foreach ($bridgeData as $line) {
            $output->writeln('Bridge:      ' . $line);
        }

        if ($input->getOption('refuse-if-data') && ($anyData || ('' !== $prefix && null === $found))) {
            $output->writeln(sprintf('<error>Instance "%s" still has data; nothing changed (--refuse-if-data).</error>', $name));

            return ExitCode::REFUSED;
        }
        if ($purge && '' !== $prefix && null === $found) {
            $output->writeln('<error>--purge needs the tables listed and backed up first: pass --db-dsn (or set DATABASE_URL) for a database that can be reached.</error>');

            return ExitCode::REFUSED;
        }

        // 2. The new configuration: no instance, no routes to it, not in the fallback chain.
        $routes = [];
        $removedRoutes = [];
        foreach ($section['routes'] ?? [] as $routeName => $route) {
            if (($route['upstream'] ?? null) === $name) {
                $removedRoutes[] = (string) $routeName;
            } else {
                $routes[$routeName] = $route;
            }
        }
        try {
            RouteTable::fromConfig($routes)->validate(array_merge(array_keys($others), ['legacy']));
        } catch (InvalidRouteTableException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return ExitCode::REFUSED;
        }
        $new = $section;
        unset($new['instances'][$name]);
        $new['routes'] = $routes;
        if (isset($new['routing']['fallback'])) {
            $new['routing']['fallback'] = array_values(array_filter($new['routing']['fallback'], static fn ($n): bool => $n !== $name));
        }

        $configFile = $this->config;
        $previous = (string) file_get_contents($configFile->path());
        $fs = new Filesystem();
        $steps = [];

        if ($purge) {
            $store = $this->tables;
            $manifest = [
                'instance' => [$name => $instance],
                'routes' => array_intersect_key($section['routes'] ?? [], array_flip($removedRoutes)),
                'directories' => [],
                'tables' => $tables,
                'time' => $now->format(\DATE_ATOM),
            ];
            foreach ($data['inside'] as $p) {
                $manifest['directories'][$p] = 'files' . substr($p, \strlen(rtrim((string) (realpath($this->projectDir) ?: $this->projectDir), '/')));
            }
            $steps[] = new AddStep(
                'backup',
                sprintf('back up the configuration%s into %s', [] !== $tables ? sprintf(' and %d tables', \count($tables)) : '', $backup),
                ['directory' => $backup, 'tables' => $tables],
                static function () use ($fs, $backup, $configFile, $tables, $store, $dsn, $manifest): void {
                    if (is_dir($backup)) {
                        throw new \RuntimeException($backup . ' exists already.');
                    }
                    $fs->mkdir($backup, 0700);
                    $fs->copy($configFile->path(), $backup . '/exponential_multi_kernel.yaml');
                    if ([] !== $tables && null !== $store) {
                        $store->dump((string) $dsn, $tables, $backup . '/tables.sql');
                    }
                    $fs->dumpFile($backup . '/manifest.json', (string) json_encode($manifest, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));
                },
            );
        }

        $steps[] = new AddStep(
            'config',
            sprintf('remove "%s"%s from %s', $name, [] !== $removedRoutes ? ' and routes ' . implode(', ', $removedRoutes) : '', $configFile->path()),
            ['file' => $configFile->path(), 'routes' => $removedRoutes],
            static function () use ($configFile, $new): void {
                $configFile->write($new);
            },
            static function () use ($configFile, $previous): void {
                file_put_contents($configFile->path(), $previous);
            },
        );

        if ($purge && $input->getOption('apply-system')) {
            if ('proxy' !== ($instance['mode'] ?? null) || empty($instance['options']['pool_php'])) {
                $output->writeln('--apply-system: the instance has no pool PHP recorded; no pool is taken out.');
            } elseif (null === $this->system) {
                $output->writeln('<error>--apply-system is not available here.</error>');

                return ExitCode::REFUSED;
            } else {
                try {
                    $steps = array_merge($steps, $this->system->poolRemoveSteps(
                        FpmPoolGenerator::poolName((string) ($input->getOption('site') ?? basename($this->projectDir)), $name),
                        (string) $instance['options']['pool_php'],
                        $backup,
                    ));
                } catch (\RuntimeException $e) {
                    $output->writeln('<error>--apply-system: ' . $e->getMessage() . '</error>');

                    return ExitCode::REFUSED;
                }
            }
        }

        if ($purge) {
            try {
                foreach ($bridges as $provider) {
                    $steps = array_merge($steps, $provider->removeSteps($context));
                }
            } catch (AddRefusedException $e) {
                $output->writeln('<error>' . $e->getMessage() . '</error>');

                return ExitCode::REFUSED;
            }
            // What kernel:add wrote under var/: the generated system files and the signing keys.
            $var = rtrim($this->projectDir, '/') . '/var/multi-kernel';
            $generated = [$var . '/system/' . $name => 'var/system/' . $name];
            foreach (glob($var . '/secrets/' . $name . '-*') ?: [] as $secret) {
                $generated[$secret] = 'var/secrets/' . basename($secret);
            }
            $step = MoveIntoBackup::step($context, 'generated', 'move the generated pool file and the signing keys into the backup', $generated);
            if (null !== $step) {
                $steps[] = $step;
            }
        }

        if ($purge && [] !== $data['inside']) {
            $moves = [];
            foreach ($manifest['directories'] as $from => $rel) {
                $moves[$from] = $backup . '/' . $rel;
            }
            $steps[] = new AddStep(
                'files',
                sprintf('move %d %s into the backup', \count($moves), 1 === \count($moves) ? 'directory' : 'directories'),
                ['move' => $moves],
                static function () use ($fs, $moves): void {
                    foreach ($moves as $from => $to) {
                        $fs->mkdir(\dirname($to), 0700);
                        $fs->rename($from, $to);
                    }
                },
                static function () use ($fs, $moves): void {
                    foreach ($moves as $from => $to) {
                        if (is_dir($to) && !file_exists($from)) {
                            $fs->rename($to, $from);
                        }
                    }
                },
            );
        }

        if ($purge && [] !== $tables) {
            $store = $this->tables;
            $steps[] = new AddStep(
                'tables',
                sprintf('drop %d tables with prefix "%s" (dumped in the backup)', \count($tables), $prefix),
                ['drop' => $tables],
                static function () use ($store, $dsn, $tables): void {
                    $store->drop((string) $dsn, $tables);
                },
                static function () use ($store, $dsn, $backup): void {
                    $store->restore((string) $dsn, $backup . '/tables.sql');
                },
            );
        }

        $output->writeln($purge ? 'Purge:       the data goes, after a backup' : 'Keep data:   files, tables, pool and Composer packages stay');
        $output->writeln('Steps:');
        foreach ($steps as $i => $step) {
            $output->writeln(sprintf('  %d. %-9s %s', $i + 1, $step->name, $step->summary));
        }
        foreach ($context->notes as $note) {
            $output->writeln('Note:        ' . $note);
        }
        if (!$purge && $hasData) {
            $output->writeln('The data stays in place; `--purge` would back it up and take it out.');
        }
        $planSteps = array_map(static fn (AddStep $s): array => ['step' => $s->name, 'summary' => $s->summary] + $s->plan, $steps);
        if ($input->getOption('dry-run')) {
            $output->writeln('Dry run: nothing changed, no plan file written.');

            return ExitCode::OK;
        }

        // 3. Confirmation.
        /** @var \Symfony\Component\Console\Helper\QuestionHelper $helper */
        $helper = $this->getHelper('question');
        if ($purge) {
            if ($input->getOption('yes')) {
                if ($input->getOption('confirm-name') !== $name) {
                    $output->writeln(sprintf('<error>--purge with --yes needs --confirm-name=%s.</error>', $name));

                    return ExitCode::REFUSED;
                }
            } elseif (!$input->isInteractive()) {
                $output->writeln(sprintf('<error>--purge without a terminal needs --yes --confirm-name=%s.</error>', $name));

                return ExitCode::REFUSED;
            } elseif ($name !== $helper->ask($input, $output, new Question(sprintf('Type "%s" to purge it: ', $name)))) {
                $output->writeln('Nothing changed.');

                return ExitCode::REFUSED;
            }
        } elseif (!$input->getOption('yes')) {
            if (!$input->isInteractive()) {
                $output->writeln('<error>Without a terminal, pass --yes.</error>');

                return ExitCode::REFUSED;
            }
            if (!$helper->ask($input, $output, new ConfirmationQuestion(sprintf('Remove "%s"? [y/N] ', $name), false))) {
                $output->writeln('Nothing changed.');

                return ExitCode::REFUSED;
            }
        }

        // 4. Apply.
        $runner = new StepRunner();
        $result = $runner->run($steps);
        $planSteps[] = ['step' => 'log', 'entries' => $runner->log];
        if (!$result->ok) {
            $plan = $this->plans->write('kernel:remove', $name, $planSteps, $result->rollbackComplete ? 'rolled-back' : 'rollback-incomplete', $input->getOption('plan-file'));
            $output->writeln(sprintf('<error>Step "%s" failed: %s</error>', $result->failedStep, $result->error));
            $output->writeln(sprintf('%s. Plan: %s', $result->rollbackComplete ? 'Rolled back' : 'Rollback incomplete; see the plan for manual steps', $plan));

            return $result->rollbackComplete ? ExitCode::ROLLED_BACK : ExitCode::ROLLBACK_INCOMPLETE;
        }
        $plan = $this->plans->write('kernel:remove', $name, $planSteps, $purge ? 'purged' : 'removed', $input->getOption('plan-file'));
        $output->writeln(sprintf('%s "%s". Plan: %s', $purge ? 'Purged' : 'Removed', $name, $plan));
        if ($purge) {
            $output->writeln('Backup: ' . $backup . ' (delete it when it is no longer needed)');
        }
        if ([] === $others) {
            $output->writeln('No instances are left; the bundle stays registered until it is removed with Composer.');
        }

        return ExitCode::OK;
    }

    private static function resolveDsn(string $value): ?string
    {
        if (0 === strncmp($value, 'env:', strlen('env:'))) {
            $env = $_SERVER[substr($value, 4)] ?? $_ENV[substr($value, 4)] ?? getenv((string) substr($value, 4));

            return \is_string($env) && '' !== $env ? $env : null;
        }

        return '' === $value ? null : $value;
    }
}
