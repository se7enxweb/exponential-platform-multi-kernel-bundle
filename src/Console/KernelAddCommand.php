<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Console;

use Exponential\MultiKernel\Add\AddContext;
use Exponential\MultiKernel\Add\AddRefusedException;
use Exponential\MultiKernel\Add\AddStep;
use Exponential\MultiKernel\Add\AddStepProviderInterface;
use Exponential\MultiKernel\Add\StepRunner;
use Exponential\MultiKernel\Compatibility\CompatibilityChecker;
use Exponential\MultiKernel\Compatibility\CompatibilityMatrix;
use Exponential\MultiKernel\Compatibility\ModeRefusedException;
use Exponential\MultiKernel\Compatibility\UnsupportedKernelException;
use Exponential\MultiKernel\Identity\OAuth\ClientRegistration;
use Exponential\MultiKernel\Kernel\KernelMode;
use Exponential\MultiKernel\Profile\InvalidProfileException;
use Exponential\MultiKernel\Profile\ProfileLoader;
use Exponential\MultiKernel\Routing\InvalidRouteTableException;
use Exponential\MultiKernel\Routing\Route;
use Exponential\MultiKernel\Routing\RouteTable;
use Exponential\MultiKernel\System\FpmPoolGenerator;
use Exponential\MultiKernel\System\PhpVersions;
use Exponential\MultiKernel\System\SystemApplier;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * `exponential:kernel:add <kernel>`: preflight, plan, and registration of the instance and its
 * routes in the configuration. The Composer, database, companion and system steps belong to the
 * bridge of the kernel type; until a bridge provides them they are listed in the plan as pending.
 */
final class KernelAddCommand extends Command
{
    /** @var string */
    protected static $defaultName = 'exponential:kernel:add';

    /** @var string */
    protected static $defaultDescription = 'Adds a foreign kernel instance (in-process where it fits, proxied otherwise)';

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
    private CompatibilityChecker $checker;
    /**
     * @readonly
     */
    private string $line;
    /**
     * @readonly
     */
    private string $databaseEngine = 'mysql';
    /**
     * @var iterable<AddStepProviderInterface>
     *
     * @readonly
     */
    private iterable $providers = [];
    /**
     * @readonly
     */
    private ?string $projectDir = null;
    /**
     * @readonly
     */
    private ?SystemApplier $system = null;
    /**
     * @readonly
     */
    private ?ClientRegistration $oauth = null;

