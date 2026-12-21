<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Console;

use Exponential\MultiKernel\Compatibility\CompatibilityChecker;
use Exponential\MultiKernel\Console\ConfigFile;
use Exponential\MultiKernel\Console\ExitCode;
use Exponential\MultiKernel\Console\KernelAddCommand;
use Exponential\MultiKernel\Console\KernelDoctorCommand;
use Exponential\MultiKernel\Console\KernelListCommand;
use Exponential\MultiKernel\Console\PlanWriter;
use Exponential\MultiKernel\Console\RouteAddCommand;
use Exponential\MultiKernel\Console\RouteListCommand;
use Exponential\MultiKernel\Console\RouteMatchCommand;
use Exponential\MultiKernel\Console\RouteRemoveCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class CommandsTest extends TestCase
{
    private string $dir;
    private ConfigFile $config;
    private Application $app;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mkb-console-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/config/packages', 0777, true);
        $this->config = new ConfigFile($this->dir . '/config/packages/exponential_multi_kernel.yaml');
        $plans = new PlanWriter($this->dir . '/var/multi-kernel/plans');
        $checker = new CompatibilityChecker();

        $this->app = new Application();
        $this->app->setAutoExit(false);
        foreach ([
            new RouteListCommand($this->config),
            new RouteMatchCommand($this->config),
            new RouteAddCommand($this->config, $plans),
            new RouteRemoveCommand($this->config, $plans),
            new KernelListCommand($this->config),
            new KernelAddCommand($this->config, $plans, $checker, '6.x'),
            new KernelDoctorCommand($this->config, $checker, '6.x', $this->dir),
        ] as $command) {
            $this->app->add($command);
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    /** @param array<string, mixed> $input */
    private function run_(string $name, array $input): CommandTester
    {
        $tester = new CommandTester($this->app->find($name));
        $tester->execute($input, ['interactive' => false]);

        return $tester;
    }

    private function seed(): void
    {
        $this->config->write([
            'line' => '6.x',
            'instances' => [
                'blog' => ['kernel' => 'wordpress', 'version' => '6', 'mode' => 'in-process', 'mode_reason' => 'fits', 'identity' => ['mode' => 'assertion']],
                'docs' => ['kernel' => 'generic', 'version' => '*', 'mode' => 'proxy', 'identity' => ['mode' => 'none'], 'transport' => ['address' => 'tcp://127.0.0.1:9001']],
            ],
            'routes' => ['blog' => ['upstream' => 'blog', 'path' => '/blog']],
        ]);
    }

    public function testRouteAddListRemoveLeavesFileByteIdentical(): void
    {
        $this->seed();
        $before = (string) file_get_contents($this->config->path());

        $add = $this->run_('exponential:kernel:route:add', ['name' => 'docs', '--upstream' => 'docs', '--path' => '/docs', '--routing' => 'edge']);
        self::assertSame(ExitCode::OK, $add->getStatusCode(), $add->getDisplay());
        $list = $this->run_('exponential:kernel:route:list', ['--format' => 'json']);
        self::assertSame(['blog', 'docs'], array_column(json_decode($list->getDisplay(), true), 'name'));
        $remove = $this->run_('exponential:kernel:route:remove', ['name' => 'docs']);
        self::assertSame(ExitCode::OK, $remove->getStatusCode());

        self::assertSame($before, file_get_contents($this->config->path()));
        self::assertCount(2, glob($this->dir . '/var/multi-kernel/plans/*.yaml') ?: [], 'every change writes a plan');
    }

    public function testEdgeRouteToIdentityUpstreamIsRefused(): void
    {
        $this->seed();
        $t = $this->run_('exponential:kernel:route:add', ['name' => 'blog-edge', '--upstream' => 'blog', '--path' => '/b2', '--routing' => 'edge']);
        self::assertSame(ExitCode::REFUSED, $t->getStatusCode());
        self::assertStringContainsString('needs identity', $t->getDisplay());
    }

    public function testDryRunChangesNothing(): void
    {
        $this->seed();
        $before = (string) file_get_contents($this->config->path());
        $t = $this->run_('exponential:kernel:route:add', ['name' => 'x', '--upstream' => 'blog', '--path' => '/x', '--dry-run' => true]);
        self::assertSame(ExitCode::OK, $t->getStatusCode());
        self::assertSame($before, file_get_contents($this->config->path()));
        self::assertDirectoryDoesNotExist($this->dir . '/var/multi-kernel/plans');
    }

    public function testLoadsNextToAGlobalSiteaccessOption(): void
    {
        $app = new Application();
        $app->setAutoExit(false);
        $app->getDefinition()->addOption(new \Symfony\Component\Console\Input\InputOption('siteaccess', null, \Symfony\Component\Console\Input\InputOption::VALUE_REQUIRED));
        $app->add(new RouteMatchCommand($this->config));
        $this->seed();
        $tester = new CommandTester($app->find('exponential:kernel:route:match'));
        $tester->execute(['url' => '/blog/x', '--siteaccess' => 'eng', '--format' => 'json']);
        self::assertSame('eng', json_decode($tester->getDisplay(), true)['request']['siteaccess']);
    }

    public function testGlobalSiteaccessOptionAddedAfterTheCommand(): void
    {
        if (\Symfony\Component\HttpKernel\Kernel::VERSION_ID < 40000) {
            self::markTestSkipped('Symfony 3.4 merges the definitions once; the 2.5 console defines --siteaccess up front.');
        }
        $app = new Application();
        $app->setAutoExit(false);
        $command = new RouteMatchCommand($this->config);
        $app->add($command);
        $command->mergeApplicationDefinition();
        // What the platform's console listener does when a command starts.
        $app->getDefinition()->addOption(new \Symfony\Component\Console\Input\InputOption('siteaccess', null, \Symfony\Component\Console\Input\InputOption::VALUE_OPTIONAL));
        $command->mergeApplicationDefinition();
        $this->seed();
        $tester = new CommandTester($command);
        $tester->execute(['url' => '/blog/x', '--siteaccess' => 'admin', '--format' => 'json']);
        self::assertSame('admin', json_decode($tester->getDisplay(), true)['request']['siteaccess']);
    }

    public function testRouteMatchJson(): void
    {
        $this->seed();
        $t = $this->run_('exponential:kernel:route:match', ['url' => 'https://www.example.com/blog/2026/12/hello', '--format' => 'json', '--siteaccess' => 'site']);
        $data = json_decode($t->getDisplay(), true);
        self::assertSame('blog', $data['winner']);
        self::assertSame('blog', $data['upstream']);
        self::assertSame('site', $data['request']['siteaccess']);
    }

    public function testKernelAddDryRunPrintsModeAndReason(): void
    {
        $t = $this->run_('exponential:kernel:add', ['kernel' => 'drupal', '--kernel-version' => '11', '--path' => ['/portal'], '--dry-run' => true]);
        self::assertSame(ExitCode::OK, $t->getStatusCode());
        self::assertStringContainsString('proxy (synergy: drupal 11 needs Symfony ^7.0, line 6.x ships Synergy 8.2)', $t->getDisplay());
        self::assertFileDoesNotExist($this->config->path());
    }

    public function testBridgeStepsArePlannedAppliedAndRolledBack(): void
    {
        $trace = [];
        $provider = new class($trace) implements \Exponential\MultiKernel\Add\AddStepProviderInterface {
            private array $trace;
            public bool $fail = false;

            public function __construct(array &$trace)
            {
                $this->trace = &$trace;
            }

            public function supports(string $kernel): bool
            {
                return 'wordpress' === $kernel;
            }

            public function steps(\Exponential\MultiKernel\Add\AddContext $context): array
            {
                $context->instance['options']['table_prefix'] = 'wp_' . $context->name . '_';
                $fail = $this->fail;

                return [
                    new \Exponential\MultiKernel\Add\AddStep('composer', 'require wordpress', ['packages' => ['johnpbloch/wordpress-core:^6.0']], function (): void {
                        $this->trace[] = 'composer';
                    }, function (): void {
                        $this->trace[] = 'undo composer';
                    }),
                    new \Exponential\MultiKernel\Add\AddStep('files', 'write wp-content', [], function () use ($fail): void {
                        if ($fail) {
                            throw new \RuntimeException('disk full');
                        }
                        $this->trace[] = 'files';
                    }),
                ];
            }
        };
        $plans = new PlanWriter($this->dir . '/var/multi-kernel/plans');
        $command = new KernelAddCommand($this->config, $plans, new CompatibilityChecker(), '6.x', 'mysql', [$provider], $this->dir);
        $tester = new CommandTester($command);

        $tester->execute(['kernel' => 'wordpress', '--path' => ['/blog'], '--dry-run' => true], ['interactive' => false]);
        self::assertStringContainsString('1. composer  require wordpress', $tester->getDisplay());
        self::assertStringContainsString('3. config', $tester->getDisplay());
        self::assertSame([], $trace, 'a dry run applies nothing');

        $provider->fail = true;
        $tester->execute(['kernel' => 'wordpress', '--path' => ['/blog'], '--yes' => true], ['interactive' => false]);
        self::assertSame(ExitCode::ROLLED_BACK, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(['composer', 'undo composer'], $trace);
        self::assertFileDoesNotExist($this->config->path(), 'the configuration is not written when a step fails');

        $provider->fail = false;
        $trace = [];
        $tester->execute(['kernel' => 'wordpress', '--path' => ['/blog'], '--yes' => true], ['interactive' => false]);
        self::assertSame(ExitCode::OK, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(['composer', 'files'], $trace);
        self::assertSame('wp_wordpress_', $this->config->read()['instances']['wordpress']['options']['table_prefix'], 'providers can add to the instance entry');
    }

    public function testBridgeOptionsFromSet(): void
    {
        self::assertSame(['dry-run' => true, 'joomla-release' => '6.2.2', 'x' => 'a=b'], KernelAddCommand::bridgeOptions(['dry-run' => true, 'set' => ['joomla-release=6.2.2', 'x=a=b']]));
        $this->expectException(\InvalidArgumentException::class);
        KernelAddCommand::bridgeOptions(['set' => ['novalue']]);
    }

    public function testApplySystemIsRefusedForNow(): void
    {
        $t = $this->run_('exponential:kernel:add', ['kernel' => 'generic', '--upstream-url' => 'http://10.0.0.5:8080', '--apply-system' => true]);
        self::assertSame(ExitCode::REFUSED, $t->getStatusCode());
    }

    public function testKernelAddPicksAPoolPhpForProxiedInstances(): void
    {
        $t = $this->run_('exponential:kernel:add', ['kernel' => 'drupal', '--kernel-version' => '11', '--path' => ['/portal'], '--dry-run' => true]);
        self::assertMatchesRegularExpression('/Pool PHP: \d+\.\d+ \(the lowest installed PHP that drupal 11 supports/', $t->getDisplay());
        $t = $this->run_('exponential:kernel:add', ['kernel' => 'drupal', '--kernel-version' => '11', '--path' => ['/portal'], '--dry-run' => true, '--pool-php' => '8.3']);
        self::assertStringNotContainsString('Pool PHP:', $t->getDisplay(), 'an explicit --pool-php is kept');
    }

    public function testKernelAddRefusesForcedInProcess(): void
    {
        $t = $this->run_('exponential:kernel:add', ['kernel' => 'drupal', '--kernel-version' => '11', '--mode' => 'in-process', '--dry-run' => true]);
        self::assertSame(ExitCode::REFUSED, $t->getStatusCode());
    }

    public function testKernelAddRegistersAndSecondInstanceGoesToProxy(): void
    {
        $t = $this->run_('exponential:kernel:add', ['kernel' => 'wordpress', '--path' => ['/blog'], '--yes' => true]);
        self::assertSame(ExitCode::OK, $t->getStatusCode(), $t->getDisplay());
        $t = $this->run_('exponential:kernel:add', ['kernel' => 'wordpress', '--name' => 'news', '--path' => ['/news'], '--yes' => true]);
        self::assertSame(ExitCode::OK, $t->getStatusCode(), $t->getDisplay());
        self::assertStringContainsString('second-instance', $t->getDisplay());

        $section = $this->config->read();
        self::assertSame('in-process', $section['instances']['wordpress']['mode']);
        self::assertSame('proxy', $section['instances']['news']['mode']);
        self::assertSame('%env(json:EXP_MKB_KEYS_NEWS)%', $section['instances']['news']['identity']['keys'], 'secrets are references only');
        self::assertSame('news', $section['routes']['news']['upstream']);

        $list = $this->run_('exponential:kernel:list', ['--format' => 'json']);
        self::assertSame(['wordpress', 'news'], array_column(json_decode($list->getDisplay(), true), 'name'));

        $dup = $this->run_('exponential:kernel:add', ['kernel' => 'wordpress', '--yes' => true]);
        self::assertSame(ExitCode::REFUSED, $dup->getStatusCode());
    }

    private function installProfile(array $versions): void
    {
        $profile = \Symfony\Component\Yaml\Yaml::parseFile(__DIR__ . '/../../Fixtures/profile/profile.yaml');
        $profile['versions'] = $versions;
        $fs = new Filesystem();
        $fs->dumpFile($this->dir . '/vendor/se7enxweb/exponential-platform-multi-kernel-profile-wordpress/profile.yaml', \Symfony\Component\Yaml\Yaml::dump($profile, 6));
        $fs->dumpFile($this->dir . '/vendor/composer/installed.json', (string) json_encode(['packages' => [
            ['name' => 'se7enxweb/exponential-platform-multi-kernel-profile-wordpress', 'type' => 'exponential-mkb-profile'],
        ]]));
    }

    public function testKernelAddFollowsTheProfileLifecycle(): void
    {
        $this->app->add(new KernelAddCommand($this->config, new PlanWriter($this->dir . '/var/multi-kernel/plans'), new CompatibilityChecker(), '6.x', 'mysql', [], $this->dir));

        $this->installProfile(['6' => 'supported']);
        $t = $this->run_('exponential:kernel:add', ['kernel' => 'wordpress', '--kernel-version' => '6', '--path' => ['/blog'], '--dry-run' => true]);
        self::assertSame(ExitCode::OK, $t->getStatusCode(), $t->getDisplay());
        self::assertStringContainsString('Profile wordpress: wordpress 6 is supported.', $t->getDisplay());

        $this->installProfile(['6' => 'deprecated']);
        $t = $this->run_('exponential:kernel:add', ['kernel' => 'wordpress', '--kernel-version' => '6', '--path' => ['/blog'], '--dry-run' => true]);
        self::assertSame(ExitCode::OK, $t->getStatusCode(), $t->getDisplay());
        self::assertStringContainsString('wordpress 6 is deprecated in profile wordpress', $t->getDisplay());

        $this->installProfile(['6' => 'removed']);
        $t = $this->run_('exponential:kernel:add', ['kernel' => 'wordpress', '--kernel-version' => '6', '--path' => ['/blog'], '--dry-run' => true]);
        self::assertSame(ExitCode::REFUSED, $t->getStatusCode());
        self::assertStringContainsString('wordpress 6 is removed in profile wordpress', $t->getDisplay());

        $this->installProfile(['5' => 'supported']);
        $t = $this->run_('exponential:kernel:add', ['kernel' => 'wordpress', '--kernel-version' => '6', '--path' => ['/blog'], '--dry-run' => true]);
        self::assertSame(ExitCode::REFUSED, $t->getStatusCode(), 'a version the profile does not list is refused');
        self::assertStringContainsString('not listed in profile wordpress', $t->getDisplay());
    }

    public function testKernelAddWithoutMountJoinsFallbackChain(): void
    {
        $this->run_('exponential:kernel:add', ['kernel' => 'wordpress', '--yes' => true]);
        self::assertSame(['wordpress'], $this->config->read()['routing']['fallback']);
    }

    public function testDoctorFindsShadowedRouteAndPrincipleViolation(): void
    {
        $this->seed();
        $section = $this->config->read();
        $section['routes']['blog-dup'] = ['upstream' => 'blog', 'path' => '/blog/'];
        $this->config->write($section);
        mkdir($this->dir . '/vendor/composer', 0777, true);
        file_put_contents($this->dir . '/vendor/composer/installed.json', json_encode(['packages' => [
            ['name' => 'se7enxweb/exponential-platform-dxp-core', 'require' => ['johnpbloch/wordpress-core' => '^6']],
            ['name' => 'se7enxweb/exponential-platform-wordpress-bridge', 'require' => ['johnpbloch/wordpress-core' => '^6']],
        ]]));
        $t = $this->run_('exponential:kernel:doctor', []);
        self::assertSame(ExitCode::ERROR, $t->getStatusCode());
        self::assertStringContainsString('exponential-platform-dxp-core requires johnpbloch/wordpress-core', $t->getDisplay());
        self::assertStringNotContainsString('wordpress-bridge requires', $t->getDisplay());
        self::assertStringContainsString('Route "blog-dup" never wins', $t->getDisplay());
    }

    public function testDoctorCleanSetup(): void
    {
        $this->seed();
        $section = $this->config->read();
        unset($section['instances']['docs']);
        $this->config->write($section);
        $t = $this->run_('exponential:kernel:doctor', []);
        self::assertSame(ExitCode::OK, $t->getStatusCode(), $t->getDisplay());
    }

    public function testKernelAddWithOAuthIdentityRegistersAPublicClient(): void
    {
        (new Filesystem())->dumpFile($this->dir . '/ezpublish_legacy/' . \Exponential\MultiKernel\Identity\OAuth\ClientRegistration::SCRIPT, '<?php');
        $runner = new class implements \Exponential\MultiKernel\System\CommandRunnerInterface {
            /** @var list<list<string>> */
            public array $ran = [];

            public function run(array $command): array
            {
                $this->ran[] = $command;

                return \in_array('show', $command, true) ? ['code' => 1, 'output' => ''] : ['code' => 0, 'output' => '{"client_id": "exp-mkb-mkb-site-shop"}'];
            }
        };
        $command = new KernelAddCommand($this->config, new PlanWriter($this->dir . '/var/multi-kernel/plans'), new CompatibilityChecker(), '6.x', 'mysql', [], $this->dir, null, new \Exponential\MultiKernel\Identity\OAuth\ClientRegistration($runner));
        $this->app->add($command);
        $t = $this->run_('exponential:kernel:add', ['kernel' => 'generic', '--name' => 'shop', '--path' => ['/shop'], '--public-base-url' => 'https://www.example.com/shop', '--identity' => 'oauth', '--oauth-issuer' => 'https://www.example.com', '--upstream-url' => 'http://127.0.0.1:9000', '--site' => 'mkb-site', '--yes' => true]);
        self::assertSame(ExitCode::OK, $t->getStatusCode(), $t->getDisplay());
        self::assertStringContainsString('register the public OAuth client exp-mkb-mkb-site-shop', $t->getDisplay());
        $identity = $this->config->read()['instances']['shop']['identity'];
        self::assertSame(['mode' => 'oauth', 'client_id' => 'exp-mkb-mkb-site-shop', 'issuer' => 'https://www.example.com', 'redirect_uris' => ['https://www.example.com/shop/oauth/callback']], $identity);
        self::assertContains('--redirect-uri=https://www.example.com/shop/oauth/callback', $runner->ran[1]);
    }

    public function testKernelAddWithOidcIdentityRecordsDiscoveryAndScopes(): void
    {
        (new Filesystem())->dumpFile($this->dir . '/ezpublish_legacy/' . \Exponential\MultiKernel\Identity\OAuth\ClientRegistration::SCRIPT, '<?php');
        $runner = new class implements \Exponential\MultiKernel\System\CommandRunnerInterface {
            public function run(array $command): array
            {
                return \in_array('show', $command, true) ? ['code' => 1, 'output' => ''] : ['code' => 0, 'output' => '{"client_id": "exp-mkb-mkb-site-crm"}'];
            }
        };
        $this->app->add(new KernelAddCommand($this->config, new PlanWriter($this->dir . '/var/multi-kernel/plans'), new CompatibilityChecker(), '6.x', 'mysql', [], $this->dir, null, new \Exponential\MultiKernel\Identity\OAuth\ClientRegistration($runner)));
        $t = $this->run_('exponential:kernel:add', ['kernel' => 'generic', '--name' => 'crm', '--host' => ['crm.example.com'], '--public-base-url' => 'https://crm.example.com', '--identity' => 'oidc', '--oauth-issuer' => 'https://www.example.com', '--upstream-url' => 'http://127.0.0.1:9001', '--site' => 'mkb-site', '--yes' => true]);
        self::assertSame(ExitCode::OK, $t->getStatusCode(), $t->getDisplay());
        $identity = $this->config->read()['instances']['crm']['identity'];
        self::assertSame('oidc', $identity['mode']);
        self::assertSame('https://www.example.com/.well-known/openid-configuration', $identity['discovery']);
        self::assertSame(['openid', 'profile', 'email'], $identity['scopes']);
    }
}
