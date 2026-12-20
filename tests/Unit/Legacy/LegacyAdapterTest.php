<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Legacy;

use Exponential\MultiKernel\Console\ConfigFile;
use Exponential\MultiKernel\Console\RouteListCommand;
use Exponential\MultiKernel\DependencyInjection\ExponentialMultiKernelExtension;
use Exponential\MultiKernel\Kernel\InstanceRegistry;
use Exponential\MultiKernel\Legacy\LegacyAdapterPass;
use Exponential\MultiKernel\Legacy\LegacyKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;

/** Decision 15: legacy joins the chain through a thin adapter; the legacy bridge is not changed. */
final class LegacyAdapterTest extends TestCase
{
    private static function container(bool $withLegacy, array $config = []): ContainerBuilder
    {
        $c = new ContainerBuilder();
        $c->setParameter('kernel.project_dir', sys_get_temp_dir());
        if ($withLegacy) {
            $c->register('ezpublish_legacy.kernel')->setSynthetic(true)->setPublic(true);
        }
        (new ExponentialMultiKernelExtension())->load([$config], $c);
        $c->addCompilerPass(new LegacyAdapterPass());
        $c->getDefinition(InstanceRegistry::class)->setPublic(true);
        $c->compile();

        return $c;
    }

    public function testLegacyBridgeIsRegisteredAsAnInstance(): void
    {
        $c = self::container(true);
        $calls = 0;
        $legacy = new class ($calls) {
            /** @var int */
            private $calls;

            public function __construct(int &$calls)
            {
                $this->calls = &$calls;
            }

            public function runCallback(\Closure $callback)
            {
                ++$this->calls;

                return $callback();
            }
        };
        $c->set('ezpublish_legacy.kernel', static function () use ($legacy) {
            return $legacy;
        });
        self::assertTrue($c->getParameter(LegacyAdapterPass::PARAMETER));
        $registry = $c->get(InstanceRegistry::class);
        self::assertTrue($registry->has('legacy'));
        $kernel = $registry->get('legacy');
        self::assertInstanceOf(LegacyKernel::class, $kernel);
        self::assertSame('in legacy', $kernel->runInside(static function (): string {
            return 'in legacy';
        }));
        self::assertSame(1, $calls, 'through the legacy kernel\'s own runCallback()');
        self::assertTrue($kernel->matches(Request::create('/anything')));
        $this->expectException(\LogicException::class);
        $kernel->handle(Request::create('/x'));
    }

    public function testNoLegacyBridgeOrSwitchedOff(): void
    {
        self::assertFalse(self::container(false)->get(InstanceRegistry::class)->has('legacy'));
        $off = self::container(true, ['legacy' => false]);
        self::assertFalse($off->getParameter(LegacyAdapterPass::PARAMETER));
        self::assertFalse($off->get(InstanceRegistry::class)->has('legacy'));
    }

    public function testRouteListShowsTheLegacyFallbackLast(): void
    {
        $dir = sys_get_temp_dir() . '/mkb-legacy-' . bin2hex(random_bytes(4));
        $config = new ConfigFile($dir . '/config/packages/exponential_multi_kernel.yaml');
        $config->write(['instances' => ['blog' => ['kernel' => 'wordpress', 'mode' => 'in-process']], 'routes' => ['blog' => ['upstream' => 'blog', 'path' => '/blog']]]);
        $tester = new CommandTester(new RouteListCommand($config, true));
        $tester->execute(['--format' => 'json']);
        $rows = json_decode($tester->getDisplay(), true);
        self::assertSame(['blog', '(legacy fallback)'], array_column($rows, 'name'));
        self::assertSame('legacy', $rows[1]['upstream']);
        (new \Symfony\Component\Filesystem\Filesystem())->remove($dir);
    }
}