    /**
     * @param iterable<AddStepProviderInterface> $providers
     */
    public function __construct(
        ConfigFile $config,
        PlanWriter $plans,
        CompatibilityChecker $checker,
        string $line,
        string $databaseEngine = 'mysql',
        iterable $providers = [],
        ?string $projectDir = null,
        ?SystemApplier $system = null,
        ?ClientRegistration $oauth = null
    ) {
        $this->config = $config;
        $this->plans = $plans;
        $this->checker = $checker;
        $this->line = $line;
        $this->databaseEngine = $databaseEngine;
        $this->providers = $providers;
        $this->projectDir = $projectDir;
        $this->system = $system;
        $this->oauth = $oauth;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(Help::text('kernel:add'));
        $this
            ->addArgument('kernel', InputArgument::REQUIRED, 'wordpress, laravel, drupal, symfony-app, joomla, codeigniter, exponential, generic, plone, wsgi, asgi or rack')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Instance name (default: the kernel name)')
            ->addOption('kernel-version', null, InputOption::VALUE_REQUIRED, 'Foreign version or constraint (--version is taken by the console itself)')
            ->addOption('mode', null, InputOption::VALUE_REQUIRED, 'auto, in-process or proxy', 'auto')
            ->addOption('path', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Path mount (repeatable)')
            ->addOption('host', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Host mount (repeatable)')
            ->addOption('fallback-position', null, InputOption::VALUE_REQUIRED, 'Position in the fallback chain, "last" or "none"')
            ->addOption('db', null, InputOption::VALUE_REQUIRED, 'Database engine of the platform (default: detected)')
            ->addOption('site-php', null, InputOption::VALUE_REQUIRED, 'PHP version the site runs (default: this PHP)')
            ->addOption('root', null, InputOption::VALUE_REQUIRED, 'Foreign kernel root or document root')
            ->addOption('upstream-url', null, InputOption::VALUE_REQUIRED, 'Proxy address: unix:///run/php-fpm/x.sock, tcp://host:port or http://host:port')
            ->addOption('script-filename', null, InputOption::VALUE_REQUIRED, 'Front controller of the foreign kernel (FastCGI)')
            ->addOption('public-base-url', null, InputOption::VALUE_REQUIRED, 'Public base URL of the upstream')
            ->addOption('identity', null, InputOption::VALUE_REQUIRED, 'assertion, oauth, oidc or none (oidc needs OpenID Connect in the platform\'s Exponential)', 'assertion')
            ->addOption('oauth-issuer', null, InputOption::VALUE_REQUIRED, 'With --identity=oauth: the Exponential OAuth issuer URL (default: the EXP_MKB_OAUTH_ISSUER environment variable)')
            ->addOption('oauth-redirect-uri', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'With --identity=oauth: a redirect URI of the upstream (default: <public base URL>/oauth/callback)')
            ->addOption('legacy-root', null, InputOption::VALUE_REQUIRED, 'With --identity=oauth: the Exponential (legacy) root that registers the client (default: <project>/ezpublish_legacy)')
            ->addOption('routing', null, InputOption::VALUE_REQUIRED, 'bundle or edge', 'bundle')
            ->addOption('db-mode', null, InputOption::VALUE_REQUIRED, 'same, separate or config', 'same')
            ->addOption('db-dsn', null, InputOption::VALUE_REQUIRED, 'Database URL for the preflight checks, or env:<VAR> (default env:DATABASE_URL)', 'env:DATABASE_URL')
            ->addOption('table-prefix', null, InputOption::VALUE_REQUIRED, 'Table prefix (default <short kernel>_<name>_)')
            ->addOption('site', null, InputOption::VALUE_REQUIRED, 'Site name used in pool and socket names (default: the project directory name)')
            ->addOption('pool-user', null, InputOption::VALUE_REQUIRED, 'System user of the proxy pool (default: the project owner)')
            ->addOption('pool-php', null, InputOption::VALUE_REQUIRED, 'PHP version of the proxy pool')
            ->addOption('apply-system', null, InputOption::VALUE_NONE, 'Also install the generated PHP-FPM pool into the system, test the master config and reload it (proxy mode). Without it nothing outside the project is touched.')
            ->addOption('no-composer', null, InputOption::VALUE_NONE, 'Skip the Composer step (packages are installed already)')
            ->addOption('set', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'A bridge setting, key=value (repeatable), e.g. --set joomla-release=6.2.2 --set joomla-sha256=<hash>')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the plan and change nothing')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Do not ask for confirmation')
            ->addOption('plan-file', null, InputOption::VALUE_REQUIRED, 'Where to write the plan');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $kernel = strtolower((string) $input->getArgument('kernel'));
        if ('legacy' === $kernel) {
            $output->writeln('Legacy joins the chain by itself when the legacy bridge is installed; there is nothing to add.');

            return ExitCode::OK;
        }
        $name = (string) ($input->getOption('name') ?? $kernel);
        $version = (string) ($input->getOption('kernel-version') ?? self::defaultVersion($kernel));
        $section = $this->config->read();
        $instances = $section['instances'] ?? [];

        // 1. Preflight (read only).
        if (isset($instances[$name])) {
            $output->writeln(sprintf('<error>Instance "%s" exists already. Use --name for a second instance.</error>', $name));

            return ExitCode::REFUSED;
        }
        $secondInstance = false;
        foreach ($instances as $i) {
            if (($i['kernel'] ?? null) === $kernel && ($i['mode'] ?? null) === KernelMode::InProcess) {
                $secondInstance = true;
            }
        }
        try {
            $decision = $this->checker->decide(
                $this->line,
                $kernel,
                $version,
                (string) $input->getOption('mode'),
                (string) ($input->getOption('db') ?? $this->databaseEngine),
                (string) ($input->getOption('site-php') ?? PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION),
                $secondInstance,
            );
        } catch (UnsupportedKernelException|ModeRefusedException|\InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return ExitCode::REFUSED;
        }

        // Version pinning by the installed profile package (decision 54): a version the profile
        // marks removed, or does not list, is refused; a deprecated one is added with a warning.
        try {
            $profile = (new ProfileLoader())->installed($this->projectDir ?? \dirname($this->config->path(), 3))[$kernel] ?? null;
        } catch (InvalidProfileException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return ExitCode::REFUSED;
        }
        if (null !== $profile) {
            $state = $profile->lifecycle($version);
            if ('removed' === $state || 'unknown' === $state) {
                $output->writeln(sprintf('<error>%s %s is %s in profile %s (%s).</error>', $kernel, $version, 'removed' === $state ? 'removed' : 'not listed', $profile->name(), $profile->source()));

                return ExitCode::REFUSED;
            }
            $output->writeln('deprecated' === $state
                ? sprintf('<comment>Warning: %s %s is deprecated in profile %s; plan the upgrade.</comment>', $kernel, $version, $profile->name())
                : sprintf('Profile %s: %s %s is %s.', $profile->name(), $kernel, $version, $state));
        }

        $instance = [
            'kernel' => $kernel,
            'version' => $version,
            'mode' => $decision->mode,
            'mode_reason' => $decision->reason,
        ];
        if (null !== $input->getOption('root')) {
            $instance['root'] = (string) $input->getOption('root');
        }
        $paths = (array) $input->getOption('path');
        $hosts = (array) $input->getOption('host');
        $publicBase = $input->getOption('public-base-url') ?? ([] !== $paths ? $paths[0] : null);
        if (null !== $publicBase) {
            $instance['public_base_url'] = (string) $publicBase;
        }
        $instance['identity'] = ['mode' => (string) $input->getOption('identity')];
        if (KernelMode::Proxy === $decision->mode) {
            $address = $input->getOption('upstream-url') ?? sprintf('unix:///run/php-fpm/exp-mk-%s.sock', $name);
            $instance['transport'] = array_filter([
                'type' => 0 === strncmp((string) $address, 'http', strlen('http')) ? 'http' : 'fastcgi',
                'address' => (string) $address,
                'script_filename' => $input->getOption('script-filename'),
            ]);
            if ('assertion' === $instance['identity']['mode']) {
                $instance['identity']['keys'] = sprintf('%%env(json:EXP_MKB_KEYS_%s)%%', strtoupper((string) preg_replace('/[^a-z0-9]+/i', '_', $name)));
            }
        }

        $table = RouteTable::fromConfig($section['routes'] ?? []);
        $newRoutes = [];
        try {
            foreach ($paths as $n => $path) {
                $routeName = $name . (0 === $n ? '' : '-' . $n);
                $route = new Route($routeName, $name, (string) $path, null, null, [], [], 0, (string) $input->getOption('routing'));
                $table->add($route);
                $newRoutes[$routeName] = $route->toArray();
            }
            foreach ($hosts as $n => $host) {
                $routeName = $name . '-host' . (0 === $n ? '' : '-' . $n);
                $route = new Route($routeName, $name, null, null, strtolower((string) $host), [], [], 0, (string) $input->getOption('routing'));
                $table->add($route);
                $newRoutes[$routeName] = $route->toArray();
            }
            $table->validate(array_merge(array_keys($instances), [$name, 'legacy']));
        } catch (InvalidRouteTableException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return ExitCode::REFUSED;
        }
        foreach ($newRoutes as $routeName => $r) {
            if (Route::ROUTING_EDGE === ($r['routing'] ?? 'bundle') && 'none' !== $instance['identity']['mode']) {
                $output->writeln(sprintf('<error>Route "%s" cannot be routed at the edge while the instance needs identity.</error>', $routeName));

                return ExitCode::REFUSED;
            }
        }

        $fallback = $section['routing']['fallback'] ?? [];
        $position = $input->getOption('fallback-position') ?? ([] === $paths && [] === $hosts ? 'last' : 'none');
        if ('none' !== $position) {
            $index = 'last' === $position ? \count($fallback) : max(0, (int) $position - 1);
            array_splice($fallback, min($index, \count($fallback)), 0, [$name]);
        }

        // 2. Plan: the bundle's configuration step plus the bridge's steps.
        $projectDir = $this->projectDir ?? \dirname($this->config->path(), 3);
        $bridgeOptions = self::bridgeOptions($input->getOptions());
        if (KernelMode::Proxy === $decision->mode && empty($bridgeOptions['pool-php'])) {
            // The pool runs the foreign kernel's PHP, which may be newer than the platform's.
            $floor = null;
            try {
                $floor = $this->checker->kernelFacts($kernel, $version)['php'];
            } catch (UnsupportedKernelException $e) {
            }
            $bridgeOptions['pool-php'] = PhpVersions::choose($floor);
            $output->writeln(sprintf('Pool PHP: %s (the lowest installed PHP that %s %s supports; --pool-php to choose)', $bridgeOptions['pool-php'], $kernel, $version));
        }
        $context = new AddContext(
            $name,
            $kernel,
            $version,
            $this->line,
            $decision,
            $projectDir,
            (string) ($input->getOption('site') ?? basename($projectDir)),
            (string) ($input->getOption('db') ?? $this->databaseEngine),
            $instance,
            $bridgeOptions,
        );
        $bridgeSteps = [];
        $provided = false;
        try {
            foreach ($this->providers as $provider) {
                if ($provider->supports($kernel)) {
                    $provided = true;
                    $bridgeSteps = array_merge($bridgeSteps, $provider->steps($context));
                }
            }
        } catch (AddRefusedException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return ExitCode::REFUSED;
        }
        $instance = $context->instance;

        // System files only with the explicit flag (decision 23: production changes are planned).
        if ($input->getOption('apply-system')) {
            if (KernelMode::Proxy !== $decision->mode) {
                $output->writeln('--apply-system: an in-process instance has no pool; nothing outside the project is installed.');
            } else {
                $proxyPlan = null;
                foreach ($bridgeSteps as $step) {
                    if ('proxy' === $step->name) {
                        $proxyPlan = $step->plan;
                    }
                }
                if (null === $this->system || null === $proxyPlan || empty($proxyPlan['pool']) || empty($proxyPlan['socket'])) {
                    $output->writeln('<error>--apply-system needs a bridge that generates a PHP-FPM pool for this kernel.</error>');

                    return ExitCode::REFUSED;
                }
                try {
                    $bridgeSteps = array_merge($bridgeSteps, $this->system->poolSteps(
                        (string) $proxyPlan['pool'],
                        FpmPoolGenerator::poolName($context->site, $name),
                        (string) $proxyPlan['socket'],
                        (string) ($bridgeOptions['pool-php'] ?? PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION),
                    ));
                } catch (\RuntimeException $e) {
                    $output->writeln('<error>--apply-system: ' . $e->getMessage() . '</error>');

                    return ExitCode::REFUSED;
                }
            }
        }

        // MKB-R16: the upstream logs its users in with Exponential's OAuth server (authorization code
        // with PKCE), as a public client registered for it; no signed assertion is sent.
        $mode = $instance['identity']['mode'];
        if ('oauth' === $mode || 'oidc' === $mode) {
            $redirects = array_values(array_map('strval', (array) $input->getOption('oauth-redirect-uri')));
            if ([] === $redirects && null !== $publicBase && preg_match('#^https?://#', (string) $publicBase)) {
                $redirects[] = rtrim((string) $publicBase, '/') . '/oauth/callback';
            }
            $clientId = ClientRegistration::clientId($context->site, $name);
            if (null === $this->oauth) {
                $output->writeln('<error>--identity=oauth is not available here.</error>');

                return ExitCode::REFUSED;
            }
            try {
                $bridgeSteps[] = $this->oauth->step(
                    (string) ($input->getOption('legacy-root') ?? $projectDir . '/ezpublish_legacy'),
                    $clientId,
                    sprintf('%s (%s, Exponential Multi-Kernel)', $name, $kernel),
                    $redirects,
                );
            } catch (AddRefusedException $e) {
                $output->writeln('<error>' . $e->getMessage() . '</error>');

                return ExitCode::REFUSED;
            }
            $issuer = (string) ($input->getOption('oauth-issuer') ?? '%env(EXP_MKB_OAUTH_ISSUER)%');
            $instance['identity'] = [
                'mode' => $mode,
                'client_id' => $clientId,
                'issuer' => $issuer,
                'redirect_uris' => $redirects,
            ];
            if ('oidc' === $mode) {
                // OpenID Connect on top of the same public PKCE client: ID token, userinfo,
                // end-session and the role map as scopes, read from the discovery document.
                $instance['identity']['discovery'] = rtrim($issuer, '/') . '/.well-known/openid-configuration';
                $instance['identity']['scopes'] = ['openid', 'profile', 'email'];
            }
        }

        // MKB-R18: the profile's asset prefixes, relative ones under the instance's public base.
        $assets = null !== $profile ? (array) ($profile->data()['asset_prefixes'] ?? []) : [];
        if ([] !== $assets) {
            $base = rtrim((string) ($instance['public_base_url'] ?? ''), '/');
            $instance['asset_prefixes'] = array_map(static fn ($to): string => preg_match('#^https?://#', (string) $to) ? (string) $to : $base . '/' . ltrim((string) $to, '/'), $assets);
        }
        $section['instances'] = $instances + [$name => $instance];
        $section['routes'] = $table->toConfig();
        if ('none' !== $position) {
            $section['routing']['fallback'] = $fallback;
        }
        $configFile = $this->config;
        $previous = is_file($configFile->path()) ? (string) file_get_contents($configFile->path()) : null;
        $configStep = new AddStep(
            'config',
            sprintf('register "%s" in %s', $name, $configFile->path()),
            ['file' => $configFile->path(), 'instance' => [$name => $instance], 'routes' => $newRoutes, 'fallback' => $fallback],
            static function () use ($configFile, $section): void {
                $configFile->write($section);
            },
            static function () use ($configFile, $previous): void {
                if (null === $previous) {
                    @unlink($configFile->path());
                } else {
                    file_put_contents($configFile->path(), $previous);
                }
            },
        );
        $steps = array_merge($bridgeSteps, [$configStep]);

        $output->writeln(sprintf('Kernel:   %s %s as "%s"', $kernel, $version, $name));
        $output->writeln(sprintf('Line:     %s', $this->line));
        $output->writeln(sprintf('Mode:     %s', $decision->label()));
        if ('IP*' === $decision->cell()) {
            $output->writeln(sprintf('          in-process once gate "%s" passes; proxied until then', $decision->gate));
        }
        foreach ($newRoutes as $routeName => $r) {
            $output->writeln(sprintf('Route:    %s -> %s', $routeName, ($r['host'] ?? '') . ($r['path'] ?? '')));
        }
        if ('none' !== $position) {
            $output->writeln(sprintf('Fallback: %s', implode(' -> ', $fallback)));
        }
        if (!$provided) {
            $output->writeln(sprintf('Packages: %s (its bridge is not installed: the Composer, database and pool steps are not planned)', implode(', ', self::packagesFor($kernel))));
        }
        $output->writeln('Steps:');
        foreach ($steps as $i => $step) {
            $output->writeln(sprintf('  %d. %-9s %s', $i + 1, $step->name, $step->summary));
        }
        $planSteps = array_map(static fn (AddStep $s): array => ['step' => $s->name, 'summary' => $s->summary] + $s->plan, $steps);
        array_unshift($planSteps, ['step' => 'preflight', 'line' => $this->line, 'kernel' => $kernel, 'version' => $version, 'mode' => $decision->mode, 'reason' => $decision->label()]);

        if ($input->getOption('dry-run')) {
            $output->writeln('Dry run: nothing was changed.');

            return ExitCode::OK;
        }
        if (!$input->getOption('yes') && $input->isInteractive()) {
            $q = new ConfirmationQuestion('Apply these steps? [y/N] ', false);
            /** @var \Symfony\Component\Console\Helper\QuestionHelper $helper */
            $helper = $this->getHelper('question');
            if (!$helper->ask($input, $output, $q)) {
                $output->writeln('Nothing changed.');

                return ExitCode::REFUSED;
            }
        }

        // 3. Apply, rolling back on failure.
        $runner = new StepRunner();
        $result = $runner->run($steps);
        $planSteps[] = ['step' => 'log', 'entries' => $runner->log];
        if (!$result->ok) {
            $plan = $this->plans->write('kernel:add', $name, $planSteps, $result->rollbackComplete ? 'rolled-back' : 'rollback-incomplete', $input->getOption('plan-file'));
            $output->writeln(sprintf('<error>Step "%s" failed: %s</error>', $result->failedStep, $result->error));
            $output->writeln(sprintf('%s. Plan: %s', $result->rollbackComplete ? 'Rolled back' : 'Rollback incomplete; see the plan for manual steps', $plan));

            return $result->rollbackComplete ? ExitCode::ROLLED_BACK : ExitCode::ROLLBACK_INCOMPLETE;
        }
        $plan = $this->plans->write('kernel:add', $name, $planSteps, 'registered', $input->getOption('plan-file'));
        $output->writeln(sprintf('Registered "%s". Plan: %s', $name, $plan));
        $envHints = [];
        foreach ($steps as $step) {
            foreach ((array) ($step->plan['env'] ?? []) as $var => $value) {
                $envHints[$var] = $value;
            }
        }
        foreach ($envHints as $var => $value) {
            $output->writeln(sprintf('Next: set %s=%s in the environment (or .env.local).', $var, $value));
        }
        if ([] === $envHints && isset($instance['identity']['keys']) && \is_string($instance['identity']['keys'])) {
            $output->writeln(sprintf('Next: store the signing keys in %s (expSecrets), never in this file.', trim($instance['identity']['keys'], '%')));
        }

        return ExitCode::OK;
    }

    /**
     * The command's options plus the --set key=value pairs, which bridges read like options.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public static function bridgeOptions(array $options): array
    {
        foreach ((array) ($options['set'] ?? []) as $pair) {
            if (false === strpos((string) $pair, '=')) {
                throw new \InvalidArgumentException(sprintf('--set takes key=value, not "%s".', $pair));
            }
            [$key, $value] = explode('=', (string) $pair, 2);
            $options[trim($key)] ??= $value;
        }
        unset($options['set']);

        return $options;
    }

    public static function defaultVersion(string $kernel): string
    {
        $versions = CompatibilityMatrix::versions($kernel);

        return [] === $versions ? '*' : (string) end($versions);
    }

    /** @return list<string> */
    public static function packagesFor(string $kernel): array
    {
        switch ($kernel) {
            case 'wordpress':
            case 'laravel':
            case 'drupal':
            case 'symfony-app':
            case 'joomla':
            case 'codeigniter':
                return ['se7enxweb/exponential-platform-' . $kernel . '-bridge'];
            default:
                return ['se7enxweb/exponential-platform-multi-kernel-profile-' . $kernel];
        }
    }
}
