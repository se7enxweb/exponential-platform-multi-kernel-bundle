<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Exponential\MultiKernel\Compatibility\CompatibilityChecker;
use Exponential\MultiKernel\Compatibility\ModeRefusedException;
use Exponential\MultiKernel\Compatibility\UnsupportedKernelException;
use Exponential\MultiKernel\Doctor\BundledVersions;
use Exponential\MultiKernel\Doctor\PrincipleCheck;
use Exponential\MultiKernel\Doctor\RouteLint;
use Exponential\MultiKernel\Routing\InvalidRouteTableException;
use Exponential\MultiKernel\Routing\RouteTable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Report only: it never changes anything, and prints the command that would fix each item. */
final class KernelDoctorCommand extends Command
{
    /** @var string */
    protected static $defaultName = 'exponential:kernel:doctor';

    /** @var string */
    protected static $defaultDescription = 'Checks the multi-kernel setup and prints how to fix each finding';

    /**
     * @readonly
     */
    private ConfigFile $config;
    /**
     * @readonly
     */
    private CompatibilityChecker $checker;
    /**
     * @readonly
     */
    private string $line;
    /**
     * @readonly
     */
    private string $projectDir;
    public function __construct(
        ConfigFile $config,
        CompatibilityChecker $checker,
        string $line,
        string $projectDir
    ) {
        $this->config = $config;
        $this->checker = $checker;
        $this->line = $line;
        $this->projectDir = $projectDir;
        parent::__construct();
    }
    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::OPTIONAL, 'Only this instance');
    }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errors = 0;
        $warnings = 0;
        $report = static function (string $level, string $message) use ($output, &$errors, &$warnings): void {
            'error' === $level ? ++$errors : ++$warnings;
            $output->writeln(sprintf('%s %s', 'error' === $level ? '<error>ERROR</error>' : '<comment>WARN</comment> ', $message));
        };

        // The principle check.
        foreach (PrincipleCheck::checkInstalled($this->projectDir . '/vendor/composer/installed.json') as $package => $violations) {
            $report('error', sprintf('Platform package %s requires %s. No platform package may require a foreign kernel, the bundle or a bridge.', $package, implode(', ', $violations)));
        }

        $section = $this->config->read();
        $instances = $section['instances'] ?? [];
        $only = $input->getArgument('name');

        try {
            $table = RouteTable::fromConfig($section['routes'] ?? [], array_merge(array_keys($instances), ['legacy']));
            foreach (RouteLint::check($table, $instances) as $problem) {
                $report('warning', $problem . ' Fix: exponential:kernel:route:remove or :add with another priority.');
            }
        } catch (InvalidRouteTableException $e) {
            $report('error', $e->getMessage());
        }

        foreach ($instances as $name => $i) {
            if (null !== $only && $only !== $name) {
                continue;
            }
            try {
                $decision = $this->checker->decide($this->line, (string) $i['kernel'], (string) ($i['version'] ?? '*'));
            } catch (UnsupportedKernelException|ModeRefusedException $e) {
                $report('error', sprintf('Instance "%s": %s', $name, $e->getMessage()));
                continue;
            }
            if ($decision->mode !== ($i['mode'] ?? null) && 'forced' !== ($i['mode_reason'] ?? null)) {
                $report('warning', sprintf(
                    'Instance "%s" runs %s, but %s would be chosen now (%s). Fix: exponential:kernel:add %s --name=%s --reconfigure',
                    $name,
                    $i['mode'] ?? '?',
                    $decision->mode,
                    $decision->detail,
                    $i['kernel'],
                    $name,
                ));
            }
            if ('in-process' === ($i['mode'] ?? null) && !empty($i['root'])) {
                foreach (BundledVersions::compare((string) $i['kernel'], (string) $i['root'], $this->projectDir . '/vendor/composer/installed.json') as $row) {
                    if ('different-major' === $row['status']) {
                        $report('warning', sprintf('Instance "%s" ships %s %s, but the platform\'s %s is the copy that loads (bundled library). Check that %s works with it, or run it in proxy mode.', $name, $row['package'], $row['bundled'], $row['platform'], $i['kernel']));
                    } elseif ($output->isVerbose()) {
                        $output->writeln(sprintf('INFO  Instance "%s": bundled %s %s, platform %s (%s).', $name, $row['package'], $row['bundled'], $row['platform'], $row['status']));
                    }
                }
            }
            if ('proxy' === ($i['mode'] ?? null) && 'assertion' === ($i['identity']['mode'] ?? 'assertion') && empty($i['identity']['keys'])) {
                $report('error', sprintf('Instance "%s" signs identities but has no keys. Fix: set identity.keys to an expSecrets or env reference.', $name));
            }
        }

        if (0 === $errors && 0 === $warnings) {
            $output->writeln('PASS: no findings.');

            return ExitCode::OK;
        }
        $output->writeln(sprintf('%d error(s), %d warning(s).', $errors, $warnings));

        return $errors > 0 ? ExitCode::ERROR : ExitCode::WARNINGS;
    }
}
