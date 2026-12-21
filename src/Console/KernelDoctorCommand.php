<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Exponential\MultiKernel\Compatibility\CompatibilityChecker;
use Exponential\MultiKernel\Compatibility\CompatibilityMatrix;
use Exponential\MultiKernel\Compatibility\ModeRefusedException;
use Exponential\MultiKernel\Compatibility\UnsupportedKernelException;
use Exponential\MultiKernel\Doctor\AdvisoryDrift;
use Exponential\MultiKernel\Doctor\AdvisoryReference;
use Exponential\MultiKernel\Doctor\BundledVersions;
use Exponential\MultiKernel\Doctor\PrincipleCheck;
use Exponential\MultiKernel\Doctor\RouteLint;
use Exponential\MultiKernel\Doctor\VendorIsolation;
use Exponential\MultiKernel\Routing\InvalidRouteTableException;
use Exponential\MultiKernel\Routing\RouteTable;
use Exponential\MultiKernel\Run\PhpBinary;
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
    /**
     * @readonly
     */
    private ?\Exponential\MultiKernel\Identity\OAuth\Discovery $discovery = null;

    public function __construct(
        ConfigFile $config,
        CompatibilityChecker $checker,
        string $line,
        string $projectDir,
        ?\Exponential\MultiKernel\Identity\OAuth\Discovery $discovery = null
    ) {
        $this->config = $config;
        $this->checker = $checker;
        $this->line = $line;
        $this->projectDir = $projectDir;
        $this->discovery = $discovery;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(Help::text('kernel:doctor'));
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

        foreach (AdvisoryDrift::check($this->projectDir . '/composer.json', AdvisoryReference::effective($this->projectDir)) as $finding) {
            $report('warning', sprintf('Composer advisory ignore %s (%s): %s. Fix: keep only entries that name the 7x fork release with the fix; refresh the reference list from the nexus projects (exponential:kernel:advisories:refresh).', $finding['id'], $finding['kind'], $finding['detail']));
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

        try {
            $profiles = (new \Exponential\MultiKernel\Profile\ProfileLoader())->installed($this->projectDir);
        } catch (\Exponential\MultiKernel\Profile\InvalidProfileException $e) {
            $report('error', $e->getMessage());
            $profiles = [];
        }

        $proxiedRoots = [];
        foreach ($instances as $name => $i) {
            if ('proxy' === ($i['mode'] ?? null) && !empty($i['root'])) {
                $proxiedRoots[(string) $name] = (string) $i['root'];
            }
        }
        foreach (VendorIsolation::check($this->projectDir, $proxiedRoots) as $finding) {
            $report('error', sprintf('Instance "%s" is proxied, but the platform autoloader loads %s from it (%s). A proxied target keeps its own vendor/ (MKB-R02). Fix: remove that autoload entry or package from the platform\'s composer.json and run composer dump-autoload.', $finding['instance'], $finding['path'], $finding['entry']));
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
                    'Instance "%s" runs %s, but %s would be chosen now (%s). Fix: exponential:kernel:remove %1$s (keeps the data), then exponential:kernel:add %s --name=%s --set reconfigure=1',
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
            $profile = $profiles[(string) ($i['kernel'] ?? '')] ?? null;
            if (null !== $profile) {
                $state = $profile->lifecycle((string) ($i['version'] ?? ''));
                if ('deprecated' === $state) {
                    $report('warning', sprintf('Instance "%s": %s %s is deprecated in profile %s; plan the upgrade.', $name, $i['kernel'], $i['version'] ?? '?', $profile->name()));
                } elseif ('removed' === $state || 'unknown' === $state) {
                    $report('error', sprintf('Instance "%s": %s %s is %s in profile %s.', $name, $i['kernel'], $i['version'] ?? '?', 'removed' === $state ? 'removed' : 'not listed', $profile->name()));
                }
                $last = $profile->lastConformance();
                if ('fail' === ($last['result'] ?? null)) {
                    $report('warning', sprintf('Profile %s: the last weekly conformance run failed (%s, upstream %s).', $profile->name(), $last['date'] ?? '?', $last['upstream_version'] ?? '?'));
                }
            }
            if ('oidc' === ($i['identity']['mode'] ?? null) && null !== $this->discovery) {
                $issuer = \Exponential\MultiKernel\Remove\RemoveContext::resolve((string) ($i['identity']['issuer'] ?? ''));
                if (null === $issuer) {
                    $report('error', sprintf('Instance "%s": identity oidc has no issuer (set EXP_MKB_OAUTH_ISSUER or identity.issuer).', $name));
                } else {
                    try {
                        $metadata = $this->discovery->fetch($issuer)['metadata'];
                        if (!$metadata->oidc()) {
                            $report('error', sprintf('Instance "%s": %s offers OAuth but not OpenID Connect yet (missing %s). Fix: an Exponential with OpenID Connect, or --identity=oauth.', $name, $issuer, implode(', ', $metadata->missingForOidc())));
                        }
                    } catch (\InvalidArgumentException $e) {
                        $report('error', sprintf('Instance "%s": %s', $name, $e->getMessage()));
                    }
                }
            }
            if ('proxy' === ($i['mode'] ?? null) && 'fastcgi' === ($i['transport']['type'] ?? 'fastcgi')) {
                foreach (self::poolPhpFindings((string) $i['kernel'], (string) ($i['version'] ?? '*'), $i['options']['pool_php'] ?? null, '', $this->checker->extendedVersions()) as [$level, $message]) {
                    $report($level, sprintf('Instance "%s": %s', $name, $message));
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

    /**
     * The pool's PHP: set, installed, and new enough for the kernel (kernel:run and the pool use it).
     *
     * @param mixed        $poolPhp
     * @param list<string> $extended enabled prepared versions
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function poolPhpFindings(string $kernel, string $version, $poolPhp, string $root = '', array $extended = []): array
    {
        if (null === $poolPhp || '' === $poolPhp) {
            return [['warning', 'no pool_php recorded; kernel:run uses the platform\'s PHP. Fix: set options.pool_php in config/packages/exponential_multi_kernel.yaml, then exponential:kernel:system:apply <name> --pool-php=<version>']];
        }
        $poolPhp = (string) $poolPhp;
        $out = [];
        try {
            PhpBinary::find($poolPhp, $root);
        } catch (\RuntimeException $e) {
            $out[] = ['error', sprintf('pool PHP %s is not installed. Fix: install it, or set options.pool_php to an installed version and run exponential:kernel:system:apply <name> --pool-php=<version>', $poolPhp)];
        }
        try {
            $floor = CompatibilityMatrix::kernelVersion($kernel, $version, $extended)['php'];
        } catch (\InvalidArgumentException $e) {
            $floor = null;
        }
        if (null !== $floor && version_compare($poolPhp, $floor, '<')) {
            $out[] = ['error', sprintf('pool PHP %s is older than %s %s needs (%s+)', $poolPhp, $kernel, $version, $floor)];
        }

        return $out;
    }
}
